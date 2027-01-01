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

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\EventListener\DataChangeListener;
use Pimcore\Db;
use Pimcore\Event\Model\DataObjectEvent;
use Pimcore\Model\DataObject\Folder;
use Pimcore\Model\Tool\SettingsStore;
use Pimcore\Tests\Support\Test\ModelTestCase;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * The list of configurations follows the stored configurations: one that was deleted or changed meanwhile, by
 * this process or by another one (a messenger worker lives for hours), is neither listed nor written back
 * when an element in its workspace is moved, renamed or deleted.
 *
 * @group model.configuration.list
 */
class ConfigurationListFreshnessTest extends ModelTestCase
{
    private const CONFIG_NAME = 'configuration_list_freshness';

    private const SCOPE = 'pimcore_data_hub';

    public function setUp(): void
    {
        parent::setUp();
        TestHelper::cleanUp();
    }

    public function tearDown(): void
    {
        TestHelper::cleanUp();
        SettingsStore::delete(self::CONFIG_NAME, self::SCOPE);

        parent::tearDown();
    }

    public function testConfigurationCreatedAfterTheFirstListIsListed(): void
    {
        $this->assertArrayNotHasKey(self::CONFIG_NAME, Configuration::getList());

        $this->createFolderWithWorkspace('list-created');

        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());
    }

    public function testConfigurationDeletedInThisProcessIsNotListed(): void
    {
        $this->createFolderWithWorkspace('list-deleted');
        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());

        Configuration::getByName(self::CONFIG_NAME)->delete();

        $list = Configuration::getList();
        $this->assertArrayNotHasKey(self::CONFIG_NAME, $list);
        $this->assertNotContains(null, $list);
    }

    public function testRenamingAnElementAfterDeletingTheConfigurationInThisProcessWorks(): void
    {
        $folder = $this->createFolderWithWorkspace('rename-after-delete');
        $oldPath = $folder->getRealFullPath();
        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());
        Configuration::getByName(self::CONFIG_NAME)->delete();

        $this->rename($folder, $oldPath, 'rename-after-delete-new');

        $this->assertNull(SettingsStore::get(self::CONFIG_NAME, self::SCOPE));
    }

    public function testDeletingAnElementAfterDeletingTheConfigurationInThisProcessWorks(): void
    {
        $folder = $this->createFolderWithWorkspace('delete-after-delete');
        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());
        Configuration::getByName(self::CONFIG_NAME)->delete();

        $folder->delete();

        $this->assertNull(SettingsStore::get(self::CONFIG_NAME, self::SCOPE));
    }

    public function testConfigurationDeletedByAnotherProcessIsNotWrittenBack(): void
    {
        $folder = $this->createFolderWithWorkspace('other-deleted');
        $oldPath = $folder->getRealFullPath();
        // this process has listed (and cached) the configuration, then another one deletes it
        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());
        SettingsStore::delete(self::CONFIG_NAME, self::SCOPE);

        $this->rename($folder, $oldPath, 'other-deleted-new');

        $this->assertNull(SettingsStore::get(self::CONFIG_NAME, self::SCOPE), 'A deleted configuration stays deleted');
        $this->assertArrayNotHasKey(self::CONFIG_NAME, Configuration::getList());
    }

    public function testConfigurationChangedByAnotherProcessIsNotOverwrittenWithAnOutdatedCopy(): void
    {
        $folder = $this->createFolderWithWorkspace('other-changed');
        $oldPath = $folder->getRealFullPath();
        $this->assertArrayHasKey(self::CONFIG_NAME, Configuration::getList());

        $stored = json_decode(SettingsStore::get(self::CONFIG_NAME, self::SCOPE)->getData(), true);
        $stored['general']['description'] = 'changed elsewhere';
        SettingsStore::set(self::CONFIG_NAME, json_encode($stored), SettingsStore::TYPE_STRING, self::SCOPE);

        $this->rename($folder, $oldPath, 'other-changed-new');

        $data = json_decode(SettingsStore::get(self::CONFIG_NAME, self::SCOPE)->getData(), true);
        $this->assertSame('changed elsewhere', $data['general']['description']);
        $this->assertSame('/other-changed-new', $data['workspaces']['object'][0]['cpath']);
    }

    private function rename(Folder $folder, string $oldPath, string $newKey): void
    {
        // the event is dispatched the way Pimcore does after a path change, which keeps the search index
        // subscribers of a real save out of this test
        $db = Db::get();
        $db->update('objects', [$db->quoteIdentifier('key') => $newKey], ['id' => $folder->getId()]);
        $folder = Folder::getById($folder->getId(), ['force' => true]);

        (new DataChangeListener())->onObjectUpdate(new DataObjectEvent($folder, ['oldPath' => $oldPath]));
    }

    private function createFolderWithWorkspace(string $key): Folder
    {
        $folder = Folder::create([
            'parentId' => 1,
            'key' => $key,
            'userOwner' => 1,
            'userModification' => 1,
        ]);

        $configuration = new Configuration('graphql', null, self::CONFIG_NAME, [
            'general' => ['active' => false, 'description' => 'original'],
            'workspaces' => [
                'object' => [
                    [
                        'cpath' => $folder->getRealFullPath(),
                        'read' => true,
                        'create' => false,
                        'update' => false,
                        'delete' => false,
                        'publish' => false,
                    ],
                ],
            ],
        ]);
        // no user is logged in on the command line, so saving the fixture is allowed
        $configuration->save();

        return $folder;
    }
}
