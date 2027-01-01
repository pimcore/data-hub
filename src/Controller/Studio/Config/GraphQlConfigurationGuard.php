<?php
declare(strict_types=1);

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\Controller\Studio\Config;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\GraphQl\GraphQlConfigPolicy;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The detail and update routes read and write a configuration in the GraphQL shape, so they answer
 * 404 for a configuration of another adapter, which has its own editor and save checks.
 *
 * A missing configuration is left to the service, which reports it.
 *
 * @internal
 */
final class GraphQlConfigurationGuard
{
    /**
     * @throws NotFoundHttpException
     */
    public function ensureGraphQl(string $name): void
    {
        $this->ensureGraphQlType(Configuration::getByName($name), $name);
    }

    /**
     * @throws NotFoundHttpException
     */
    public function ensureGraphQlType(?Configuration $configuration, string $name): void
    {
        if ($configuration instanceof Configuration && $configuration->getType() !== GraphQlConfigPolicy::CONFIG_TYPE) {
            throw new NotFoundHttpException('Datahub configuration ' . $name . ' is not a GraphQL configuration.');
        }
    }
}
