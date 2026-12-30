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
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\ListingEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\ListingEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Helper;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ElementIdentificationTrait;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\PermissionInfoTrait;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ServiceTrait;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Db;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Listing;
use Pimcore\Model\DataObject\Service;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Translation;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;

final class QueryType
{
    use ServiceTrait;
    use PermissionInfoTrait;
    use ElementIdentificationTrait;

    /**
     * @var EventDispatcherInterface
     */
    private $eventDispatcher;

    /**
     * @var ClassDefinition|null
     */
    protected $class;

    /**
     * @var object
     */
    protected $configuration;

    private bool $enforceExposeUnpublished;

    /**
     * @param ClassDefinition|null $class
     * @param object $configuration
     * @param bool $omitPermissionCheck
     * @param bool $enforceExposeUnpublished only the root queries enforce it, mutation results never do
     */
    public function __construct(
        EventDispatcherInterface $eventDispatcher,
        $class = null,
        $configuration = null,
        $omitPermissionCheck = false,
        bool $enforceExposeUnpublished = false
    ) {
        $this->enforceExposeUnpublished = $enforceExposeUnpublished;
        $this->eventDispatcher = $eventDispatcher;
        $this->class = $class;
        $this->configuration = $configuration;
        $this->omitPermissionCheck = $omitPermissionCheck;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     * @param string|null $elementType
     *
     * @return array|null
     *
     * @throws ClientSafeException
     */
    public function resolveFolderGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null, $elementType = null)
    {
        if ($args && isset($args['defaultLanguage'])) {
            $this->getGraphQlService()->getLocaleService()->setLocale($args['defaultLanguage']);
        }

        $element = $this->getElementByTypeAndIdOrPath($args, $elementType);

        if (!$element) {
            return null;
        }

        if ($this->isHiddenAsUnpublished($element, $context)) {
            return null;
        }

        if (!$this->omitPermissionCheck && !WorkspaceHelper::checkPermission($element, 'read')) {
            return null;
        }

        $data = new ElementDescriptor();
        $getter = 'get' . ucfirst($elementType) . 'FieldHelper';
        $fieldHelper = $this->getGraphQlService()->$getter();
        $fieldHelper->extractData($data, $element, $args, $context, $resolveInfo);
        $data = $data->getArrayCopy();

        return $data;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws ClientSafeException
     */
    public function resolveAssetFolderGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        return $this->resolveFolderGetter($value, $args, $context, $resolveInfo, 'asset');
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws ClientSafeException
     */
    public function resolveDocumentFolderGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        return $this->resolveFolderGetter($value, $args, $context, $resolveInfo, 'document');
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws ClientSafeException
     */
    public function resolveObjectFolderGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        return $this->resolveFolderGetter($value, $args, $context, $resolveInfo, 'object');
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws ClientSafeException
     *
     *
     */
    public function resolveDocumentGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        if ($args && isset($args['defaultLanguage'])) {
            $this->getGraphQlService()->getLocaleService()->setLocale($args['defaultLanguage']);
        }

        $documentElement = $this->getElementByTypeAndIdOrPath($args, 'document');

        if (!$documentElement) {
            return null;
        }

        if ($this->isHiddenAsUnpublished($documentElement, $context)) {
            return null;
        }

        // folders are only readable when the document_folder read setting is enabled
        if (!WorkspaceHelper::isFolderReadAllowed($documentElement)) {
            return null;
        }

        if (!$this->omitPermissionCheck) {
            if (!WorkspaceHelper::checkPermission($documentElement, 'read')) {
                return null;
            }
        }

        $data = new ElementDescriptor($documentElement);
        $this->getGraphQlService()->extractData($data, $documentElement, $args, $context, $resolveInfo);
        $data = $data->getArrayCopy();

        return $data;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return ElementDescriptor|null
     *
     * @throws ClientSafeException
     */
    public function resolveAssetGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        if ($args && isset($args['defaultLanguage'])) {
            $this->getGraphQlService()->getLocaleService()->setLocale($args['defaultLanguage']);
        }

        $assetElement = $this->getElementByTypeAndIdOrPath($args, 'asset');
        if (!$assetElement) {
            return null;
        }

        if (!$this->omitPermissionCheck) {
            if (!WorkspaceHelper::checkPermission($assetElement, 'read')) {
                return null;
            }
        }

        $data = new ElementDescriptor($assetElement);
        $this->getGraphQlService()->extractData($data, $assetElement, $args, $context, $resolveInfo);

        return $data;
    }

    /**
     * @throws \Exception
     */
    public function resolveTranslationGetter(mixed $value = null, array $args = [], array $context = [], ?ResolveInfo $resolveInfo = null): array
    {
        if (empty($args['key'])) {
            throw new \Exception('Argument key is mandatory');
        }

        $domain = 'messages';
        if (isset($args['domain'])) {
            if (!is_string($args['domain']) || !Translation::isAValidDomain($args['domain'])) {
                throw new ClientSafeException('Unknown translation domain');
            }
            $domain = $args['domain'];
        }

        $languages = [];
        if (!empty($args['languages'])) {
            $languages = str_replace(' ', '', $args['languages']);
            $languages = explode(',', $languages);
        }

        $translation = Translation::getByKey($args['key'], $domain, false, false, $languages);
        if (!$translation) {
            return [];
        }

        return $this->getGraphQlService()->getObjectFieldHelper()->extractData(
            $data,
            $translation,
            $args,
            $context,
            $resolveInfo
        );
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return ElementDescriptor
     *
     * @throws ClientSafeException
     */
    public function resolveObjectGetter($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $isIdSet = $args['id'] ?? false;
        $isFullpathSet = $args['fullpath'] ?? false;

        if (!$isIdSet && !$isFullpathSet) {
            throw new ClientSafeException('object id or fullpath expected');
        }

        if ($args['defaultLanguage'] ?? false) {
            $this->getGraphQlService()->getLocaleService()->setLocale($args['defaultLanguage']);
        }

        $modelFactory = $this->getGraphQlService()->getModelFactory();
        $listClass = 'Pimcore\\Model\\DataObject\\' . ucfirst($this->class->getName()) . '\\Listing';
        /** @var Listing $objectList */
        $objectList = $modelFactory->build($listClass);
        $conditionParts = [];

        if ($isIdSet) {
            $conditionParts[] = '(id =' . $args['id'] . ')';
        }

        if ($isFullpathSet) {
            $fullpath = Service::correctPath($args['fullpath']);
            $conditionParts[] = '(CONCAT(`path`,`key`) =' . Db::get()->quote($fullpath) . ')';

        }

        $condition = implode(' AND ', $conditionParts);
        $objectList->setCondition($condition);

        $objectList->setObjectTypes([AbstractObject::OBJECT_TYPE_OBJECT, AbstractObject::OBJECT_TYPE_FOLDER, AbstractObject::OBJECT_TYPE_VARIANT]);
        $objectList->setLimit(1);
        $objectList->setUnpublished(!$this->isUnpublishedRestricted($context));
        $objectList = $objectList->load();
        if (!$objectList) {
            $errorMessage = $this->createArgumentErrorMessage($isFullpathSet, $isIdSet, $args);

            throw new ClientSafeException($errorMessage);
        }
        $object = $objectList[0];

        // setUnpublished() above is only a query optimisation: core turns it into `published = 1`
        // while the ambient DataObject::doHideUnpublished() is true, which this bundle neither sets
        // nor can rely on, so the gate is applied to the loaded element as well
        if ($this->isHiddenAsUnpublished($object, $context)) {
            $errorMessage = $this->createArgumentErrorMessage($isFullpathSet, $isIdSet, $args);

            throw new ClientSafeException($errorMessage);
        }

        if (!$this->omitPermissionCheck) {
            if (!WorkspaceHelper::checkPermission($object, 'read')) {
                throw new ClientSafeException('permission denied. check your workspace settings');
            }
        }

        $data = new ElementDescriptor($object);
        $data['id'] = $object->getId();
        $this->getGraphQlService()->extractData($data, $object, $args, $context, $resolveInfo);

        return $data;
    }

    /**
     * @param array|null $value
     * @param array $args
     * @param array $context
     *
     * @return array
     */
    public function resolveEdge($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $object = $value['node'];
        $nodeData = [];

        if ($this->omitPermissionCheck || WorkspaceHelper::checkPermission($object, 'read')) {
            $data = new ElementDescriptor();
            $fieldHelper = $this->getGraphQlService()->getObjectFieldHelper();
            $nodeData = $fieldHelper->extractData($data, $object, $args, $context, $resolveInfo);
        }

        return $nodeData;
    }

    /**
     * @param array|null $value
     * @param array $args
     * @param array $context
     *
     * @return array
     */
    public function resolveEdges($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $objectList = $value['edges']();
        $nodes = [];

        foreach ($objectList as $object) {
            if (!$this->omitPermissionCheck && !WorkspaceHelper::checkPermission($object, 'read')) {
                continue;
            }

            $nodes[] = [
                'cursor' => 'object-' . $object->getId(),
                'node' => $object,
            ];
        }

        return $nodes;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array
     *
     * @throws \Exception
     */
    public function resolveListing($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        if ($args && isset($args['defaultLanguage'])) {
            $this->getGraphQlService()->getLocaleService()->setLocale($args['defaultLanguage']);
        }

        $event = new GenericEvent(
            arguments: $args,
        );

        $this->eventDispatcher->dispatch($event, ListingEvents::PRE_BUILD);
        $args = $event->getArguments();

        $modelFactory = $this->getGraphQlService()->getModelFactory();
        $listClass = 'Pimcore\\Model\\DataObject\\' . ucfirst($this->class->getName()) . '\\Listing';
        /** @var Listing\Concrete $objectList */
        $objectList = $modelFactory->build($listClass);
        $tableName = $objectList->getDao()->getTableName();

        $conditionParts = [];
        $db = Db::get();
        if (isset($args['ids'])) {
            // Explode it and then quote it
            if (!is_array($args['ids'])) {
                $args['ids'] = explode(',', $args['ids']);
            }
            $ids = implode(', ', array_map([$db, 'quote'], $args['ids']));
            $conditionParts[] = '(id IN (' . $ids . '))';
        }
        if (isset($args['fullpaths'])) {
            $quotedFullpaths = array_map(
                static function ($fullpath) use ($db) {
                    $fullpath = trim($fullpath, " '");
                    $fullpath = Service::correctPath($fullpath);

                    return $db->quote($fullpath);
                },
                str_getcsv($args['fullpaths'], ',', "'")
            );
            $conditionParts[] = '(CONCAT(`path`,`key`) IN (' . implode(',', $quotedFullpaths) . '))';
        }

        if (isset($args['tags'])) {
            if (!is_array($args['tags'])) {
                $args['tags'] = explode(',', $args['tags']);
            }
            $tags = strtolower(implode(', ', array_map(static function ($tag) use ($db) {
                $tag = trim($tag);

                return $db->quote($tag);
            }, $args['tags'])));

            $conditionParts[] = "id IN (
                            SELECT cId FROM tags_assignment INNER JOIN tags ON tags.id = tags_assignment.tagid
                            WHERE
                                ctype = 'object' AND LOWER(tags.name) IN (" . $tags . '))';
        }

        // paging
        if (isset($args['first'])) {
            $objectList->setLimit($args['first']);
        }

        if (isset($args['after'])) {
            $objectList->setOffset($args['after']);
        }

        // sorting
        if (!empty($args['sortBy'])) {
            $objectList->setOrderKey($args['sortBy']);
            if (!empty($args['sortOrder'])) {
                $objectList->setOrder($args['sortOrder']);
            }
        }

        // Include unpublished
        if (isset($args['published']) && $args['published'] === false) {
            if ($this->isUnpublishedRestricted($context)) {
                throw new ClientSafeException(
                    'unpublished objects are not exposed, see the exposeUnpublished security setting'
                );
            }
            $objectList->setUnpublished(true);
        }

        if ($this->isUnpublishedRestricted($context)) {
            // the same gate as the single getter: core only adds this condition while the ambient
            // DataObject::doHideUnpublished() is true, and nothing in the bundle sets it
            $conditionParts[] = '(' . $db->quoteIdentifier($tableName) . '.published = 1)';
        }

        $configuration = $context['configuration'];
        if (!$configuration->skipPermisssionCheck()) {
            // check permissions
            $conditionParts[] = WorkspaceHelper::getReadPermissionCondition(
                $configuration,
                'object',
                'CONCAT(' . $db->quoteIdentifier($tableName) . '.path,' . $db->quoteIdentifier($tableName) . '.key)',
                $db->quoteIdentifier($tableName) . '.' . $db->quoteIdentifier('type')
            );
        }

        if (isset($args['filter'])) {
            $filter = json_decode($args['filter'], false);
            if (!$filter) {
                throw new ClientSafeException('unable to decode filter');
            }

            $className = $this->class->getName();
            $columns = $this->configuration->configuration['schema']['queryEntities'][$className]['columnConfig']['columns'];

            Helper::addJoins($objectList, $filter, $columns, $mappingTable);

            $filterCondition = Helper::buildSqlCondition($tableName, $filter, null, null, $mappingTable);
            $conditionParts[] = $filterCondition;
        }

        $condition = implode(' AND ', $conditionParts);
        $objectList->setCondition($condition);

        $objectList->setObjectTypes([AbstractObject::OBJECT_TYPE_OBJECT, AbstractObject::OBJECT_TYPE_FOLDER, AbstractObject::OBJECT_TYPE_VARIANT]);

        $event = new ListingEvent(
            $objectList,
            $args,
            $context,
            $resolveInfo
        );
        $this->eventDispatcher->dispatch($event, ListingEvents::PRE_LOAD);
        $objectList = $event->getListing();

        $connection = [];
        $connection['edges'] = [$objectList, 'load'];
        $connection['totalCount'] = [$objectList, 'getTotalCount'];

        return $connection;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return mixed
     */
    public function resolveListingTotalCount($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        return $value['totalCount']();
    }

    private function isUnpublishedRestricted(array $context): bool
    {
        return $this->enforceExposeUnpublished && !$context['configuration']->exposeUnpublished();
    }

    private function isHiddenAsUnpublished(?ElementInterface $element, array $context): bool
    {
        return $this->enforceExposeUnpublished
            && WorkspaceHelper::isHiddenAsUnpublished($element, $context['configuration']);
    }

    /**
     * @param bool $isFullpathSet
     * @param bool $isIdSet
     * @param array $args
     *
     * @return string
     */
    private function createArgumentErrorMessage($isFullpathSet, $isIdSet, $args)
    {
        if ($isIdSet && $isFullpathSet) {
            return 'either id or fullpath expected but not both';
        }
        if ($isIdSet) {
            return "object with id:'" . $args['id'] . "' not found";
        }
        if ($isFullpathSet) {
            return "object with fullpath:'" . $args['fullpath'] . "' not found";
        }

        return 'either id or fullpath expected';
    }
}
