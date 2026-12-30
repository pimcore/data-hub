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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\Resolver;

use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\UnionType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\FieldHelper\AbstractFieldHelper;
use Pimcore\Bundle\DataHubBundle\GraphQL\PropertyType\ElementPropertyType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ElementTagTrait;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ServiceTrait;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service as ElementService;
use Pimcore\Model\Property;

/**
 * @internal
 */
class Element
{
    use ServiceTrait, ElementTagTrait;

    /** @var string */
    protected $elementType;

    public function __construct(string $elementType, Service $graphQlService)
    {
        $this->elementType = $elementType;
        $this->setGraphQLService($graphQlService);
    }

    /**
     * @param array $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws \Exception
     */
    public function resolveTag($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $element = ElementService::getElementById($this->elementType, $value['id']);

        if ($element) {
            $result = $this->getTags('document', $element->getId());
            if ($result) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param array            $value
     *
     * @return array|Property[]|null
     *
     * @throws ClientSafeException
     */
    public function resolveProperties($value = null, array $args = [], array $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $elementId = $value['id'];
        $element = ElementService::getElementById($this->elementType, $elementId);

        if (!$element) {
            throw new ClientSafeException('element ' . $this->elementType . ' ' . $elementId . ' not found');
        }

        if (isset($args['keys'])) {
            $result = [];
            $properties = $element->getProperties();
            /** @var Property $property */
            foreach ($properties as $property) {
                if (in_array($property->getName(), $args['keys'])) {
                    $result[] = $property;
                }
            }
        } else {
            $result = $element->getProperties();
        }

        $readable = array_filter($result, static fn (Property $property) => ElementPropertyType::isReadable($property));

        return array_values($readable);
    }

    /**
     * @param array $value
     * @param array $args
     * @param array $context
     *
     * @return ElementDescriptor|null
     *
     * @throws \Exception
     */
    public function resolveParent($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $element = ElementService::getElementById($this->elementType, $value['id']);
        if ($element) {
            $parent = $element->getParent();
            if ($parent) {
                return $this->extractSingleElement($parent, $args, $context, $resolveInfo);
            }
        }

        return null;
    }

    /**
     * @param array $value
     * @param array $args
     * @param array $context
     *
     * @return array
     *
     * @throws \Exception
     */
    public function resolveChildren($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $element = ElementService::getElementById($this->elementType, $value['id']);
        if ($element) {
            $arguments = $this->composeArguments($args);

            return $this->extractMultipleElements($element->getChildren(...$arguments), $args, $context, $resolveInfo);
        }

        return [];
    }

    /**
     * @param array $value
     * @param array $args
     * @param array $context
     *
     * @return array
     *
     * @throws \Exception
     */
    public function resolveSiblings($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $element = ElementService::getElementById($this->elementType, $value['id']);
        if ($element) {
            $arguments = $this->composeArguments($args);

            return $this->extractMultipleElements($element->getSiblings(...$arguments), $args, $context, $resolveInfo);
        }

        return [];
    }

    public function resolveModificationDate(
        array|ElementDescriptor $value
    ): ?string {
        $id = $value['id'] ?? null;
        if (!$id) {
            return null;
        }
        $element = ElementService::getElementById($this->elementType, $id);
        if (!$element) {
            return null;
        }

        return $this->getGraphQlService()->getFormattedDateTimeStringFromTimestamp(
            $element->getModificationDate()
        );
    }

    public function resolveCreationDate(
        array|ElementDescriptor $value
    ): ?string {
        $id = $value['id'] ?? null;
        if (!$id) {
            return null;
        }
        $element = ElementService::getElementById($this->elementType, $id);
        if (!$element) {
            return null;
        }

        return $this->getGraphQlService()->getFormattedDateTimeStringFromTimestamp(
            $element->getCreationDate()
        );
    }

    /**
     * @param array $args
     *
     * @return array
     */
    protected function composeArguments($args = [])
    {
        $arguments = [];
        if ($this->elementType === 'object') {
            $arguments[] = isset($args['objectTypes']) ? $args['objectTypes'] : [AbstractObject::OBJECT_TYPE_OBJECT, AbstractObject::OBJECT_TYPE_FOLDER];
        }

        return $arguments;
    }

    /**
     * @param Asset\Listing|DataObject\Listing|Document\Listing|array $elements
     * @param array $args
     * @param array $context
     * @param ResolveInfo|null $resolveInfo
     *
     * @return array
     *
     * @throws \Exception
     */
    protected function extractMultipleElements($elements, $args, $context, $resolveInfo)
    {
        $result = [];
        if ($elements) {
            foreach ($elements as $element) {
                $result[] = $this->extractSingleElement($element, $args, $context, $resolveInfo);
            }
        }

        return array_filter($result);
    }

    /**
     * @param ElementInterface $element
     * @param array $args
     * @param array $context
     * @param ResolveInfo|null $resolveInfo
     *
     * @return ElementDescriptor|null
     *
     * @throws \Exception
     */
    protected function extractSingleElement($element, $args, $context, $resolveInfo)
    {
        // Check Workspace permissions
        if (!WorkspaceHelper::checkPermission($element, 'read')) {
            return null;
        }

        if (!$this->isElementReadableBySchema($element)) {
            return null;
        }

        $data = new ElementDescriptor($element);
        $data['id'] = $element->getId();

        // Check element type
        $treeType = $this->getTreeType();
        $elementType = $treeType->resolveType($data, $context, $resolveInfo);
        if (in_array($elementType, $treeType->getTypes(), true)) {
            $this->getFieldHelper()->extractData($data, $element, $args, $context, $resolveInfo);

            return $data;
        }

        return null;
    }

    /**
     * Non-folder assets and documents are only readable if the endpoint enables reading them.
     */
    protected function isElementReadableBySchema(ElementInterface $element): bool
    {
        $service = $this->getGraphQlService();

        if ($element instanceof Asset && !$element instanceof Asset\Folder) {
            return $service->querySchemaEnabled('asset') || $service->querySchemaEnabled('asset_listing');
        }

        if ($element instanceof Document && !$element instanceof Document\Folder) {
            return (bool) $service->querySchemaEnabled('document');
        }

        return true;
    }

    /**
     * @return UnionType|null
     */
    protected function getTreeType()
    {
        switch ($this->elementType) {
            case 'asset':
                return $this->getGraphQlService()->buildGeneralType('asset_tree');
            case 'document':
                return $this->getGraphQlService()->buildGeneralType('document_tree');
            case 'object':
                return $this->getGraphQlService()->buildGeneralType('object_tree');
            default:
                trigger_error('unknown element type');
        }

        return null;
    }

    /**
     * @return AbstractFieldHelper|null
     */
    protected function getFieldHelper()
    {
        switch ($this->elementType) {
            case 'asset':
                return $this->getGraphQLService()->getAssetFieldHelper();
            case 'document':
                return $this->getGraphQLService()->getDocumentFieldHelper();
            case 'object':
                return $this->getGraphQLService()->getObjectFieldHelper();
            default:
                trigger_error('unknown element type');
        }

        return null;
    }
}
