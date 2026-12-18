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
use Pimcore\Model\Document\Editable\Relations;

/**
 * @internal
 */
final class RelationsType extends ObjectType
{
    /** @var static|null */
    protected static $instance;

    /**
     *
     * @return static
     *
     * @throws \Exception
     */
    public static function getInstance(Service $graphQlService)
    {
        if (!self::$instance) {
            $anyTargetType = $graphQlService->buildGeneralType('anytarget');

            $config =
                [
                    'name' => 'document_editableRelations',
                    'fields' => [
                        '_editableType' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relations) {
                                    return $value->getType();
                                }
                            },
                        ],
                        '_editableName' => [
                            'type' => Type::string(),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                                if ($value instanceof Relations) {
                                    return $value->getName();
                                }
                            },
                        ],
                        'relations' => [
                            'type' => Type::listOf($anyTargetType),
                            'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) use ($graphQlService) {
                                $targets = $value instanceof Relations ? $value->getElements() : null;
                                if ($targets) {
                                    $targets = array_filter(
                                        $targets,
                                        static fn ($target) => WorkspaceHelper::checkPermission($target, 'read')
                                    );
                                }
                                if (!$targets) {
                                    return null;
                                }

                                $result = [];
                                foreach ($targets as $target) {
                                    if (!WorkspaceHelper::isFolderReadAllowed($target)) {
                                        continue;
                                    }

                                    $data = new ElementDescriptor($target);
                                    $graphQlService->extractData($data, $target, $args, $context, $resolveInfo);
                                    $result[] = $data;
                                }

                                return $result;
                            },
                        ],
                    ],
                ];
            self::$instance = new static($config);
        }

        return self::$instance;
    }
}
