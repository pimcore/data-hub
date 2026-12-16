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

use Pimcore\Bundle\DataHubBundle\Proposal\ColumnFieldResolver;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data;

/**
 * Loads a class definition by name through its listing and reads the field a column key names, brick
 * columns included, so the resolver holds no static call into the model.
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

    /**
     * The field definition a column key names, read the way the schema builder reads it.
     */
    public function field(ClassDefinition $class, string $key): ?Data
    {
        return (new ColumnFieldResolver())->field($class, $key);
    }
}
