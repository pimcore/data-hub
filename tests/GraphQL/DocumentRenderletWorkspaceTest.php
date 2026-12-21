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

use ArrayObject;
use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementType\RenderletType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Renderlet;
use ReflectionClass;

class DocumentRenderletWorkspaceTest extends Unit
{
    private const CONFIG_NAME = 'renderletwstest';

    private Document\Page $allowed;

    private Document\Page $denied;

    protected function _before(): void
    {
        $this->allowed = $this->page('renderlet-ws-allowed');
        $this->denied = $this->page('renderlet-ws-denied');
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

    private function renderlet(Document $target): Renderlet
    {
        $editable = new Renderlet();
        $editable->setDataFromResource(serialize([
            'id' => $target->getId(),
            'type' => 'document',
            'subtype' => 'page',
        ]));

        return $editable;
    }

    private function resolve(string $field, Renderlet $editable): mixed
    {
        $service = Pimcore::getContainer()->get(Service::class);
        $property = (new ReflectionClass(RenderletType::class))->getProperty('instance');
        $property->setValue(null, null);
        $resolve = RenderletType::getInstance($service)->getField($field)->resolveFn;

        return $resolve($editable, [], [], $this->info());
    }

    public function testReadableTargetIsReturned(): void
    {
        $this->useWorkspace(false);
        $editable = $this->renderlet($this->allowed);

        $relation = $this->resolve('relation', $editable);
        $this->assertInstanceOf(ElementDescriptor::class, $relation);
        $this->assertSame($this->allowed->getId(), (int)$relation['id']);
        $this->assertSame($this->allowed->getId(), $this->resolve('id', $editable));
        $this->assertSame('document', $this->resolve('type', $editable));
        $this->assertSame('page', $this->resolve('subtype', $editable));
    }

    /**
     * @dataProvider targetFields
     */
    public function testTargetOutsideWorkspaceResolvesToNull(string $field): void
    {
        $this->useWorkspace(false);

        $this->assertNull($this->resolve($field, $this->renderlet($this->denied)));
    }

    /**
     * @dataProvider targetFields
     */
    public function testTargetOutsideWorkspaceResolvesWhenPermissionCheckSkipped(string $field): void
    {
        $this->useWorkspace(true);

        $this->assertNotNull($this->resolve($field, $this->renderlet($this->denied)));
    }

    public static function targetFields(): array
    {
        return [['relation'], ['id'], ['type'], ['subtype']];
    }

    public function testRenderletWithoutTargetKeepsItsData(): void
    {
        $this->useWorkspace(false);
        $editable = new Renderlet();
        $editable->setDataFromResource(serialize(['id' => 987654321, 'type' => 'document', 'subtype' => 'page']));

        $this->assertNull($this->resolve('relation', $editable));
        $this->assertSame(987654321, $this->resolve('id', $editable));
    }
}
