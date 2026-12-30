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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;

/**
 * For a single element the most specific workspace (longest path on the element or its ancestors) decides each
 * right. Reading is additionally allowed on the parent folders of a readable workspace.
 */
class WorkspaceHelperPermissionTest extends Unit
{
    private const CONFIG_NAME = 'workspace_helper_permission_test';

    private const CACHE_KEY = 'datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset';

    private const RIGHTS = ['create', 'read', 'update', 'delete'];

    private const SUB_FOLDER = '/pub/hidden';

    private bool $wasCached = false;

    private mixed $previousCache = null;

    protected function setUp(): void
    {
        $this->wasCached = RuntimeCache::isRegistered(self::CACHE_KEY);
        $this->previousCache = $this->wasCached ? RuntimeCache::load(self::CACHE_KEY) : null;
    }

    protected function tearDown(): void
    {
        if ($this->wasCached) {
            RuntimeCache::save($this->previousCache, self::CACHE_KEY);
        } else {
            RuntimeCache::getInstance()->offsetUnset(self::CACHE_KEY);
        }
    }

    public function testMoreSpecificWorkspaceWithoutRightsWinsOverGrantingParent(): void
    {
        $this->workspaces([10 => ['/pub', self::RIGHTS], 11 => [self::SUB_FOLDER, []]]);
        $hidden = $this->element(11, self::SUB_FOLDER, $this->element(10, '/pub'));
        $secret = $this->element(12, '/pub/hidden/secret.txt', $hidden);

        foreach (self::RIGHTS as $right) {
            $this->assertFalse($this->isAllowed($hidden, $right), $right . ' on the workspace folder');
            $this->assertFalse($this->isAllowed($secret, $right), $right . ' below the workspace folder');
        }
    }

    public function testNewElementBelowAWorkspaceWithoutRightsIsRefused(): void
    {
        $this->workspaces([10 => ['/pub', self::RIGHTS], 11 => [self::SUB_FOLDER, []]]);
        $hidden = $this->element(11, self::SUB_FOLDER, $this->element(10, '/pub'));
        $unsaved = $this->element(null, '/pub/hidden/new.txt', $hidden);

        $this->assertFalse($this->isAllowed($unsaved, 'create'));
    }

    public function testMoreSpecificGrantingWorkspaceWinsOverParentWithoutRights(): void
    {
        $this->workspaces([10 => ['/closed', []], 11 => ['/closed/open', self::RIGHTS]]);
        $closed = $this->element(10, '/closed');
        $open = $this->element(11, '/closed/open', $closed);
        $file = $this->element(12, '/closed/open/file.txt', $open);

        foreach (self::RIGHTS as $right) {
            $this->assertTrue($this->isAllowed($file, $right), $right);
        }
        $this->assertFalse($this->isAllowed($closed, 'update'));
    }

    public function testTheOrderOfTheWorkspaceRowsDoesNotMatter(): void
    {
        $this->workspaces([11 => [self::SUB_FOLDER, []], 10 => ['/pub', self::RIGHTS]]);
        $secret = $this->element(
            12,
            '/pub/hidden/secret.txt',
            $this->element(11, self::SUB_FOLDER, $this->element(10, '/pub'))
        );

        $this->assertFalse($this->isAllowed($secret, 'read'));
    }

    public function testElementWithoutOwnWorkspaceInheritsTheNearestOne(): void
    {
        $this->workspaces([10 => ['/pub', ['read']]]);
        $file = $this->element(13, '/pub/a/file.txt', $this->element(12, '/pub/a', $this->element(10, '/pub')));

        $this->assertTrue($this->isAllowed($file, 'read'));
        $this->assertFalse($this->isAllowed($file, 'update'));
    }

    public function testParentFolderOfAReadableWorkspaceIsReadableOnly(): void
    {
        $this->workspaces([10 => ['/pub', []], 12 => ['/pub/a/open', self::RIGHTS]]);
        $pub = $this->element(10, '/pub');
        $parent = $this->element(11, '/pub/a', $pub);

        $this->assertTrue($this->isAllowed($pub, 'read'));
        $this->assertTrue($this->isAllowed($parent, 'read'));
        $this->assertFalse($this->isAllowed($parent, 'update'));
        $this->assertFalse($this->isAllowed($parent, 'create'));
        $this->assertFalse($this->isAllowed($parent, 'delete'));
    }

    public function testParentThatIsNoFolderIsNotReadable(): void
    {
        $this->workspaces([12 => ['/pub/a/open', ['read']]]);
        $pub = $this->element(10, '/pub');

        $this->assertFalse($this->isAllowed($this->element(11, '/pub/a', $pub, 'image'), 'read'));
        $this->assertTrue($this->isAllowed($this->element(11, '/pub/a', $pub), 'read'));
    }

    public function testParentFolderIsComparedByWholeFolderNames(): void
    {
        $this->workspaces([12 => ['/pub-archive/open', ['read']]]);

        $this->assertFalse($this->isAllowed($this->element(10, '/pub'), 'read'));
    }

    public function testParentFolderWithUnderscoreInThePathIsReadable(): void
    {
        $this->workspaces([12 => ['/my_folder/open', ['read']]]);

        $this->assertTrue($this->isAllowed($this->element(11, '/my_folder'), 'read'));
    }

    public function testRootIsReadableWhenAnyWorkspaceBelowItIsReadable(): void
    {
        $this->workspaces([10 => ['/pub', ['read']]]);
        $root = $this->element(1, '/');

        $this->assertTrue($this->isAllowed($root, 'read'));
        $this->assertFalse($this->isAllowed($root, 'update'));
    }

    public function testRootWorkspaceAppliesUnlessAMoreSpecificOneExists(): void
    {
        $this->workspaces([1 => ['/', ['read', 'update']], 10 => ['/pub', []]]);
        $root = $this->element(1, '/');
        $other = $this->element(11, '/other', $root);
        $pub = $this->element(10, '/pub', $root);

        $this->assertTrue($this->isAllowed($other, 'update'));
        $this->assertFalse($this->isAllowed($pub, 'update'));
        $this->assertFalse($this->isAllowed($pub, 'read'));
    }

    public function testNothingIsAllowedWithoutAWorkspace(): void
    {
        $this->workspaces([]);

        $this->assertFalse($this->isAllowed($this->element(10, '/pub'), 'read'));
    }

    /**
     * @param array<int, array{string, string[]}> $workspaces element id => [path, granted rights]
     */
    private function workspaces(array $workspaces): void
    {
        $lookupTable = [];
        foreach ($workspaces as $id => [$path, $granted]) {
            $row = ['cid' => $id, 'cpath' => $path];
            foreach (self::RIGHTS as $right) {
                $row[$right] = in_array($right, $granted, true) ? 1 : 0;
            }
            $lookupTable[$id] = $row;
        }

        RuntimeCache::save($lookupTable, self::CACHE_KEY);
    }

    private function element(?int $id, string $path, ?Asset $parent = null, string $type = 'folder'): Asset
    {
        $element = $this->createMock(Asset::class);
        $element->method('getId')->willReturn($id);
        $element->method('getParent')->willReturn($parent);
        $element->method('getRealFullPath')->willReturn($path);
        $element->method('getType')->willReturn($type);

        return $element;
    }

    private function isAllowed(Asset $element, string $right): bool
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getName')->willReturn(self::CONFIG_NAME);

        return WorkspaceHelper::isAllowed($element, $configuration, $right);
    }
}
