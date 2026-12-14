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
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Command\Configuration\RebuildWorkspacesCommand;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Configuration\Dao;
use Pimcore\Bundle\DataHubBundle\EventListener\DataChangeListener;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Db\Helper as DbHelper;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\Folder;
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

    private const CHILD = '/keep';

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
        Db::get()->delete('plugin_datahub_workspaces_object', ['configuration' => self::CONFIG_NAME]);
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

    public function testRowFollowsAMoveIntoAnotherParent(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-move');
        $target = $this->createFolder(1, 'rows-move-target');
        $this->useNonWritingStorage();

        $folder = Folder::getById($folder->getId(), ['force' => true]);
        $this->changePath($folder, $target->getRealFullPath(), $folder->getKey(), [
            'parentId' => $target->getId(),
            'path' => $target->getRealFullPath() . '/',
        ]);

        $this->assertSame(['/rows-move-target/rows-move/keep'], $this->rowPaths());
    }

    public function testRowIsRemovedWithARealDelete(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-real-delete');
        $this->useNonWritingStorage();

        Folder::getById($folder->getId(), ['force' => true])->delete();

        $this->assertSame([], $this->rowPaths());
    }

    public function testRowFollowsARenameWithWritingStorage(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-writing');
        if (!Configuration::getByName(self::CONFIG_NAME)->isWriteable()) {
            $this->markTestSkipped('The configuration storage of this system does not write.');
        }

        $this->rename($folder, 'rows-writing-renamed');
        $this->rename($folder, 'rows-writing-again');

        $this->assertSame(['/rows-writing-again/keep'], $this->rowPaths());
        $this->resetConfigurationCatalog();
        $this->assertSame(
            '/rows-writing-again/keep',
            Configuration::getByName(self::CONFIG_NAME)->getConfiguration()['workspaces']['object'][0]['cpath']
        );
    }

    public function testRenameKeepsRowsOfFoldersWithWildcardCharactersInTheKey(): void
    {
        $folder = $this->createFolder(1, 'rows_wild');
        $this->createFolder($folder->getId(), 'keep');
        $sibling = $this->createFolder(1, 'rowsXwild');
        $this->createFolder($sibling->getId(), 'keep');
        $this->storeWorkspaces(['/rows_wild/keep', '/rowsXwild/keep']);
        $this->useNonWritingStorage();

        $this->rename($folder, 'rows-wild-renamed');

        $this->assertSame(['/rows-wild-renamed/keep', '/rowsXwild/keep'], $this->sorted($this->rowPaths()));
    }

    /**
     * @dataProvider siblingKeys
     */
    public function testRenameAndDeleteKeepRowsOfASiblingDifferingInCaseOrAccent(string $key, string $siblingKey): void
    {
        // element paths are case and accent sensitive, the paths of the workspace rows are not
        $folder = $this->createFolder(1, $key);
        $this->createFolder($folder->getId(), 'keep');
        $sibling = $this->createFolder(1, $siblingKey);
        $this->createFolder($sibling->getId(), 'keep');
        $this->storeWorkspaces(['/' . $key . self::CHILD, '/' . $siblingKey . self::CHILD]);
        $this->useNonWritingStorage();

        $this->rename($sibling, 'rows-sibling-renamed');
        $this->assertSame(['/' . $key . self::CHILD, '/rows-sibling-renamed/keep'], $this->sorted($this->rowPaths()));

        Folder::getById($sibling->getId(), ['force' => true])->delete();
        $this->assertSame(['/' . $key . self::CHILD], $this->rowPaths());
    }

    public function testRenameAndDeleteKeepRowsOfASiblingWithoutTheTrailingBackslash(): void
    {
        $folder = $this->createFolder(1, 'rows-slash');
        $this->createFolder($folder->getId(), 'keep');
        $backslashed = $this->createFolder(1, 'rows-slash\\');
        $row = '/rows-slash' . self::CHILD;
        $this->storeWorkspaces([$row]);
        $this->useNonWritingStorage();

        $this->rename($backslashed, 'rows-slash-renamed');
        $this->assertSame([$row], $this->rowPaths());

        $this->rename($backslashed, 'rows-slash\\');
        Folder::getById($backslashed->getId(), ['force' => true])->delete();
        $this->assertSame([$row], $this->rowPaths());
    }

    public function testRowsBelowAFolderWithABackslashInItsKeyFollowIt(): void
    {
        $folder = $this->createFolder(1, 'rows-back\\slash');
        $this->createFolder($folder->getId(), 'keep');
        $this->storeWorkspaces(['/rows-back\\slash/keep']);
        $this->useNonWritingStorage();

        $this->rename($folder, 'rows-back\\slash-renamed');
        $this->assertSame(['/rows-back\\slash-renamed/keep'], $this->rowPaths());

        Folder::getById($folder->getId(), ['force' => true])->delete();
        $this->assertSame([], $this->rowPaths());
    }

    public function testPermissionLookupsAlreadyReadSeeADeletedRow(): void
    {
        $folder = $this->createFolder(1, 'rows-cached');
        $keep = $this->createFolder($folder->getId(), 'keep');
        $this->saveConfiguration([[
            'cpath' => '/rows-cached/keep',
            'read' => true, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
        ]]);
        $this->useNonWritingStorage();
        $configuration = Configuration::getByName(self::CONFIG_NAME);
        // readable as the parent of a readable workspace
        $this->assertTrue(WorkspaceHelper::isAllowed($folder, $configuration, 'read'));

        $keep->delete();

        $this->assertFalse(WorkspaceHelper::isAllowed($folder, $configuration, 'read'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function siblingKeys(): array
    {
        return [
            'case' => ['rows-case', 'Rows-Case'],
            'accent' => ['rows-cafe', 'rows-caf' . "\u{e9}"],
        ];
    }

    public function testCleanupNamesThePathsNoElementHas(): void
    {
        $workspaces = ['object' => [['cpath' => '/rows-no-such-folder/keep', 'read' => true]], 'asset' => []];

        $result = WorkspaceHelper::cleanupWorkspaces($workspaces, $unresolved);

        $this->assertSame(['object' => [], 'asset' => []], $result);
        $this->assertSame([['type' => 'object', 'path' => '/rows-no-such-folder/keep']], $unresolved);
    }

    public function testRebuildCommandNamesTheConfiguredPathItCannotResolve(): void
    {
        $folder = $this->createFolderWithWorkspace('rows-rebuilt');
        $this->useNonWritingStorage();
        $this->rename($folder, 'rows-rebuilt-renamed');

        $tester = new CommandTester(new RebuildWorkspacesCommand());
        $tester->execute(['--configs' => self::CONFIG_NAME]);

        $this->assertStringContainsString(
            "No object for workspace path '/rows-rebuilt/keep'",
            $tester->getDisplay()
        );
    }

    private function rename(Folder $folder, string $key): void
    {
        $folder = Folder::getById($folder->getId(), ['force' => true]);
        $this->changePath($folder, $folder->getRealPath(), $key, ['key' => $key]);
    }

    /**
     * The element and its children are changed in the database and the update event is dispatched the way Pimcore
     * does after a path change; a real save would also run the search index subscribers, which CI has no index for.
     *
     * @param array<string, mixed> $columns
     */
    private function changePath(Folder $folder, string $newParentPath, string $newKey, array $columns): void
    {
        $oldPath = $folder->getRealFullPath();
        $newPath = rtrim($newParentPath, '/') . '/' . $newKey;
        $db = Db::get();
        $db->executeStatement(
            'UPDATE objects SET `path` = CONCAT(:new, SUBSTRING(`path`, :offset)) WHERE `path` LIKE :below',
            [
                'new' => $newPath . '/',
                'offset' => mb_strlen($oldPath, 'UTF-8') + 2,
                'below' => DbHelper::escapeLike(str_replace('\\', '\\\\', $oldPath)) . '/%',
            ]
        );
        foreach ($columns as $column => $value) {
            $columns[$db->quoteIdentifier($column)] = $value;
            unset($columns[$column]);
        }
        $db->update('objects', $columns, ['id' => $folder->getId()]);
        RuntimeCache::clear();

        $folder = Folder::getById($folder->getId(), ['force' => true]);
        (new DataChangeListener())->onObjectUpdate(new DataObjectEvent($folder, ['oldPath' => $oldPath]));
    }

    private function createFolderWithWorkspace(string $key, ?Folder $withWorkspace = null): Folder
    {
        $folder = $this->createFolder(1, $key);
        $this->createFolder($folder->getId(), 'keep');

        $workspaces = [[
            'cpath' => $folder->getRealFullPath() . self::CHILD,
            'read' => false, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
        ]];
        if ($withWorkspace !== null) {
            $workspaces[] = [
                'cpath' => $withWorkspace->getRealFullPath(),
                'read' => true, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
            ];
        }
        $this->saveConfiguration($workspaces);

        return $folder;
    }

    /**
     * @param string[] $paths
     */
    private function storeWorkspaces(array $paths): void
    {
        $this->saveConfiguration(array_map(
            static fn (string $path): array => [
                'cpath' => $path,
                'read' => false, 'create' => false, 'update' => false, 'delete' => false, 'publish' => false,
            ],
            $paths
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $workspaces
     */
    private function saveConfiguration(array $workspaces): void
    {
        $configuration = new Configuration('graphql', null, self::CONFIG_NAME, [
            'general' => ['active' => false],
            'workspaces' => ['object' => $workspaces],
        ]);
        $configuration->save();
        $this->resetConfigurationCatalog();
    }

    /**
     * @param string[] $paths
     *
     * @return string[]
     */
    private function sorted(array $paths): array
    {
        sort($paths, SORT_STRING);

        return $paths;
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
