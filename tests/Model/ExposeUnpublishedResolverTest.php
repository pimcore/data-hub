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
use GraphQL\Type\Schema;
use GraphQL\Utils\SchemaPrinter;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassTypeDefinitions;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Query\QueryType as RootQueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\Element as ElementResolver;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Factory;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The `exposeUnpublished` security setting decides whether the endpoint's read surface answers for an
 * unpublished element, and every root query has to give the same answer.
 *
 * These cases drive the resolvers, not the setting: the gate may not depend on the ambient
 * DataObject::doHideUnpublished(), which is what turns the object listing's setUnpublished(false)
 * into `published = 1` in core and which this bundle neither sets nor can rely on (it is false in a
 * sub-request, in an in-process caller and inside core's own Concrete::getRelationData()). The two
 * cases that switch it off assert exactly that.
 *
 * This is a Model test because it needs the suite's class definition and a database: the object
 * getter and the listing are SQL, and the elements have to be real rows to be loaded at all.
 *
 * The setting-on expectations are written out here rather than compared against responses captured
 * from the base branch: there is no tests/_data fixture of those responses. These cases therefore
 * establish that every gated path answers for an unpublished element again once the setting is on,
 * not that each response is byte-identical to the one the base branch gives.
 */
class ExposeUnpublishedResolverTest extends Unit
{
    private const CLASS_NAME = 'DataHubTestEntity';

    private const CONFIGURATION = 'configuration';

    /**
     * An id no element has, for the message the unpublished object has to be answered with.
     */
    private const MISSING_ID = 999999999;

    private Service $service;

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

    public function testUnpublishedObjectByIdIsAnsweredLikeAnIdThatDoesNotExist(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $this->assertSame(
            "object with id:'" . $object->getId() . "' not found",
            $this->objectGetterError(['id' => $object->getId()], $configuration)
        );
        $this->assertSame(
            "object with id:'" . self::MISSING_ID . "' not found",
            $this->objectGetterError(['id' => self::MISSING_ID], $configuration)
        );
    }

    public function testUnpublishedObjectByFullpathIsAnsweredLikeAFullpathThatDoesNotExist(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);
        $missingPath = $object->getRealFullPath() . '-does-not-exist';

        $this->assertSame(
            "object with fullpath:'" . $object->getRealFullPath() . "' not found",
            $this->objectGetterError(['fullpath' => $object->getRealFullPath()], $configuration)
        );
        $this->assertSame(
            "object with fullpath:'" . $missingPath . "' not found",
            $this->objectGetterError(['fullpath' => $missingPath], $configuration)
        );
    }

    /**
     * The query the getter builds only hides the object while the ambient static is on, so the gate
     * has to be applied to the loaded element as well.
     */
    public function testUnpublishedObjectIsHiddenWhileTheAmbientHideUnpublishedIsOff(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);
        AbstractObject::setHideUnpublished(false);

        $this->assertSame(
            "object with id:'" . $object->getId() . "' not found",
            $this->objectGetterError(['id' => $object->getId()], $configuration)
        );
    }

    public function testPublishedObjectIsReturnedWhileTheSettingIsOff(): void
    {
        $object = $this->object(true);
        $configuration = $this->useConfiguration(false);

        $result = $this->objectResolver($configuration)
            ->resolveObjectGetter(null, ['id' => $object->getId()], $this->context($configuration), $this->resolveInfo());

        $this->assertSame($object->getId(), $result['id']);
    }

    public function testUnpublishedObjectIsReturnedWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $result = $this->objectResolver($configuration)
            ->resolveObjectGetter(null, ['id' => $object->getId()], $this->context($configuration), $this->resolveInfo());

        $this->assertSame($object->getId(), $result['id']);
    }

    /**
     * A mutation result is resolved by the same resolver, built without the enforcement flag
     * (src/GraphQL/Mutation/MutationType.php), so it still answers for the object it just wrote.
     */
    public function testTheMutationResultPathDoesNotEnforceTheSetting(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $result = $this->objectResolver($configuration, false)
            ->resolveObjectGetter(null, ['id' => $object->getId()], $this->context($configuration), $this->resolveInfo());

        $this->assertSame($object->getId(), $result['id']);
    }

    /**
     * Every root query field binds the resolver that getResolver() builds, so that is where the
     * enforcement has to be switched on.
     */
    public function testTheResolverTheRootQueriesBindEnforcesTheSetting(): void
    {
        $unpublished = $this->document(false);
        $published = $this->document(true);
        $configuration = $this->useConfiguration(false);
        $resolver = $this->rootQueryResolver();

        $this->assertNull(
            $resolver->resolveDocumentGetter(null, ['id' => $unpublished->getId()], $this->context($configuration), $this->resolveInfo())
        );
        $this->assertSame(
            $published->getId(),
            $resolver->resolveDocumentGetter(null, ['id' => $published->getId()], $this->context($configuration), $this->resolveInfo())['id'] ?? null
        );
    }

    public function testListingRefusesPublishedFalseWhileTheSettingIsOff(): void
    {
        $published = $this->object(true);
        $configuration = $this->useConfiguration(false);

        try {
            $this->listedIds($configuration, ['ids' => [$published->getId()], 'published' => false]);
            $this->fail('a listing may not accept published: false while the setting is off');
        } catch (ClientSafeException $exception) {
            $this->assertStringContainsString('exposeUnpublished', $exception->getMessage());
        }
    }

    public function testListingAcceptsPublishedFalseWhileTheSettingIsOn(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $ids = $this->listedIds($configuration, [
            'ids' => [$published->getId(), $unpublished->getId()],
            'published' => false,
        ]);

        $this->assertSame([$published->getId(), $unpublished->getId()], $ids);
    }

    public function testListingLeavesOutUnpublishedObjectsWhileTheSettingIsOff(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(false);
        // the listing's own condition has to hide it, not the ambient static
        AbstractObject::setHideUnpublished(false);

        $args = ['ids' => [$published->getId(), $unpublished->getId()]];

        $this->assertSame([$published->getId()], $this->listedIds($configuration, $args));
        $this->assertSame(1, $this->listedTotalCount($configuration, $args));
    }

    public function testListingReturnsUnpublishedObjectsWhileTheSettingIsOn(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(true);
        AbstractObject::setHideUnpublished(false);

        $args = ['ids' => [$published->getId(), $unpublished->getId()]];

        $this->assertSame([$published->getId(), $unpublished->getId()], $this->listedIds($configuration, $args));
    }

    public function testUnpublishedDocumentResolvesToNullWhileTheSettingIsOff(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->documentGetter($document, $configuration));
    }

    public function testPublishedDocumentIsReturnedWhileTheSettingIsOff(): void
    {
        $document = $this->document(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame($document->getId(), $this->documentGetter($document, $configuration)['id'] ?? null);
    }

    public function testUnpublishedDocumentIsReturnedWhileTheSettingIsOn(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame($document->getId(), $this->documentGetter($document, $configuration)['id'] ?? null);
    }

    public function testUnpublishedDocumentFolderGetterResolvesToNullWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->folderGetter('document', $folder, $configuration));
    }

    public function testUnpublishedDocumentFolderGetterIsReturnedWhileTheSettingIsOn(): void
    {
        $folder = $this->documentFolder(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame($folder->getId(), $this->folderGetter('document', $folder, $configuration)['id'] ?? null);
    }

    public function testPublishedDocumentFolderGetterIsReturnedWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame($folder->getId(), $this->folderGetter('document', $folder, $configuration)['id'] ?? null);
    }

    /**
     * Neither folder getter restricts the type of the element it resolves, so an unpublished element
     * reached through one is gated like the same element reached through its own getter.
     */
    public function testObjectFolderGetterResolvesToNullForAnUnpublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->folderGetter('object', $object, $configuration));
    }

    public function testObjectFolderGetterReturnsAnUnpublishedObjectWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $configuration)['id'] ?? null
        );
    }

    public function testObjectFolderGetterReturnsAPublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $configuration)['id'] ?? null
        );
    }

    /**
     * Object folders and asset folders have no published state, so the setting may not reach them.
     *
     * @dataProvider unpublishableFolderTypes
     */
    public function testFolderGetterOfATypeWithoutAPublishedStateIsUnaffected(string $elementType, bool $expose): void
    {
        $folder = $elementType === 'object' ? $this->objectFolder() : $this->assetFolder();
        $configuration = $this->useConfiguration($expose);

        $this->assertSame(
            $folder->getId(),
            $this->folderGetter($elementType, $folder, $configuration)['id'] ?? null
        );
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function unpublishableFolderTypes(): array
    {
        return [
            'object folder, setting off' => ['object', false],
            'object folder, setting on' => ['object', true],
            'asset folder, setting off' => ['asset', false],
            'asset folder, setting on' => ['asset', true],
        ];
    }

    public function testParentResolvesToNullForAnUnpublishedParentWhileTheSettingIsOff(): void
    {
        $parent = $this->document(false);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->parentOf($child, $configuration));
    }

    public function testParentReturnsAnUnpublishedParentWhileTheSettingIsOn(): void
    {
        $parent = $this->document(false);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(true);

        $this->assertSame($parent->getId(), $this->parentOf($child, $configuration)['id'] ?? null);
    }

    public function testParentReturnsAPublishedParentWhileTheSettingIsOff(): void
    {
        $parent = $this->document(true);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(false);

        $this->assertSame($parent->getId(), $this->parentOf($child, $configuration)['id'] ?? null);
    }

    public function testDocumentFolderGetterByFullpathResolvesToNullForAnUnpublishedFolderWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(false);

        $this->assertNull($this->folderGetter('document', $folder, $this->useConfiguration(false), true));
    }

    public function testDocumentFolderGetterByFullpathReturnsAnUnpublishedFolderWhileTheSettingIsOn(): void
    {
        $folder = $this->documentFolder(false);

        $this->assertSame(
            $folder->getId(),
            $this->folderGetter('document', $folder, $this->useConfiguration(true), true)['id'] ?? null
        );
    }

    public function testObjectFolderGetterByFullpathResolvesToNullForAnUnpublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(false);

        $this->assertNull($this->folderGetter('object', $object, $this->useConfiguration(false), true));
    }

    public function testObjectFolderGetterByFullpathReturnsAnUnpublishedObjectWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $this->useConfiguration(true), true)['id'] ?? null
        );
    }

    public function testParentResolvesToNullForAnUnpublishedObjectParentWhileTheSettingIsOff(): void
    {
        $parent = $this->object(false);
        $child = $this->object(true, $parent->getId());

        $this->assertNull($this->parentOf($child, $this->useConfiguration(false)));
    }

    public function testParentReturnsAnUnpublishedObjectParentWhileTheSettingIsOn(): void
    {
        $parent = $this->object(false);
        $child = $this->object(true, $parent->getId());

        $this->assertSame($parent->getId(), $this->parentOf($child, $this->useConfiguration(true))['id'] ?? null);
    }

    /**
     * The setting reaches `parent` only: core's getChildren() and getSiblings() leave unpublished
     * elements out on their own, and have to keep doing so with the setting in either position.
     *
     * @dataProvider settingPositions
     */
    public function testChildrenAndSiblingsExcludeAnUnpublishedChildWhateverTheSetting(bool $expose): void
    {
        $parent = $this->document(true);
        $published = $this->document(true, $parent->getId());
        $unpublished = $this->document(false, $parent->getId());
        $configuration = $this->useConfiguration($expose);

        $this->assertSame([$published->getId()], $this->childIdsOf($parent, $configuration));
        $this->assertSame([], $this->siblingIdsOf($published, $configuration));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function settingPositions(): array
    {
        return ['setting off' => [false], 'setting on' => [true]];
    }

    /**
     * Create and update document mutations return the written document through a resolver built
     * without the enforcement flag (src/GraphQL/Mutation/MutationType.php), so an unpublished
     * document is still returned while the setting is off.
     */
    public function testTheDocumentMutationResultPathDoesNotEnforceTheSetting(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(false);

        $result = $this->objectResolver($configuration, false)
            ->resolveDocumentGetter(null, ['id' => $document->getId()], $this->context($configuration), $this->resolveInfo());

        $this->assertSame($document->getId(), $result['id'] ?? null);
    }

    /**
     * The same type, built twice from configurations that differ only in the setting, prints the same
     * schema, so introspection cannot tell the two endpoints apart.
     */
    public function testTheQuerySchemaIsIdenticalWhateverTheSetting(): void
    {
        $off = $this->printedQuerySchema(false);
        $on = $this->printedQuerySchema(true);

        $this->assertSame($off, $on);
        $this->assertStringContainsString('published: Boolean', $off);
        $this->assertStringNotContainsString('exposeUnpublished', $off);
    }

    private function printedQuerySchema(bool $exposeUnpublished): string
    {
        $configuration = $this->useConfiguration($exposeUnpublished);
        $configuration->setConfiguration(array_replace_recursive($configuration->getConfiguration(), [
            'schema' => ['queryEntities' => [self::CLASS_NAME => ['id' => self::CLASS_NAME]]],
        ]));
        $context = ['clientname' => 'datahub-expose-unpublished-resolver-test', self::CONFIGURATION => $configuration];

        ClassTypeDefinitions::build($this->service, $context);
        $queryType = new RootQueryType(
            $this->service,
            \Pimcore::getContainer()->get(LocaleServiceInterface::class),
            \Pimcore::getContainer()->get(Factory::class),
            new EventDispatcher(),
            [],
            $context
        );

        return SchemaPrinter::doPrint(new Schema(['query' => $queryType]));
    }

    /**
     * @param array<string, mixed> $args
     */
    private function objectGetterError(array $args, Configuration $configuration): string
    {
        try {
            $this->objectResolver($configuration)
                ->resolveObjectGetter(null, $args, $this->context($configuration), $this->resolveInfo());
        } catch (ClientSafeException $exception) {
            return $exception->getMessage();
        }

        $this->fail('the object getter answered for ' . json_encode($args));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return int[]
     */
    private function listedIds(Configuration $configuration, array $args): array
    {
        $connection = $this->objectResolver($configuration)
            ->resolveListing(null, $args, $this->context($configuration), $this->resolveInfo());

        $ids = array_map(
            static fn (Concrete $object): int => $object->getId(),
            $connection['edges']()
        );
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function listedTotalCount(Configuration $configuration, array $args): int
    {
        $connection = $this->objectResolver($configuration)
            ->resolveListing(null, $args, $this->context($configuration), $this->resolveInfo());

        return $connection['totalCount']();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function documentGetter(Document $document, Configuration $configuration): ?array
    {
        return $this->objectResolver($configuration)
            ->resolveDocumentGetter(null, ['id' => $document->getId()], $this->context($configuration), $this->resolveInfo());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function folderGetter(
        string $elementType,
        ElementInterface $folder,
        Configuration $configuration,
        bool $byFullpath = false
    ): ?array {
        $getter = 'resolve' . ucfirst($elementType) . 'FolderGetter';
        $args = $byFullpath ? ['fullpath' => $folder->getRealFullPath()] : ['id' => $folder->getId()];

        return $this->objectResolver($configuration)
            ->$getter(null, $args, $this->context($configuration), $this->resolveInfo());
    }

    private function parentOf(ElementInterface $child, Configuration $configuration): mixed
    {
        return $this->elementResolver($child)
            ->resolveParent(['id' => $child->getId()], [], $this->context($configuration), $this->resolveInfo());
    }

    /**
     * @return int[]
     */
    private function childIdsOf(ElementInterface $parent, Configuration $configuration): array
    {
        $children = $this->elementResolver($parent)
            ->resolveChildren(['id' => $parent->getId()], [], $this->context($configuration), $this->resolveInfo());

        return array_map(static fn (array $child): int => $child['id'], array_values($children));
    }

    /**
     * @return int[]
     */
    private function siblingIdsOf(ElementInterface $element, Configuration $configuration): array
    {
        $siblings = $this->elementResolver($element)
            ->resolveSiblings(['id' => $element->getId()], [], $this->context($configuration), $this->resolveInfo());

        return array_map(static fn (array $sibling): int => $sibling['id'], array_values($siblings));
    }

    private function elementResolver(ElementInterface $element): ElementResolver
    {
        $elementType = $element instanceof Document ? 'document' : 'object';

        // the tree union answers from a type map that it only fills in getTypes(), which the schema
        // build calls before any query runs; the object one needs the class types built first
        if ($elementType === 'object') {
            ClassTypeDefinitions::build($this->service, [self::CONFIGURATION => RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)[self::CONFIGURATION]]);
        }
        $this->service->buildGeneralType($elementType . '_tree')->getTypes();

        return new ElementResolver($elementType, $this->service);
    }

    /**
     * The resolver the root query fields bind, built the way the schema builds it. The root type is
     * final and its constructor builds the whole schema, so only the factory method is exercised.
     */
    private function rootQueryResolver(): QueryType
    {
        $rootQueryType = (new \ReflectionClass(RootQueryType::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RootQueryType::class, 'eventDispatcher'))->setValue($rootQueryType, new EventDispatcher());
        (new \ReflectionProperty(RootQueryType::class, 'graphQlService'))->setValue($rootQueryType, $this->service);

        return \Closure::bind(
            static fn (RootQueryType $queryType): QueryType => $queryType->getResolver(),
            null,
            RootQueryType::class
        )($rootQueryType);
    }

    private function objectResolver(Configuration $configuration, bool $enforceExposeUnpublished = true): QueryType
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

    private function object(bool $published, int $parentId = 1): Concrete
    {
        $className = 'Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;

        /** @var Concrete $object */
        $object = new $className();
        $object->setOmitMandatoryCheck(true);
        $object->setParentId($parentId);
        $object->setKey('datahub-expose-unpublished-' . uniqid());
        $object->setPublished($published);
        $object->save();

        return $this->created[] = $object;
    }

    private function document(bool $published, int $parentId = 1): Document\Page
    {
        $page = new Document\Page();
        $page->setParentId($parentId);
        $page->setKey('datahub-expose-unpublished-' . uniqid());
        $page->setPublished($published);
        $page->save();

        return $this->created[] = $page;
    }

    private function documentFolder(bool $published): Document\Folder
    {
        $folder = new Document\Folder();
        $folder->setParentId(1);
        $folder->setKey('datahub-expose-unpublished-' . uniqid());
        $folder->setPublished($published);
        $folder->save();

        return $this->created[] = $folder;
    }

    private function objectFolder(): DataObject\Folder
    {
        $folder = new DataObject\Folder();
        $folder->setParentId(1);
        $folder->setKey('datahub-expose-unpublished-' . uniqid());
        $folder->save();

        return $this->created[] = $folder;
    }

    private function assetFolder(): Asset\Folder
    {
        $folder = new Asset\Folder();
        $folder->setParentId(1);
        $folder->setFilename('datahub-expose-unpublished-' . uniqid());
        $folder->save();

        return $this->created[] = $folder;
    }

    /**
     * Registers the endpoint configuration the resolvers read from the runtime context, and returns it
     * for the resolver and the GraphQL context.
     */
    private function useConfiguration(bool $exposeUnpublished): Configuration
    {
        $configuration = new Configuration('graphql', '/1', 'datahub-expose-unpublished-resolver-test');
        $configuration->setConfiguration([
            'schema' => [
                'queryEntities' => [],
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
            'clientname' => 'datahub-expose-unpublished-resolver-test',
            self::CONFIGURATION => $configuration,
        ]);

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Configuration $configuration): array
    {
        return [self::CONFIGURATION => $configuration];
    }

    private function resolveInfo(): ResolveInfo
    {
        $info = $this->createStub(ResolveInfo::class);
        $info->fieldNodes = new \ArrayObject();

        return $info;
    }
}
