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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType;

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\Document\Editable\Relation;

/**
 * @internal
 */
final class RelationType extends ObjectType
{
    protected static $instance;

    /**
     *
     * @return RelationType
     *
     * @throws \Exception
     */
    public static function getInstance(Service $graphQlService)
    {
        if (!self::$instance) {
            $anyTargetType = $graphQlService->buildGeneralType('anytarget');

            $config =
                [
                    'name' => 'document_editableRelation',
                    'fields' => [
                        '_editableType' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relation) {
                                    return $value->getType();
                                }
                            },
                        ],
                        '_editableName' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relation) {
                                    return $value->getName();
                                }
                            },
                        ],
                        'id' => [
                            'type' => Type::int(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relation) {
                                    $target = $value->getElement();
                                    if ($target && !WorkspaceHelper::checkPermission($target, 'read')) {
                                        return null;
                                    }

                                    return $value->getId();
                                }
                            },
                        ],
                        'type' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relation) {
                                    $target = $value->getElement();
                                    if ($target && !WorkspaceHelper::checkPermission($target, 'read')) {
                                        return null;
                                    }

                                    return $value->getType();
                                }
                            },
                        ],
                        'subtype' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relation) {
                                    $target = $value->getElement();
                                    if ($target && !WorkspaceHelper::checkPermission($target, 'read')) {
                                        return null;
                                    }

                                    return $value->getSubtype();
                                }
                            },
                        ],
                        'relation' => [
                            'type' => $anyTargetType,
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) use ($graphQlService) {
                                if ($value instanceof Relation) {
                                    $target = $value->getElement();
                                    if ($target) {
                                        if (!WorkspaceHelper::isFolderReadAllowed($target)) {
                                            return null;
                                        }
                                        if (!WorkspaceHelper::checkPermission($target, 'read')) {
                                            return null;
                                        }

                                        $desc = new ElementDescriptor($target);
                                        $graphQlService->extractData($desc, $target, $args, $context, $resolveInfo);

                                        return $desc;
                                    }
                                }
                            },
                        ],
                    ],
                ];
            self::$instance = new static($config);
        }

        return self::$instance;
    }
}
