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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL;

use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\LinkDataType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\PdfType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\RelationsType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\RelationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentResolver\Hardlink;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\RelationHelper;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Relation;
use Pimcore\Model\Document\Editable\Relations;
use ReflectionClass;

class DocumentRelationWorkspaceTest extends Unit
{
    use ServiceStubTrait;

    private const CONFIG_NAME = 'relwstest';

    private Document\Page $allowed;

    private Document\Page $denied;

    /** @var array<string, array{0: bool, 1: mixed}> */
    private array $savedCache = [];

    private function cacheKeys(): array
    {
        return [
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_document',
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset',
        ];
    }

    protected function _before(): void
    {
        $this->savedCache = [];
        foreach ($this->cacheKeys() as $key) {
            $registered = RuntimeCache::isRegistered($key);
            $this->savedCache[$key] = [$registered, $registered ? RuntimeCache::get($key) : null];
        }
        $this->allowed = $this->page('rel-ws-allowed');
        $this->denied = $this->page('rel-ws-denied');
    }

    protected function _after(): void
    {
        $this->allowed->delete();
        $this->denied->delete();
        foreach ($this->savedCache as $key => [$registered, $value]) {
            if ($registered) {
                RuntimeCache::set($key, $value);
            } else {
                RuntimeCache::getInstance()->offsetUnset($key);
            }
        }
    }

    private function page(string $key): Document\Page
    {
        $page = new Document\Page();
        $page->setKey($key);
        $page->setParentId(1);
        $page->setPublished(true);
        $page->save();

        return $page;
    }

    private function useWorkspace(bool $skip): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('skipPermisssionCheck')->willReturn($skip);
        $configuration->method('getName')->willReturn(self::CONFIG_NAME);
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, ['configuration' => $configuration]);

        $row = ['cid' => $this->allowed->getId(), 'cpath' => $this->allowed->getRealFullPath(),
            'create' => 0, 'read' => 1, 'update' => 0, 'delete' => 0, ];
        RuntimeCache::set(
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_document',
            [$this->allowed->getId() => $row]
        );
    }

    private function allowAsset(Asset $asset): void
    {
        $row = ['cid' => $asset->getId(), 'cpath' => $asset->getRealFullPath(),
            'create' => 0, 'read' => 1, 'update' => 0, 'delete' => 0, ];
        RuntimeCache::set(
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset',
            [$asset->getId() => $row]
        );
    }

    private function info(): ResolveInfo
    {
        $info = (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
        // The field helper reads `fieldNodes`; without the constructor it stays uninitialized.
        $info->fieldNodes = new \ArrayObject();

        return $info;
    }

    /**
     * The real GraphQL service: the PDF and link resolvers hydrate the target through it.
     */
    private function service(): Service
    {
        return Pimcore::getContainer()->get(Service::class);
    }

    public function testRelationOutsideWorkspaceIsNotResolved(): void
    {
        $this->useWorkspace(false);
        $service = $this->createServiceStub();

        $result = RelationHelper::processRelation($this->denied, $service, [], [], $this->info());

        $this->assertNull($result);
    }

    public function testRelationInsideWorkspaceIsResolved(): void
    {
        $this->useWorkspace(false);
        $service = $this->createServiceStub();

        $result = RelationHelper::processRelation($this->allowed, $service, [], [], $this->info());

        $this->assertInstanceOf(ElementDescriptor::class, $result);
        $this->assertSame($this->allowed->getId(), (int)$result['id']);
    }

    public function testRelationResolvedWhenPermissionCheckSkipped(): void
    {
        $this->useWorkspace(true);
        $service = $this->createServiceStub();

        $result = RelationHelper::processRelation($this->denied, $service, [], [], $this->info());

        $this->assertInstanceOf(ElementDescriptor::class, $result);
    }

    public function testHardlinkSourceOutsideWorkspaceIsNotResolved(): void
    {
        $this->useWorkspace(false);
        $hardlink = new Document\Hardlink();
        $hardlink->setKey('rel-ws-hardlink');
        $hardlink->setParentId(1);
        $hardlink->setSourceId($this->denied->getId());
        $hardlink->save();

        try {
            $resolver = new Hardlink();
            $resolver->setGraphQLService($this->createServiceStub());
            $result = $resolver->resolveTarget(['id' => $hardlink->getId()], [], [], $this->info());
            $this->assertNull($result);
        } finally {
            $hardlink->delete();
        }
    }

    public function testRelationsEditableOmitsTargetsOutsideWorkspace(): void
    {
        $this->useWorkspace(false);

        $result = $this->resolveRelations([$this->denied, $this->allowed, $this->denied]);

        $this->assertCount(1, $result);
        $this->assertSame($this->allowed->getId(), (int)$result[0]['id']);
    }

    public function testRelationsEditableReturnsAllTargetsWhenPermissionCheckSkipped(): void
    {
        $this->useWorkspace(true);

        $this->assertCount(2, $this->resolveRelations([$this->denied, $this->allowed]));
    }

    /**
     * @dataProvider relationMetadataFields
     */
    public function testRelationEditableMetadataOfUnreadableTargetIsHidden(string $field): void
    {
        $this->useWorkspace(false);
        $editable = $this->relationEditable($this->denied);

        $this->assertNull($this->resolveRelationField($field, $editable));
    }

    /**
     * @dataProvider relationMetadataFields
     */
    public function testRelationEditableMetadataOfReadableTargetIsReturned(string $field): void
    {
        $this->useWorkspace(false);
        $editable = $this->relationEditable($this->allowed);

        $this->assertNotNull($this->resolveRelationField($field, $editable));
    }

    public static function relationMetadataFields(): array
    {
        return [['id'], ['type'], ['subtype']];
    }

    /**
     * The resource payload is a serialized string: Pimcore 11.2 (the lowest supported version) only accepts
     * that form, while later versions accept both the string and an array.
     */
    private function relationEditable(Document $target): Relation
    {
        $editable = new Relation();
        $editable->setDataFromResource(serialize([
            'id' => $target->getId(),
            'type' => 'document',
            'subtype' => 'page',
        ]));

        return $editable;
    }

    /**
     * @param Document[] $targets
     */
    private function resolveRelations(array $targets): array
    {
        $editable = new Relations();
        $editable->setDataFromResource(serialize(array_map(
            static fn (Document $target) => ['id' => $target->getId(), 'type' => 'document', 'subtype' => 'page'],
            $targets
        )));

        $service = $this->createServiceStub();
        $property = (new ReflectionClass(RelationsType::class))->getProperty('instance');
        $property->setValue(null, null);
        $resolve = RelationsType::getInstance($service)->getField('relations')->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    private function resolveRelationField(string $field, Relation $editable): mixed
    {
        $service = $this->createServiceStub();
        $property = (new ReflectionClass(RelationType::class))->getProperty('instance');
        $property->setValue(null, null);
        $type = RelationType::getInstance($service);
        $resolve = $type->getField($field)->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    public function testRelationFieldOfReadableTargetIsReturned(): void
    {
        $this->useWorkspace(false);

        $result = $this->resolveRelationField('relation', $this->relationEditable($this->allowed));

        $this->assertInstanceOf(ElementDescriptor::class, $result);
        $this->assertSame($this->allowed->getId(), (int)$result['id']);
    }

    public function testRelationFieldOfUnreadableTargetIsHidden(): void
    {
        $this->useWorkspace(false);

        $this->assertNull($this->resolveRelationField('relation', $this->relationEditable($this->denied)));
    }

    private function resolvePdf(Asset $asset): mixed
    {
        $editable = new Document\Editable\Pdf();
        $editable->setDataFromResource(serialize(['id' => $asset->getId()]));
        $property = (new ReflectionClass(PdfType::class))->getProperty('instance');
        $property->setValue(null, null);
        $resolve = PdfType::getInstance($this->service())->getField('pdf')->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    private function pdfAsset(string $key): Asset\Document
    {
        $asset = new Asset\Document();
        $asset->setFilename($key . '.pdf');
        $asset->setParentId(1);
        $asset->setData('%PDF-1.4');
        $asset->save();

        return $asset;
    }

    public function testPdfOfReadableAssetIsReturned(): void
    {
        $this->useWorkspace(false);
        $asset = $this->pdfAsset('rel-ws-pdf-allowed');

        try {
            $this->allowAsset($asset);
            $result = $this->resolvePdf($asset);
            $this->assertInstanceOf(ElementDescriptor::class, $result);
            $this->assertSame($asset->getId(), (int)$result['id']);
        } finally {
            $asset->delete();
        }
    }

    public function testPdfOfUnreadableAssetIsHidden(): void
    {
        $this->useWorkspace(false);
        $asset = $this->pdfAsset('rel-ws-pdf-denied');

        try {
            RuntimeCache::set('datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset', []);
            $this->assertNull($this->resolvePdf($asset));
        } finally {
            $asset->delete();
        }
    }

    private function linkEditable(Document $target, bool $internal): Document\Editable\Link
    {
        $editable = new Document\Editable\Link();
        $editable->setDataFromResource(serialize($internal ? [
            'internal' => true,
            'internalType' => 'document',
            'internalId' => $target->getId(),
            'path' => $target->getRealFullPath(),
        ] : [
            'internal' => false,
            'path' => 'https://example.com',
        ]));

        return $editable;
    }

    private function resolveLinkField(string $field, Document\Editable\Link $editable): mixed
    {
        $resolve = (new LinkDataType($this->service()))->getField($field)->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    public function testLinkMetadataOfReadableTargetIsReturned(): void
    {
        $this->useWorkspace(false);
        $editable = $this->linkEditable($this->allowed, true);

        $this->assertSame('document', $this->resolveLinkField('internalType', $editable));
        $this->assertSame($this->allowed->getId(), $this->resolveLinkField('internalId', $editable));
        $this->assertSame($this->allowed->getRealFullPath(), $this->resolveLinkField('path', $editable));
    }

    /**
     * @dataProvider linkMetadataFields
     */
    public function testLinkMetadataOfUnreadableTargetIsHidden(string $field): void
    {
        $this->useWorkspace(false);

        $this->assertNull($this->resolveLinkField($field, $this->linkEditable($this->denied, true)));
    }

    public static function linkMetadataFields(): array
    {
        return [['internalType'], ['internalId'], ['path']];
    }

    public function testLinkMetadataIsReturnedWhenPermissionCheckSkipped(): void
    {
        $this->useWorkspace(true);
        $editable = $this->linkEditable($this->denied, true);

        $this->assertSame('document', $this->resolveLinkField('internalType', $editable));
        $this->assertSame($this->denied->getId(), $this->resolveLinkField('internalId', $editable));
        $this->assertSame($this->denied->getRealFullPath(), $this->resolveLinkField('path', $editable));
    }

    public function testExternalLinkPathIsReturned(): void
    {
        $this->useWorkspace(false);

        $this->assertSame(
            'https://example.com',
            $this->resolveLinkField('path', $this->linkEditable($this->denied, false))
        );
    }
}
