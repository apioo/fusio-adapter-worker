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

namespace Fusio\Adapter\Worker\Tests\Validator;

use Fusio\Adapter\Worker\Validator\PhpCodeValidator;
use Fusio\Engine\Action\Violation;
use Fusio\Engine\Model\Connection;
use Fusio\Engine\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PhpCodeValidatorTest
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org/
 */
class PhpCodeValidatorTest extends TestCase
{
    private const SIGNATURE = 'Fusio\Worker\ExecuteRequest $request, Fusio\Worker\ExecuteContext $context, Fusio\Engine\ConnectorInterface $connector, Fusio\Engine\Response\FactoryInterface $response, Fusio\Engine\DispatcherInterface $dispatcher, Psr\Log\LoggerInterface $logger';

    private const ARGUMENTS = [
        'Worker\ExecuteRequest $request',
        'Worker\ExecuteContext $context',
        'Engine\ConnectorInterface $connector',
        'Engine\Response\FactoryInterface $response',
        'Engine\DispatcherInterface $dispatcher',
        'LoggerInterface $logger',
    ];

    public function testValidate(): void
    {
        $code = <<<'PHP'
<?php

use Fusio\Worker;
use Fusio\Engine;
use Psr\Log\LoggerInterface;

return function(Worker\ExecuteRequest $request, Worker\ExecuteContext $context, Engine\ConnectorInterface $connector, Engine\Response\FactoryInterface $response, Engine\DispatcherInterface $dispatcher, LoggerInterface $logger) {
    $connection = $connector->getConnection('System');
    $name = 'Sys' . 'tem';
    $other = $connector->getConnection($name);

    return $response->ok(['data' => $connection->fetchAllAssociative('SELECT 1')]);
};
PHP;

        $this->assertSame([], $this->newValidator()->validate($code));
    }

    public function testValidateWithAttribute(): void
    {
        $code = <<<'PHP'
<?php

use Fusio\Worker;
use Fusio\Engine;
use Psr\Log\LoggerInterface;
use Fusio\Engine\Form\Attribute\Input;

return
#[Input('input', 'Input', 'text', 'Input description')]
function(Worker\ExecuteRequest $request, Worker\ExecuteContext $context, Engine\ConnectorInterface $connector, Engine\Response\FactoryInterface $response, Engine\DispatcherInterface $dispatcher, LoggerInterface $logger) {
    return $response->build(200, [], [
        'hello' => 'world',
    ]);
};
PHP;

        $this->assertSame([], $this->newValidator()->validate($code));
    }

    #[DataProvider('validSignatureProvider')]
    public function testValidateSignature(string $header, string $arguments): void
    {
        $code = "<?php\n\n" . $header . "\n\nreturn function(" . $arguments . ") {\n};\n";

        $this->assertSame([], $this->newValidator()->validate($code));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function validSignatureProvider(): array
    {
        return [
            'relative_to_use' => [
                "use Fusio\\Worker;\nuse Fusio\\Engine;\nuse Psr\\Log\\LoggerInterface;",
                implode(', ', self::ARGUMENTS),
            ],
            'fully_qualified' => [
                '',
                '\Fusio\Worker\ExecuteRequest $request, \Fusio\Worker\ExecuteContext $context, \Fusio\Engine\ConnectorInterface $connector, \Fusio\Engine\Response\FactoryInterface $response, \Fusio\Engine\DispatcherInterface $dispatcher, \Psr\Log\LoggerInterface $logger',
            ],
            'alias' => [
                "use Fusio\\Worker\\ExecuteRequest as Req;\nuse Fusio\\Worker\\ExecuteContext;\nuse Fusio\\Engine\\ConnectorInterface;\nuse Fusio\\Engine\\Response\\FactoryInterface as ResponseFactory;\nuse Fusio\\Engine\\DispatcherInterface;\nuse Psr\\Log\\LoggerInterface;",
                'Req $request, ExecuteContext $context, ConnectorInterface $connector, ResponseFactory $response, DispatcherInterface $dispatcher, LoggerInterface $logger',
            ],
            'group_use' => [
                "use Fusio\\Worker\\{ExecuteRequest, ExecuteContext};\nuse Fusio\\Engine\\{ConnectorInterface, DispatcherInterface, Response\\FactoryInterface};\nuse Psr\\Log\\LoggerInterface;",
                'ExecuteRequest $request, ExecuteContext $context, ConnectorInterface $connector, FactoryInterface $response, DispatcherInterface $dispatcher, LoggerInterface $logger',
            ],
            'namespace' => [
                "namespace Fusio\\Engine;\n\nuse Fusio\\Worker;\nuse Psr\\Log\\LoggerInterface;",
                'Worker\ExecuteRequest $request, Worker\ExecuteContext $context, ConnectorInterface $connector, Response\FactoryInterface $response, DispatcherInterface $dispatcher, LoggerInterface $logger',
            ],
            'case_insensitive' => [
                "use Fusio\\Worker;\nuse Fusio\\Engine;\nuse Psr\\Log\\LoggerInterface;",
                'worker\executerequest $request, Worker\ExecuteContext $context, Engine\ConnectorInterface $connector, Engine\Response\FactoryInterface $response, Engine\DispatcherInterface $dispatcher, LoggerInterface $logger',
            ],
        ];
    }

    /**
     * @param array<int, string> $override
     */
    #[DataProvider('invalidSignatureProvider')]
    public function testValidateInvalidSignature(array $override, string $expect): void
    {
        $arguments = array_replace(self::ARGUMENTS, $override);
        $code = "<?php\n\nuse Fusio\\Worker;\nuse Fusio\\Engine;\nuse Psr\\Log\\LoggerInterface;\n\nreturn function(" . implode(', ', array_filter($arguments)) . ") {\n};\n";

        $violations = $this->newValidator()->validate($code);

        $this->assertSame($expect, $this->joinViolations($violations));
    }

    /**
     * @return array<string, array{array<int, string>, string}>
     */
    public static function invalidSignatureProvider(): array
    {
        $prefix = '[code line 7] ';

        return [
            'untyped' => [
                [0 => '$request'],
                $prefix . 'The argument 1 is "$request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'wrong_name' => [
                [0 => 'Worker\ExecuteRequest $req'],
                $prefix . 'The argument 1 is "Fusio\Worker\ExecuteRequest $req" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'missing_use' => [
                [0 => 'ExecuteRequest $request'],
                $prefix . 'The argument 1 is "ExecuteRequest $request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'mixed' => [
                [0 => 'mixed $request'],
                $prefix . 'The argument 1 is "mixed $request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'supertype' => [
                [0 => '\JsonSerializable $request'],
                $prefix . 'The argument 1 is "JsonSerializable $request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'nullable' => [
                [0 => '?Worker\ExecuteRequest $request'],
                $prefix . 'The argument 1 is "?Fusio\Worker\ExecuteRequest $request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'union' => [
                [0 => 'Worker\ExecuteRequest|array $request'],
                $prefix . 'The argument 1 is "Fusio\Worker\ExecuteRequest|array $request" but must be "Fusio\Worker\ExecuteRequest $request"',
            ],
            'intersection' => [
                [2 => 'Engine\ConnectorInterface&\Countable $connector'],
                $prefix . 'The argument 3 is "Fusio\Engine\ConnectorInterface&Countable $connector" but must be "Fusio\Engine\ConnectorInterface $connector"',
            ],
            'by_reference' => [
                [5 => 'LoggerInterface &$logger'],
                $prefix . 'The argument 6 is "Psr\Log\LoggerInterface &$logger" but must be "Psr\Log\LoggerInterface $logger"',
            ],
            'default_value' => [
                [5 => 'LoggerInterface $logger = null'],
                $prefix . 'The argument 6 is "Psr\Log\LoggerInterface $logger = ..." but must be "Psr\Log\LoggerInterface $logger"',
            ],
            'variadic' => [
                [5 => 'LoggerInterface ...$logger'],
                $prefix . 'The argument 6 is "Psr\Log\LoggerInterface ...$logger" but must be "Psr\Log\LoggerInterface $logger"',
            ],
            'swapped' => [
                [0 => 'Worker\ExecuteContext $context', 1 => 'Worker\ExecuteRequest $request'],
                $prefix . 'The argument 1 is "Fusio\Worker\ExecuteContext $context" but must be "Fusio\Worker\ExecuteRequest $request"' . "\n" .
                $prefix . 'The argument 2 is "Fusio\Worker\ExecuteRequest $request" but must be "Fusio\Worker\ExecuteContext $context"',
            ],
            'too_few' => [
                [2 => '', 3 => '', 4 => '', 5 => ''],
                $prefix . 'The closure must have exactly 6 arguments but has 2, the signature must be "function(' . self::SIGNATURE . ')"',
            ],
            'too_many' => [
                [6 => 'string $foo'],
                $prefix . 'The closure must have exactly 6 arguments but has 7, the signature must be "function(' . self::SIGNATURE . ')"',
            ],
        ];
    }

    #[DataProvider('connectionProvider')]
    public function testValidateConnections(string $body, string $expect): void
    {
        $code = "<?php\n\nuse Fusio\\Worker;\nuse Fusio\\Engine;\nuse Psr\\Log\\LoggerInterface;\n\nreturn function(" . implode(', ', self::ARGUMENTS) . ") {\n" . $body . "\n};\n";

        $violations = $this->newValidator()->validate($code);

        $this->assertSame($expect, $this->joinViolations($violations));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function connectionProvider(): array
    {
        $unknown = '[code line 8] Warning: The connection "Unknown" does not exist, available connections are: "System", "Worker"';

        return [
            'existing' => [
                '    $connector->getConnection(\'System\');',
                '',
            ],
            'unknown' => [
                '    $connector->getConnection(\'System\'); $connector->getConnection(\'Unknown\'); $connector->getConnection(\'Unknown\');',
                $unknown,
            ],
            'dynamic' => [
                '    $connector->getConnection($request->getArguments()->get(\'name\'));',
                '',
            ],
            'other_object' => [
                '    $pool->getConnection(\'Unknown\');',
                '',
            ],
            'other_variable' => [
                '    $this->getConnection(\'Unknown\');',
                '',
            ],
            'nullsafe' => [
                '    $connector?->getConnection(\'Unknown\');',
                $unknown,
            ],
            'case_insensitive' => [
                '    $connector->GetConnection(\'Unknown\');',
                $unknown,
            ],
            'closure_with_use' => [
                '    $fn = function() use ($connector) { $connector->getConnection(\'Unknown\'); };',
                $unknown,
            ],
            'closure_without_use' => [
                '    $fn = function() { $connector->getConnection(\'Unknown\'); };',
                '',
            ],
            'closure_shadowed' => [
                '    $fn = function($connector) use ($request) { $connector->getConnection(\'Unknown\'); };',
                '',
            ],
            'arrow_function' => [
                '    $fn = fn() => $connector->getConnection(\'Unknown\');',
                $unknown,
            ],
            'arrow_function_shadowed' => [
                '    $fn = fn($connector) => $connector->getConnection(\'Unknown\');',
                '',
            ],
            'named_function' => [
                '    function foo($connector) { $connector->getConnection(\'Unknown\'); }',
                '',
            ],
            'anonymous_class' => [
                '    $obj = new class { public function foo($connector) { $connector->getConnection(\'Unknown\'); } };',
                '',
            ],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testValidateInvalid(mixed $code, string $expect): void
    {
        $violations = $this->newValidator()->validate($code);

        $this->assertSame($expect, $this->joinViolations($violations));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'empty' => [
                '',
                '[code] No code provided',
            ],
            'no_string' => [
                ['foo'],
                '[code] No code provided',
            ],
            'syntax_error' => [
                "<?php\n\nreturn function(\$request) {\n    return \$request->foo(\n};\n",
                "[code line 5] Syntax error, unexpected '}'",
            ],
            'no_open_tag' => [
                "return function(\$request) {\n};\n",
                '[code line 1] The code must start with the "<?php" open tag',
            ],
            'no_return' => [
                "<?php\n\nfunction foo() {\n}\n",
                '[code] The code must return a closure i.e. "return function(' . self::SIGNATURE . ') { ... };"',
            ],
            'no_closure' => [
                "<?php\n\nreturn 'foo';\n",
                '[code line 3] The returned value must be a closure i.e. "return function(...) { ... };"',
            ],
            'duplicate_use' => [
                "<?php\n\nuse Fusio\\Worker;\nuse Foo\\Worker;\n\nreturn function(\$request) {\n};\n",
                '[code line 4] Cannot use Foo\Worker as Worker because the name is already in use',
            ],
        ];
    }

    /**
     * @param list<Violation> $violations
     */
    private function joinViolations(array $violations): string
    {
        return implode("\n", array_map(fn (Violation $violation) => (string) $violation, $violations));
    }

    private function newValidator(): PhpCodeValidator
    {
        $connections = [
            'System' => new Connection(1, 'System', 'Fusio.Impl.Connection.System', []),
            'Worker' => new Connection(2, 'Worker', 'Fusio.Adapter.Worker.Connection.Worker', []),
        ];

        $repository = $this->createStub(Repository\ConnectionInterface::class);
        $repository->method('getAll')->willReturn(array_values($connections));
        $repository->method('get')->willReturnCallback(fn (string|int $id) => $connections[$id] ?? null);

        return new PhpCodeValidator($repository);
    }
}
