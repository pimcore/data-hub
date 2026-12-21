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
use Pimcore\Model\Document\Editable\Renderlet;
use Pimcore\Model\Element;

/**
 * @internal
 */
final class RenderletType extends ObjectType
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
                    'name' => 'document_editableRenderlet',
                    'fields' => [
                        '_editableType' => [
                            'type' => Type::string(),
                            'resolve' => self::resolveRenderlet(static fn (Renderlet $r) => $r->getType()),
                        ],
                        '_editableName' => [
                            'type' => Type::string(),
                            'resolve' => self::resolveRenderlet(static fn (Renderlet $r) => $r->getName()),
                        ],
                        'id' => [
                            'type' => Type::int(),
                            'resolve' => self::resolveRenderlet(
                                static fn (Renderlet $r) => self::isTargetReadable($r) ? $r->getId() : null,
                            ),
                        ],
                        'type' => [
                            'type' => Type::string(),
                            'resolve' => self::resolveRenderlet(
                                static fn (Renderlet $r) => self::isTargetReadable($r)
                                    ? ($r->getData()['type'] ?? null)
                                    : null,
                            ),
                        ],
                        'subtype' => [
                            'type' => Type::string(),
                            'resolve' => self::resolveRenderlet(
                                static fn (Renderlet $r) => self::isTargetReadable($r) ? $r->getSubtype() : null,
                            ),
                        ],
                        'relation' => [
                            'type' => $anyTargetType,
                            'resolve' => static function (
                                $value = null,
                                $args = [],
                                $context = [],
                                ?ResolveInfo $resolveInfo = null,
                            ) use ($graphQlService) {
                                if (!$value instanceof Renderlet) {
                                    return null;
                                }

                                // getO() does not lazy-load and $o is stripped when the
                                // document is serialized into the core cache, so resolve
                                // the target explicitly (like Renderlet::frontend() does).
                                $value->load();

                                $target = $value->getO();
                                if (!$target instanceof Element\ElementInterface) {
                                    return null;
                                }

                                // don't leak unpublished elements (Relation::getElement() filters these too)
                                if (
                                    Element\Service::doHideUnpublished($target)
                                    && !Element\Service::isPublished($target)
                                ) {
                                    return null;
                                }

                                if (!WorkspaceHelper::checkPermission($target, 'read')) {
                                    return null;
                                }

                                $desc = new ElementDescriptor($target);
                                $graphQlService->extractData($desc, $target, $args, $context, $resolveInfo);

                                return $desc;
                            },
                        ],
                    ],
                ];
            self::$instance = new static($config);
        }

        return self::$instance;
    }

    /**
     * Whether the endpoint may read the renderlet's target; a renderlet without a target is readable.
     *
     * @throws \Exception
     */
    private static function isTargetReadable(Renderlet $r): bool
    {
        $r->load();

        $target = $r->getO();
        if (!$target instanceof Element\ElementInterface) {
            return true;
        }

        return WorkspaceHelper::checkPermission($target, 'read');
    }

    /**
     * Wraps a field resolver so it only runs for a Renderlet editable.
     *
     * @param callable(Renderlet): mixed $resolver
     */
    private static function resolveRenderlet(callable $resolver): \Closure
    {
        return static function ($value = null) use ($resolver) {
            if ($value instanceof Renderlet) {
                return $resolver($value);
            }

            return null;
        };
    }
}
