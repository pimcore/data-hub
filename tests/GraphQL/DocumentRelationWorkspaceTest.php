<?php

declare(strict_types=1);

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL;

use ArrayObject;
use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\RelationsType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\RelationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentResolver\Hardlink;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\RelationHelper;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Relation;
use Pimcore\Model\Document\Editable\Relations;
use ReflectionClass;

class DocumentRelationWorkspaceTest extends Unit
{
    private const CONFIG_NAME = 'relwstest';

    private Document\Page $allowed;

    private Document\Page $denied;

    protected function _before(): void
    {
        $this->allowed = $this->page('rel-ws-allowed');
        $this->denied = $this->page('rel-ws-denied');
    }

    protected function _after(): void
    {
        $this->allowed->delete();
        $this->denied->delete();
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, null);
        RuntimeCache::set('datahub_workspace_permissions_' . self::CONFIG_NAME . '_document', null);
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

    private function info(): ResolveInfo
    {
        $info = (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
        $info->fieldNodes = new ArrayObject();

        return $info;
    }

    /**
     * Service is final on this line and cannot be doubled, so the container instance is used.
     */
    private function service(): Service
    {
        return Pimcore::getContainer()->get(Service::class);
    }

    public function testRelationOutsideWorkspaceIsNotResolved(): void
    {
        $this->useWorkspace(false);
        $service = $this->service();

        $result = RelationHelper::processRelation($this->denied, $service, [], [], $this->info());

        $this->assertNull($result);
    }

    public function testRelationInsideWorkspaceIsResolved(): void
    {
        $this->useWorkspace(false);
        $service = $this->service();

        $result = RelationHelper::processRelation($this->allowed, $service, [], [], $this->info());

        $this->assertInstanceOf(ElementDescriptor::class, $result);
        $this->assertSame($this->allowed->getId(), (int)$result['id']);
    }

    public function testRelationResolvedWhenPermissionCheckSkipped(): void
    {
        $this->useWorkspace(true);
        $service = $this->service();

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
            $resolver->setGraphQLService($this->service());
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

        $service = $this->service();
        $property = (new ReflectionClass(RelationsType::class))->getProperty('instance');
        $property->setValue(null, null);
        $resolve = RelationsType::getInstance($service)->getField('relations')->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    private function resolveRelationField(string $field, Relation $editable): mixed
    {
        $service = $this->service();
        $property = (new ReflectionClass(RelationType::class))->getProperty('instance');
        $property->setValue(null, null);
        $type = RelationType::getInstance($service);
        $resolve = $type->getField($field)->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }
}
