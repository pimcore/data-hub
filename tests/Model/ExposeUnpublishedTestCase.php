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

namespace Pimcore\Bundle\DataHubBundle\Tests\Model;

use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The elements, the endpoint configuration and the resolver that the `exposeUnpublished` cases are
 * driven through. The cases themselves sit with the surface they gate:
 * {@see ExposeUnpublishedResolverTest} for the single getters and the object listing,
 * {@see ExposeUnpublishedFolderAndTreeTest} for the folder getters, `parent` and the tree fields.
 *
 * These cases drive the resolvers, not the setting: the gate may not depend on the ambient
 * DataObject::doHideUnpublished(), which is what turns the object listing's setUnpublished(false)
 * into `published = 1` in core and which this bundle neither sets nor can rely on (it is false in a
 * sub-request, in an in-process caller and inside core's own Concrete::getRelationData()). The cases
 * that switch it off assert exactly that.
 *
 * This is a Model test because it needs the suite's class definition and a database: the object
 * getter and the listing are SQL, and the elements have to be real rows to be loaded at all.
 *
 * The setting-on expectations are written out rather than compared against responses captured from
 * the base branch: there is no tests/_data fixture of those responses. These cases therefore
 * establish that every gated path answers for an unpublished element again once the setting is on,
 * not that each response is byte-identical to the one the base branch gives.
 */
abstract class ExposeUnpublishedTestCase extends Unit
{
    protected const CLASS_NAME = 'DataHubTestEntity';

    protected const CONFIGURATION = 'configuration';

    protected const CLIENT_NAME = 'datahub-expose-unpublished-resolver-test';

    /**
     * Prefix of every element key this fixture creates, so a leftover row is recognisable.
     */
    private const KEY_PREFIX = 'datahub-expose-unpublished-';

    protected Service $service;

    /**
     * Created elements in creation order, deleted in reverse so a parent outlives its children.
     *
     * @var ElementInterface[]
     */
    private array $created = [];

    private mixed $backupContext = null;

    private bool $backupHideUnpublishedObjects = false;

    private bool $backupHideUnpublishedDocuments = false;

    protected function _before(): void
    {
        $this->service = \Pimcore::getContainer()->get(Service::class);

        $this->backupContext = RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            ? RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            : null;

        $this->backupHideUnpublishedObjects = AbstractObject::doHideUnpublished();
        $this->backupHideUnpublishedDocuments = Document::doHideUnpublished();

        // the endpoint route is reached with the static on, so this is the state to test the gates in
        AbstractObject::setHideUnpublished(true);
        Document::setHideUnpublished(true);
    }

    protected function _after(): void
    {
        AbstractObject::setHideUnpublished($this->backupHideUnpublishedObjects);
        Document::setHideUnpublished($this->backupHideUnpublishedDocuments);

        foreach (array_reverse($this->created) as $element) {
            $element->delete();
        }
        $this->created = [];

        if ($this->backupContext !== null) {
            RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->backupContext);
        } else {
            RuntimeCache::getInstance()->offsetUnset(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        }
    }

    protected function object(bool $published, int $parentId = 1): Concrete
    {
        $className = 'Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;

        /** @var Concrete $object */
        $object = new $className();
        $object->setOmitMandatoryCheck(true);
        $object->setParentId($parentId);
        $object->setKey(self::KEY_PREFIX . uniqid());
        $object->setPublished($published);
        $object->save();
        $this->created[] = $object;

        return $object;
    }

    protected function document(bool $published, int $parentId = 1): Document\Page
    {
        $page = new Document\Page();
        $page->setParentId($parentId);
        $page->setKey(self::KEY_PREFIX . uniqid());
        $page->setPublished($published);
        $page->save();
        $this->created[] = $page;

        return $page;
    }

    protected function documentFolder(bool $published): Document\Folder
    {
        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey(self::KEY_PREFIX . uniqid());
        $folder->setPublished($published);
        $folder->save();
        $this->created[] = $folder;

        return $folder;
    }

    protected function objectFolder(): DataObject\Folder
    {
        $folder = new DataObject\Folder();
        $folder->setParentId(1);
        $folder->setKey(self::KEY_PREFIX . uniqid());
        $folder->save();
        $this->created[] = $folder;

        return $folder;
    }

    protected function assetFolder(): Asset\Folder
    {
        $folder = new Asset\Folder();
        $folder->setParentId(1);
        $folder->setFilename(self::KEY_PREFIX . uniqid());
        $folder->save();
        $this->created[] = $folder;

        return $folder;
    }

    /**
     * Registers the endpoint configuration the resolvers read from the runtime context, and returns it
     * for the resolver and the GraphQL context.
     */
    protected function useConfiguration(bool $exposeUnpublished): Configuration
    {
        $configuration = new Configuration('graphql', '/1', self::CLIENT_NAME);
        $configuration->setConfiguration([
            'schema' => [
                // the class has to be a query entity of the endpoint: the object tree union answers from
                // ClassTypeDefinitions::getAll(true), which keeps only the built types the endpoint lists
                // here, and Element::extractSingleElement() returns null for an element whose type is not
                // in that union — so `parent` would answer null for every object, setting or no setting
                'queryEntities' => [self::CLASS_NAME => ['id' => self::CLASS_NAME]],
                'specialEntities' => [
                    'document' => ['read' => true],
                    'document_folder' => ['read' => true],
                    'object_folder' => ['read' => true],
                    'asset_folder' => ['read' => true],
                ],
            ],
            'security' => [
                'skipPermissionCheck' => true,
                'exposeUnpublished' => $exposeUnpublished,
            ],
        ]);

        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, [
            'clientname' => self::CLIENT_NAME,
            self::CONFIGURATION => $configuration,
        ]);

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    protected function context(Configuration $configuration): array
    {
        return [self::CONFIGURATION => $configuration];
    }

    protected function resolveInfo(): ResolveInfo
    {
        $info = $this->createStub(ResolveInfo::class);
        $info->fieldNodes = new \ArrayObject();

        return $info;
    }

    protected function objectResolver(Configuration $configuration, bool $enforceExposeUnpublished = true): QueryType
    {
        // the workspace check is covered elsewhere; only the published gate is under test here
        $resolver = new QueryType(
            new EventDispatcher(),
            ClassDefinition::getByName(self::CLASS_NAME),
            $configuration,
            true,
            $enforceExposeUnpublished
        );
        $resolver->setGraphQLService($this->service);

        return $resolver;
    }
}
