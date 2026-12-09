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

use Pimcore;
use Pimcore\Bundle\DataHubBundle\Command\Configuration\RebuildWorkspacesCommand;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Configuration\Dao;
use Pimcore\Bundle\DataHubBundle\EventListener\DataChangeListener;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Db;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\Folder;
use Codeception\Test\Unit;
use ReflectionObject;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The workspace rows follow renames and deletes of their element also when the configuration storage does not
 * write (write target "disabled"): the stored configuration then keeps the original paths and must not be what the
 * rows are rebuilt from.
 *
 * @group model.workspace.sync
 */
class WorkspaceRowsNonWritingStorageTest extends Unit
{
    private const CONFIG_NAME = 'workspace_rows_non_writing';

    private mixed $originalParameter = null;

    /** @var Folder[] */
    private array $folders = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->originalParameter = Pimcore::getContainer()->getParameter('pimcore_data_hub');
        $this->resetConfigurationCatalog();
    }

    public function tearDown(): void
    {
        $this->setParameter($this->originalParameter);
        Configuration::getByName(self::CONFIG_NAME)?->delete();
        $this->resetConfigurationCatalog();
        foreach ($this->folders as $folder) {
            Folder::getById($folder->getId(), ['force' => true])?->delete();
        }
        $this->folders = [];

        parent::tearDown();
    }

    public function testRowFollowsASecondRename(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-first');
        $this->useNonWritingStorage();

        $this->rename($folder, 'rows-second');
        $this->rename($folder, 'rows-third');

        $this->assertSame(['/rows-third/keep'], $this->rowPaths());
    }

    public function testRowSurvivesAnotherChangeAfterARename(): void
    {
        // the other folder has a workspace too, so the second rename changes this configuration
        $other = $this->createFolder(1, 'rows-other');
        $folder = $this->createFolderWithWorkspace('rows-kept', $other);
        $this->useNonWritingStorage();

        $this->rename($folder, 'rows-kept-renamed');
        $this->rename($other, 'rows-other-renamed');

        $this->assertSame(['/rows-kept-renamed/keep', '/rows-other-renamed'], $this->rowPaths());
    }

    public function testRowIsRemovedWithItsFolder(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-deleted');
        $this->useNonWritingStorage();

        $this->rename($folder, 'rows-deleted-renamed');
        (new DataChangeListener())->onObjectDelete(
            new DataObjectEvent(Folder::getById($folder->getId(), ['force' => true]))
        );

        $this->assertSame([], $this->rowPaths());
    }

    public function testCleanupNamesThePathsNoElementHas(): void
    {
        $workspaces = ['object' => [['cpath' => '/rows-no-such-folder/keep', 'read' => true]], 'asset' => []];

        $result = WorkspaceHelper::cleanupWorkspaces($workspaces, $unresolved);

        $this->assertSame(['object' => [], 'asset' => []], $result);
        $this->assertSame(['object /rows-no-such-folder/keep'], $unresolved);
    }

    public function testRebuildCommandNamesTheConfiguredPathItCannotResolve(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-rebuilt');
        $this->useNonWritingStorage();
        $this->rename($folder, 'rows-rebuilt-renamed');

        $tester = new CommandTester(new RebuildWorkspacesCommand());
        $tester->execute(['--configs' => self::CONFIG_NAME]);

        $this->assertStringContainsString(
            "No element for workspace path 'object /rows-rebuilt/keep'",
            $tester->getDisplay()
        );
    }

    private function rename(Folder $folder, string $key): void
    {
        // a real save: it dispatches the update event with the old path, which the listener answers
        $folder = Folder::getById($folder->getId(), ['force' => true]);
        $folder->setKey($key);
        $folder->save();
    }

    private function createFolderWithWorkspace(string $key, ?Folder $withWorkspace = null): Folder
    {
        $folder = $this->createFolder(1, $key);
        $this->createFolder($folder->getId(), 'keep');

        $workspaces = [[
            'cpath' => $folder->getRealFullPath() . '/keep',
            'read' => false, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
        ]];
        if ($withWorkspace !== null) {
            $workspaces[] = [
                'cpath' => $withWorkspace->getRealFullPath(),
                'read' => true, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
            ];
        }
        $configuration = new Configuration('graphql', null, self::CONFIG_NAME, [
            'general' => ['active' => false],
            'workspaces' => ['object' => $workspaces],
        ]);
        $configuration->save();
        $this->resetConfigurationCatalog();

        return $folder;
    }

    private function createFolder(int $parentId, string $key): Folder
    {
        $folder = Folder::create(['parentId' => $parentId, 'key' => $key, 'userOwner' => 1, 'userModification' => 1]);
        if ($parentId === 1) {
            $this->folders[] = $folder;
        }

        return $folder;
    }

    /**
     * @return string[]
     */
    private function rowPaths(): array
    {
        return Db::get()->fetchFirstColumn(
            'SELECT cpath FROM plugin_datahub_workspaces_object WHERE configuration = ? ORDER BY cpath',
            [self::CONFIG_NAME]
        );
    }

    private function useNonWritingStorage(): void
    {
        $parameter = $this->originalParameter;
        $parameter['config_location']['data_hub']['write_target']['type'] = 'disabled';
        $this->setParameter($parameter);
        $this->resetConfigurationCatalog();
        $this->assertFalse(Configuration::getByName(self::CONFIG_NAME)->isWriteable());
    }

    private function setParameter(mixed $parameter): void
    {
        $container = Pimcore::getContainer();
        $reflection = new ReflectionObject($container);
        while (!$reflection->hasProperty('parameters')) {
            $reflection = $reflection->getParentClass();
        }
        $property = $reflection->getProperty('parameters');
        $parameters = $property->getValue($container);
        $parameters['pimcore_data_hub'] = $parameter;
        $property->setValue($container, $parameters);
    }

    private function resetConfigurationCatalog(): void
    {
        (new ReflectionProperty(Dao::class, '_config'))->setValue(null, null);
    }
}
