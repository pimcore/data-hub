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

namespace Pimcore\Bundle\DataHubBundle\Event\GraphQL;

final class AssetTypeEvents
{
    /**
     * Fired while the GraphQL `asset` type is built, after its core fields are defined. A listener can add
     * fields to the type; core fields cannot be replaced.
     *
     * @Event("Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\AssetTypeFieldsEvent")
     *
     * @var string
     */
    const FIELDS = 'pimcore.datahub.graphql.asset.type.fields';
}
