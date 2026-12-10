<?php
/*
 * Fusio - Self-Hosted API Management for Builders.
 * For the current version and information visit <https://www.fusio-project.org/>
 *
 * Copyright (c) Christoph Kappestein <christoph.kappestein@gmail.com>
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Fusio\Adapter\Worker\Validator;

use Fusio\Engine\Action\Severity;
use Fusio\Engine\Action\Violation;
use Fusio\Engine\ConnectorInterface;
use Fusio\Engine\DispatcherInterface;
use Fusio\Engine\Repository;
use Fusio\Engine\Response\FactoryInterface;
use Fusio\Worker\ExecuteContext;
use Fusio\Worker\ExecuteRequest;
use PhpParser\ErrorHandler;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Psr\Log\LoggerInterface;

/**
 * Statically validates the PHP code of a local worker action, the code is only parsed and never executed
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org/
 */
class PhpCodeValidator
{
    private const FIELD = 'code';

    /**
     * The arguments which are passed to the closure, in this order
     */
    private const ARGUMENTS = [
        'request' => ExecuteRequest::class,
        'context' => ExecuteContext::class,
        'connector' => ConnectorInterface::class,
        'response' => FactoryInterface::class,
        'dispatcher' => DispatcherInterface::class,
        'logger' => LoggerInterface::class,
    ];

    private Parser $parser;

    public function __construct(private Repository\ConnectionInterface $connectionRepository)
    {
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    /**
     * @return list<Violation>
     */
    public function validate(mixed $code): array
    {
        if (!is_string($code) || trim($code) === '') {
            return [new Violation('No code provided', self::FIELD)];
        }

        $errorHandler = new ErrorHandler\Collecting();
        $stmts = $this->parser->parse($code, $errorHandler) ?? [];

        if (!$errorHandler->hasErrors()) {
            // resolves all names to the FQCN based on the namespace and use statements, i.e. Worker\ExecuteRequest
            // becomes Fusio\Worker\ExecuteRequest, this reports also errors like a duplicate use statement
            $traverser = new NodeTraverser(new NameResolver($errorHandler));

            /** @var array<Node\Stmt> $stmts */
            $stmts = $traverser->traverse($stmts);
        }

        if ($errorHandler->hasErrors()) {
            $violations = [];
            foreach ($errorHandler->getErrors() as $error) {
                $line = $error->getStartLine();
                $violations[] = new Violation($error->getRawMessage(), self::FIELD, $line > 0 ? $line : null);
            }

            // the AST is incomplete in case of a syntax error so we skip the other checks
            return $violations;
        }

        $closure = $this->findClosure($stmts);
        if ($closure instanceof Violation) {
            return [$closure];
        }

        return array_merge(
            $this->validateSignature($closure),
            $this->validateConnections($closure),
        );
    }

    /**
     * Returns the closure which is returned by the code
     *
     * @param array<Node\Stmt> $stmts
     */
    private function findClosure(array $stmts): Node\Expr\Closure|Node\Expr\ArrowFunction|Violation
    {
        $first = $stmts[0] ?? null;
        if ($first instanceof Node\Stmt\InlineHTML) {
            return new Violation('The code must start with the "<?php" open tag', self::FIELD, 1);
        }

        $return = null;
        foreach ($this->getTopLevelStatements($stmts) as $stmt) {
            if ($stmt instanceof Node\Stmt\Return_) {
                $return = $stmt;
                break;
            }
        }

        if ($return === null) {
            return new Violation('The code must return a closure i.e. "return function(' . $this->getExpectedSignature() . ') { ... };"', self::FIELD);
        }

        $closure = $return->expr;
        if (!$closure instanceof Node\Expr\Closure && !$closure instanceof Node\Expr\ArrowFunction) {
            return new Violation('The returned value must be a closure i.e. "return function(...) { ... };"', self::FIELD, $return->getStartLine());
        }

        return $closure;
    }

    /**
     * Enforces the fix signature of the closure, every argument must have exactly the expected type and name and it
     * must not be variadic, by-reference or have a default value
     *
     * @return list<Violation>
     */
    private function validateSignature(Node\Expr\Closure|Node\Expr\ArrowFunction $closure): array
    {
        $violations = [];
        if (count($closure->params) !== count(self::ARGUMENTS)) {
            $violations[] = new Violation('The closure must have exactly ' . count(self::ARGUMENTS) . ' arguments but has ' . count($closure->params) . ', the signature must be "function(' . $this->getExpectedSignature() . ')"', self::FIELD, $closure->getStartLine());
        }

        $position = 0;
        foreach (self::ARGUMENTS as $name => $class) {
            $param = $closure->params[$position] ?? null;
            $position++;

            if ($param === null) {
                continue;
            }

            if ($this->isExpectedParam($param, $name, $class)) {
                continue;
            }

            $violations[] = new Violation('The argument ' . $position . ' is "' . $this->paramToString($param) . '" but must be "' . $class . ' $' . $name . '"', self::FIELD, $param->getStartLine());
        }

        return $violations;
    }

    private function isExpectedParam(Node\Param $param, string $name, string $class): bool
    {
        if ($param->variadic || $param->byRef || $param->default !== null) {
            return false;
        }

        if (!$param->var instanceof Node\Expr\Variable || $param->var->name !== $name) {
            return false;
        }

        // the NameResolver has resolved the type to the FQCN, class names are case-insensitive
        return $param->type instanceof Node\Name && strcasecmp($param->type->toString(), $class) === 0;
    }

    private function getExpectedSignature(): string
    {
        $arguments = [];
        foreach (self::ARGUMENTS as $name => $class) {
            $arguments[] = $class . ' $' . $name;
        }

        return implode(', ', $arguments);
    }

    private function paramToString(Node\Param $param): string
    {
        $result = '';
        if ($param->type !== null) {
            $result.= $this->typeToString($param->type) . ' ';
        }

        if ($param->byRef) {
            $result.= '&';
        }

        if ($param->variadic) {
            $result.= '...';
        }

        $result.= $param->var instanceof Node\Expr\Variable && is_string($param->var->name) ? '$' . $param->var->name : '$?';

        if ($param->default !== null) {
            $result.= ' = ...';
        }

        return $result;
    }

    private function typeToString(Node $type): string
    {
        return match (true) {
            $type instanceof Node\NullableType => '?' . $this->typeToString($type->type),
            $type instanceof Node\UnionType => implode('|', array_map(fn (Node $subType) => $this->typeToString($subType), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map(fn (Node $subType) => $this->typeToString($subType), $type->types)),
            $type instanceof Node\Name, $type instanceof Node\Identifier => $type->toString(),
            default => $type->getType(),
        };
    }

    /**
     * Checks that every connection which is referenced through a literal on the connector argument i.e.
     * $connector->getConnection('System') exists. Calls on other objects which also have a getConnection method are
     * ignored
     *
     * @return list<Violation>
     */
    private function validateConnections(Node\Expr\Closure|Node\Expr\ArrowFunction $closure): array
    {
        // the signature enforces that the connector argument is always named $connector
        $calls = [];
        $this->findConnectorCalls($closure->getStmts(), 'connector', $calls);

        $violations = [];
        $checked = [];
        foreach ($calls as $call) {
            $arg = $call->getArgs()[0] ?? null;
            if ($arg === null) {
                continue;
            }

            $value = $arg->value;
            if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_) {
                $connectionId = $value->value;
            } else {
                // dynamic connection names can not be checked statically
                continue;
            }

            if (isset($checked[$connectionId])) {
                continue;
            }

            $checked[$connectionId] = true;

            if ($this->connectionRepository->get($connectionId) === null) {
                // this is only a warning since on import or deploy the action is created before the connection
                $violations[] = new Violation('The connection "' . $connectionId . '" does not exist, available connections are: ' . $this->getAvailableConnections(), self::FIELD, $call->getStartLine(), Severity::WARNING);
            }
        }

        return $violations;
    }

    /**
     * Collects all getConnection calls on the connector variable, it follows the PHP scope rules: an arrow function
     * inherits the variable, a closure only if it imports it through "use" and a function, method or class never
     *
     * @param Node|array<mixed> $node
     * @param list<Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall> $calls
     */
    private function findConnectorCalls(Node|array $node, string $name, array &$calls): void
    {
        if (is_array($node)) {
            foreach ($node as $child) {
                if ($child instanceof Node || is_array($child)) {
                    $this->findConnectorCalls($child, $name, $calls);
                }
            }

            return;
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike) {
            // functions and classes (also anonymous classes) have their own scope
            return;
        }

        if ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            if ($this->hasParam($node, $name)) {
                // the variable is shadowed by a parameter
                return;
            }

            if ($node instanceof Node\Expr\Closure && !$this->hasUse($node, $name)) {
                return;
            }

            $this->findConnectorCalls($node->getStmts(), $name, $calls);
            return;
        }

        if (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && $node->var instanceof Node\Expr\Variable
            && $node->var->name === $name
            && $node->name instanceof Node\Identifier
            && $node->name->toLowerString() === 'getconnection') {
            $calls[] = $node;
        }

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $subNode = $node->$subNodeName;
            if ($subNode instanceof Node || is_array($subNode)) {
                $this->findConnectorCalls($subNode, $name, $calls);
            }
        }
    }

    private function hasParam(Node\Expr\Closure|Node\Expr\ArrowFunction $closure, string $name): bool
    {
        foreach ($closure->params as $param) {
            if ($param->var instanceof Node\Expr\Variable && $param->var->name === $name) {
                return true;
            }
        }

        return false;
    }

    private function hasUse(Node\Expr\Closure $closure, string $name): bool
    {
        foreach ($closure->uses as $use) {
            if ($use->var->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @return iterable<Node\Stmt>
     */
    private function getTopLevelStatements(array $stmts): iterable
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                yield from $stmt->stmts;
            } else {
                yield $stmt;
            }
        }
    }

    private function getAvailableConnections(): string
    {
        $names = [];
        foreach ($this->connectionRepository->getAll() as $connection) {
            $names[] = '"' . $connection->getName() . '"';
        }

        return count($names) > 0 ? implode(', ', $names) : 'none';
    }
}
