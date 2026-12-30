<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\GraphQL\PropertyType;

use GraphQL\Type\Definition\Type;
use Pimcore\Model\Property;

/**
 * @internal
 */
final class PropertyInheritanceFields
{
    /**
     * @return array<string, array{type: Type, resolve: \Closure(mixed): ?bool}>
     */
    public static function getFields(): array
    {
        return [
            'inheritable' => [
                'type' => Type::boolean(),
                'resolve' => static fn (mixed $value): ?bool => $value instanceof Property
                    ? $value->getInheritable()
                    : null,
            ],
            'inherited' => [
                'type' => Type::boolean(),
                'resolve' => static fn (mixed $value): ?bool => $value instanceof Property
                    ? $value->getInherited()
                    : null,
            ],
        ];
    }
}
