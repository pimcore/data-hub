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

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ServiceTrait;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\Element\Data\MarkerHotspotItem;
use Pimcore\Model\Property;

/**
 * @internal
 */
final class DocumentFolderType extends ObjectType
{
    use ServiceTrait;

    /**
     *
     * @throws \Exception
     */
    public function __construct(Service $graphQlService)
    {
        $this->graphQlService = $graphQlService;
        $documentFolderType = $this->getGraphQlService()->getDocumentTypeDefinition('_document_folder');

        $config = [
            'name' => 'property_documentfolder',
            'fields' => [
                'name' => [
                    'type' => Type::string(),
                    'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                        if ($value instanceof MarkerHotspotItem || $value instanceof Property) {
                            return $value->getName();
                        }
                    },
                ],
                ...PropertyInheritanceFields::getFields(),
                'type' => [
                    'type' => Type::string(),
                    'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) {
                        if ($value instanceof MarkerHotspotItem || $value instanceof Property) {
                            return $value->getType();
                        }
                    },
                ],
                'document' => [
                    'type' => $documentFolderType,
                    'resolve' => static function ($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null) use ($graphQlService) {
                        $element = null;
                        if ($value instanceof MarkerHotspotItem) {
                            $element = \Pimcore\Model\Element\Service::getElementById($value->getType(), $value->getValue());
                        } elseif ($value instanceof Property) {
                            $element = $value->getData();
                        }
                        if ($element) {
                            if (!WorkspaceHelper::checkPermission($element, 'read')) {
                                return null;
                            }

                            $data = new ElementDescriptor($element);
                            $graphQlService->extractData($data, $element, $args, $context, $resolveInfo);

                            return $data;
                        }

                        return null;
                    },

                ]]];

        parent::__construct($config);
    }
}
