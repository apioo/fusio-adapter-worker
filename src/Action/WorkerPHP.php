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

namespace Fusio\Adapter\Worker\Action;

use Fusio\Adapter\Worker\Connection\Worker;
use Fusio\Adapter\Worker\Validator\PhpCodeValidator;
use Fusio\Engine\Action\RuntimeInterface;
use Fusio\Engine\Action\Severity;
use Fusio\Engine\Action\ValidatableInterface;
use Fusio\Engine\Action\Violation;
use Fusio\Engine\Form\Source\PhpCode;
use Fusio\Engine\Form\SourceInterface;
use Fusio\Engine\Form\SourceResolverInterface;
use Fusio\Engine\Inflection\ClassName;
use Fusio\Engine\ParametersInterface;
use Fusio\Engine\Repository;
use Fusio\Engine\Worker\ExecuteBuilderInterface;

/**
 * WorkerPHP
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org
 */
class WorkerPHP extends WorkerAbstract implements SourceResolverInterface, ValidatableInterface
{
    private PhpCodeValidator $codeValidator;
    private Repository\ConnectionInterface $connectionRepository;

    public function __construct(RuntimeInterface $runtime, ExecuteBuilderInterface $executeBuilder, PhpCodeValidator $codeValidator, Repository\ConnectionInterface $connectionRepository)
    {
        parent::__construct($runtime, $executeBuilder);

        $this->codeValidator = $codeValidator;
        $this->connectionRepository = $connectionRepository;
    }

    public function getName(): string
    {
        return 'Worker-PHP';
    }

    /**
     * The code is validated on the Fusio server but it is executed at the remote worker, this means i.e. the syntax is
     * checked against the PHP version of the server and not every connection type is supported by the worker
     */
    public function validate(ParametersInterface $config): array
    {
        return array_merge(
            $this->validateWorker($config->get('worker')),
            $this->codeValidator->validate($config->get('code')),
        );
    }

    public function resolveFormSource(ParametersInterface $configuration): ?SourceInterface
    {
        $code = $configuration->get('code');
        if (empty($code) || !is_string($code)) {
            return null;
        }

        return new PhpCode($code);
    }

    protected function getLanguage(): string
    {
        return 'php';
    }

    /**
     * @return list<Violation>
     */
    private function validateWorker(mixed $worker): array
    {
        if ((!is_string($worker) && !is_int($worker)) || $worker === '') {
            return [new Violation('No worker connection provided', 'worker')];
        }

        $connection = $this->connectionRepository->get($worker);
        if ($connection === null) {
            // this is only a warning since on import or deploy the action is created before the connection
            return [new Violation('The worker connection "' . $worker . '" does not exist', 'worker', severity: Severity::WARNING)];
        }

        if (ClassName::unserialize($connection->getClass()) !== Worker::class) {
            return [new Violation('The connection "' . $worker . '" is not a worker connection, it must be of the type "' . ClassName::serialize(Worker::class) . '"', 'worker')];
        }

        return [];
    }
}
