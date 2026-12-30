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
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;

class WorkspaceParentRuleTest extends Unit
{
    private const CONFIG_NAME = 'wsparenttest';

    private Document\Folder $folder;

    private Document\Page $parentPage;

    private Document\Page $childPage;

    private Document\Page $sibling;

    private bool $hadCache = false;

    private mixed $oldCache = null;

    private function key(): string
    {
        return 'datahub_workspace_permissions_' . self::CONFIG_NAME . '_document';
    }

    protected function _before(): void
    {
        $this->hadCache = RuntimeCache::isRegistered($this->key());
        $this->oldCache = $this->hadCache ? RuntimeCache::get($this->key()) : null;

        $this->folder = new Document\Folder();
        $this->folder->setKey('ws-parent-folder');
        $this->folder->setParentId(1);
        $this->folder->save();

        $this->parentPage = $this->page('ws-parent-page', $this->folder->getId());
        $this->childPage = $this->page('ws-child-page', $this->parentPage->getId());
        $this->sibling = $this->page('ws-sibling-page', $this->folder->getId());
    }

    protected function _after(): void
    {
        $this->folder->delete();
        if ($this->hadCache) {
            RuntimeCache::set($this->key(), $this->oldCache);
        } else {
            RuntimeCache::getInstance()->offsetUnset($this->key());
        }
    }

    private function page(string $key, int $parentId): Document\Page
    {
        $page = new Document\Page();
        $page->setKey($key);
        $page->setParentId($parentId);
        $page->setPublished(true);
        $page->save();

        return $page;
    }

    private function config(): Configuration
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getName')->willReturn(self::CONFIG_NAME);

        return $configuration;
    }

    private function workspaceOn(Document $document): void
    {
        RuntimeCache::set($this->key(), [$document->getId() => [
            'cid' => $document->getId(), 'cpath' => $document->getRealFullPath(),
            'create' => 0, 'read' => 1, 'update' => 0, 'delete' => 0,
        ]]);
    }

    private function allowed(Document $document): bool
    {
        return WorkspaceHelper::isAllowed($document, $this->config(), 'read');
    }

    public function testNonFolderParentPageIsNotReadable(): void
    {
        $this->workspaceOn($this->childPage);

        $this->assertFalse($this->allowed($this->parentPage));
    }

    public function testRootPageIsNotReadable(): void
    {
        $this->workspaceOn($this->childPage);

        $this->assertFalse($this->allowed(Document::getById(1)));
    }

    public function testWorkspaceChildAndSiblingBehaviour(): void
    {
        $this->workspaceOn($this->childPage);

        $this->assertTrue($this->allowed($this->childPage));
        $this->assertFalse($this->allowed($this->sibling));
    }

    public function testAncestorFolderStaysReadable(): void
    {
        $this->workspaceOn($this->childPage);

        $this->assertTrue($this->allowed($this->folder));
    }

    public function testRootWorkspaceGrantsRootPage(): void
    {
        $root = Document::getById(1);
        RuntimeCache::set($this->key(), [1 => [
            'cid' => 1, 'cpath' => '/', 'create' => 0, 'read' => 1, 'update' => 0, 'delete' => 0,
        ]]);

        $this->assertTrue($this->allowed($root));
        $this->assertTrue($this->allowed($this->parentPage));
    }
}
