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

/**
 * Loads a store by id or identifier through its listing, so the resolver holds no static call into the model.
 *
 * @internal
 */
class StoreLoader
{
    public function byId(int $id): ?StoreConfig
    {
        $listing = new StoreConfig\Listing();
        $listing->setCondition('`id` = ?', [$id]);

        return $listing->load()[0] ?? null;
    }

    public function byIdentifier(string $identifier): ?StoreConfig
    {
        $listing = new StoreConfig\Listing();
        $listing->setCondition('`identifier` = ?', [$identifier]);

        return $listing->load()[0] ?? null;
    }
}
