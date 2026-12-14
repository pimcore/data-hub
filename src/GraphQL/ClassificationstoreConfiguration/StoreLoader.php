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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration;

use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\Exception\NotFoundException;

/**
 * Loads one store by its numeric id for the configuration resolver.
 *
 * @internal
 */
final class StoreLoader
{
    public function load(int $id): ?StoreConfig
    {
        try {
            $store = new StoreConfig();
            $store->getDao()->getById($id);

            return $store;
        } catch (NotFoundException) {
            return null;
        }
    }
}
