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

use Fusio\Engine\Form\Source\PhpCode;
use Fusio\Engine\Form\SourceInterface;
use Fusio\Engine\Form\SourceResolverInterface;
use Fusio\Engine\ParametersInterface;

/**
 * WorkerPHP
 *
 * @author  Christoph Kappestein <christoph.kappestein@gmail.com>
 * @license http://www.apache.org/licenses/LICENSE-2.0
 * @link    https://www.fusio-project.org
 */
class WorkerPHP extends WorkerAbstract implements SourceResolverInterface
{
    public function getName(): string
    {
        return 'Worker-PHP';
    }

    public function resolveFormSource(ParametersInterface $configuration): ?SourceInterface
    {
        $code = $configuration->get('code');
        if (empty($code) || !is_string($code)) {
            return null;
        }

        return new PhpCode($code);
    }

    /**
     * @psalm-return 'php'
     */
    protected function getLanguage(): string
    {
        return 'php';
    }
}
