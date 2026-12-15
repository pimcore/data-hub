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

use Pimcore\Model\DataObject\ClassDefinition;

/**
 * Loads a class definition by name through its listing, so the resolver holds no static call into the model.
 *
 * @internal
 */
class ClassDefinitionReader
{
    public function byName(string $name): ?ClassDefinition
    {
        $listing = new ClassDefinition\Listing();
        $listing->setCondition('`name` = ?', [$name]);

        return $listing->load()[0] ?? null;
    }
}
