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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\Resolver;

use Codeception\Test\Unit;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\ListingEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\ListingEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\AssetListing;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Model\Asset;
use Pimcore\Model\Asset\Folder as AssetFolder;
use Symfony\Component\EventDispatcher\EventDispatcher;

class AssetListingWorkspaceBoundaryTest extends Unit
{
    private const CONFIG_NAME = 'datahub-asset-boundary-test';

    private Service $service;

    private array $context;

    /** @var Asset[] */
    private array $roots = [];

    private AssetFolder $shared;

    private AssetFolder $sharedness;

    private Asset $inShared;

    private Asset $inSharedness;

    protected function setUp(): void
    {
        $this->service = Pimcore::getContainer()->get(Service::class);

        Db::get()->executeStatement(
            'CREATE TABLE IF NOT EXISTS `plugin_datahub_workspaces_asset` ('
            . ' `cid` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . ' `cpath` VARCHAR(765) NULL DEFAULT NULL COLLATE \'utf8_general_ci\','
            . ' `configuration` VARCHAR(80) NOT NULL DEFAULT \'0\','
            . ' `create` TINYINT(1) UNSIGNED NULL DEFAULT 0,'
            . ' `read` TINYINT(1) UNSIGNED NULL DEFAULT 0,'
            . ' `update` TINYINT(1) UNSIGNED NULL DEFAULT 0,'
            . ' `delete` TINYINT(1) UNSIGNED NULL DEFAULT 0,'
            . ' PRIMARY KEY (`cid`, `configuration`))'
            . ' COLLATE=\'utf8mb4_unicode_520_ci\' ENGINE=InnoDB'
        );

        $this->shared = $this->folder('dh-boundary-shared');
        $this->sharedness = $this->folder('dh-boundary-sharedness');
        $this->inShared = $this->file('dh-boundary-in-shared.txt', $this->shared);
        $this->inSharedness = $this->file('dh-boundary-in-sharedness.txt', $this->sharedness);

        $configuration = new Configuration('graphql', '/' . self::CONFIG_NAME, self::CONFIG_NAME, [
            'security' => ['skipPermissionCheck' => false],
        ]);
        $this->context = ['clientname' => $configuration->getName(), 'configuration' => $configuration];
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->context);
    }

    protected function tearDown(): void
    {
        Db::get()->executeStatement(
            'DELETE FROM plugin_datahub_workspaces_asset WHERE configuration = ?',
            [self::CONFIG_NAME]
        );
        foreach ($this->roots as $root) {
            Asset::getById($root->getId())?->delete();
        }
    }

    private function folder(string $name): AssetFolder
    {
        Asset::getByPath('/' . $name)?->delete();
        $folder = new AssetFolder();
        $folder->setFilename($name);
        $folder->setParentId(1);
        $folder->save();
        $this->roots[] = $folder;

        return $folder;
    }

    private function file(string $name, Asset $parent): Asset
    {
        return Asset::create($parent->getId(), ['filename' => $name, 'data' => 'x']);
    }

    private function workspaceOn(Asset $asset): void
    {
        Db::get()->executeStatement(
            'INSERT INTO plugin_datahub_workspaces_asset'
            . ' (cid, cpath, configuration, `create`, `read`, `update`, `delete`) VALUES (?, ?, ?, 0, 1, 0, 0)',
            [$asset->getId(), $asset->getRealFullPath(), self::CONFIG_NAME]
        );
    }

    /** @return int[] ids matched by the SQL read condition of the listing */
    private function listedIds(): array
    {
        $dispatcher = new EventDispatcher();
        $condition = '';
        $dispatcher->addListener(
            ListingEvents::PRE_LOAD,
            static function (ListingEvent $event) use (&$condition): void {
                $condition = $event->getListing()->getCondition();
            }
        );
        (new AssetListing($this->service, $dispatcher))->resolveListing([], [], $this->context);

        $this->assertNotSame('', $condition);

        return array_map(
            'intval',
            Db::get()->fetchFirstColumn('SELECT id FROM assets WHERE ' . $condition)
        );
    }

    public function testSiblingFolderWithSharedNamePrefixIsNotListed(): void
    {
        $this->workspaceOn($this->inSharedness);

        $ids = $this->listedIds();

        $this->assertNotContains($this->shared->getId(), $ids);
    }

    public function testFolderWithSharedNamePrefixIsNotInsideWorkspace(): void
    {
        $this->workspaceOn($this->shared);

        $ids = $this->listedIds();

        $this->assertNotContains($this->sharedness->getId(), $ids);
        $this->assertNotContains($this->inSharedness->getId(), $ids);
    }

    public function testNonFolderAssetOnPathOfWorkspaceIsNotListed(): void
    {
        Db::get()->executeStatement(
            'INSERT INTO plugin_datahub_workspaces_asset'
            . ' (cid, cpath, configuration, `create`, `read`, `update`, `delete`) VALUES (?, ?, ?, 0, 1, 0, 0)',
            [999999999, $this->inShared->getRealFullPath() . '/nested.txt', self::CONFIG_NAME]
        );

        $ids = $this->listedIds();

        $this->assertNotContains($this->inShared->getId(), $ids);
        $this->assertNotContains($this->inSharedness->getId(), $ids);
    }

    public function testAncestorFolderAndWorkspaceContentStayListed(): void
    {
        $this->workspaceOn($this->inSharedness);
        $ids = $this->listedIds();
        $this->assertContains($this->sharedness->getId(), $ids);
        $this->assertContains($this->inSharedness->getId(), $ids);

        Db::get()->executeStatement(
            'DELETE FROM plugin_datahub_workspaces_asset WHERE configuration = ?',
            [self::CONFIG_NAME]
        );
        $this->workspaceOn($this->shared);
        $ids = $this->listedIds();
        $this->assertContains($this->shared->getId(), $ids);
        $this->assertContains($this->inShared->getId(), $ids);
    }
}
