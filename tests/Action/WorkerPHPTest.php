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

namespace Fusio\Adapter\Worker\Tests\Action;

use Fusio\Adapter\Worker\Action\WorkerPHP;
use Fusio\Adapter\Worker\Validator\PhpCodeValidator;
use Fusio\Engine\Action\RuntimeInterface;
use Fusio\Engine\Action\Violation;
use Fusio\Engine\Model\Connection;
use Fusio\Engine\Parameters;
use Fusio\Engine\Repository;
use Fusio\Engine\Worker\ExecuteBuilderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WorkerPHPTest
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org/
 */
class WorkerPHPTest extends TestCase
{
    private const CODE = <<<'PHP'
<?php

use Fusio\Worker;
use Fusio\Engine;
use Psr\Log\LoggerInterface;

return function(Worker\ExecuteRequest $request, Worker\ExecuteContext $context, Engine\ConnectorInterface $connector, Engine\Response\FactoryInterface $response, Engine\DispatcherInterface $dispatcher, LoggerInterface $logger) {
    return $response->build(200, [], ['hello' => 'world']);
};
PHP;

    #[DataProvider('validateProvider')]
    public function testValidate(mixed $worker, mixed $code, string $expect): void
    {
        $violations = $this->newAction()->validate(new Parameters(['worker' => $worker, 'code' => $code]));

        $this->assertSame($expect, implode("\n", array_map(fn (Violation $violation) => (string) $violation, $violations)));
    }

    /**
     * @return array<string, array{mixed, mixed, string}>
     */
    public static function validateProvider(): array
    {
        return [
            'valid' => [
                'Worker',
                self::CODE,
                '',
            ],
            'valid_by_id' => [
                2,
                self::CODE,
                '',
            ],
            'no_worker' => [
                null,
                self::CODE,
                '[worker] No worker connection provided',
            ],
            'unknown_worker' => [
                'Unknown',
                self::CODE,
                '[worker] Warning: The worker connection "Unknown" does not exist',
            ],
            'no_worker_connection' => [
                'System',
                self::CODE,
                '[worker] The connection "System" is not a worker connection, it must be of the type "Fusio.Adapter.Worker.Connection.Worker"',
            ],
            'invalid_code' => [
                'Worker',
                "<?php\n\nreturn 'foo';\n",
                '[code line 3] The returned value must be a closure i.e. "return function(...) { ... };"',
            ],
            'invalid_both' => [
                null,
                '',
                "[worker] No worker connection provided\n[code] No code provided",
            ],
        ];
    }

    private function newAction(): WorkerPHP
    {
        $connections = [
            'System' => new Connection(1, 'System', 'Fusio.Impl.Connection.System', []),
            'Worker' => new Connection(2, 'Worker', 'Fusio.Adapter.Worker.Connection.Worker', []),
        ];

        $repository = $this->createStub(Repository\ConnectionInterface::class);
        $repository->method('getAll')->willReturn(array_values($connections));
        $repository->method('get')->willReturnCallback(function (string|int $id) use ($connections) {
            foreach ($connections as $connection) {
                if ($connection->getName() === $id || $connection->getId() === $id) {
                    return $connection;
                }
            }

            return null;
        });

        return new WorkerPHP(
            $this->createStub(RuntimeInterface::class),
            $this->createStub(ExecuteBuilderInterface::class),
            new PhpCodeValidator($repository),
            $repository,
        );
    }
}
