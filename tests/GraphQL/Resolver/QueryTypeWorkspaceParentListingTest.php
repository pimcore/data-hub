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
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\ListingEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\ListingEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\Folder;
use Symfony\Component\EventDispatcher\EventDispatcher;

class QueryTypeWorkspaceParentListingTest extends Unit
{
    private const CONFIG_NAME = 'datahub-object-parentrule-test';

    private const CLASS_NAME = 'DhParentRuleItem';

    private ClassDefinition $class;

    private array $context;

    /** @var DataObject[] */
    private array $roots = [];

    private Folder $shared;

    private Folder $sharedness;

    private DataObject $inShared;

    private DataObject $inSharedness;

    protected function setUp(): void
    {
        Db::get()->executeStatement(
            'CREATE TABLE IF NOT EXISTS `plugin_datahub_workspaces_object` ('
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

        $class = ClassDefinition::getByName(self::CLASS_NAME);
        if (!$class) {
            $class = new ClassDefinition();
            $class->setName(self::CLASS_NAME);
            $class->setLayoutDefinitions(null);
            $class->save();
        }
        $this->class = $class;

        $this->shared = $this->folder('dh-oboundary-shared');
        $this->sharedness = $this->folder('dh-oboundary-sharedness');
        $this->inShared = $this->item('in-shared', $this->shared);
        $this->inSharedness = $this->item('in-sharedness', $this->sharedness);

        $configuration = new Configuration('graphql', '/' . self::CONFIG_NAME, self::CONFIG_NAME, [
            'security' => ['skipPermissionCheck' => false],
        ]);
        $this->context = ['clientname' => $configuration->getName(), 'configuration' => $configuration];
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->context);
    }

    protected function tearDown(): void
    {
        Db::get()->executeStatement(
            'DELETE FROM plugin_datahub_workspaces_object WHERE configuration = ?',
            [self::CONFIG_NAME]
        );
        foreach ($this->roots as $root) {
            DataObject::getById($root->getId(), ['force' => true])?->delete();
        }
    }

    private function folder(string $name): Folder
    {
        DataObject::getByPath('/' . $name)?->delete();
        $folder = new Folder();
        $folder->setKey($name);
        $folder->setParentId(1);
        $folder->save();
        $this->roots[] = $folder;

        return $folder;
    }

    private function item(string $key, DataObject $parent): DataObject
    {
        $className = 'Pimcore\\Model\\DataObject\\' . self::CLASS_NAME;
        $object = new $className();
        $object->setKey($key);
        $object->setParentId($parent->getId());
        $object->setPublished(true);
        $object->save();

        return $object;
    }

    private function workspaceOn(DataObject $object): void
    {
        Db::get()->executeStatement(
            'INSERT INTO plugin_datahub_workspaces_object'
            . ' (cid, cpath, configuration, `create`, `read`, `update`, `delete`) VALUES (?, ?, ?, 0, 1, 0, 0)',
            [$object->getId(), $object->getRealFullPath(), self::CONFIG_NAME]
        );
    }

    /** @return int[] ids matched by the SQL read condition of the listing */
    private function listedIds(): array
    {
        $dispatcher = new EventDispatcher();
        $condition = '';
        $table = '';
        $dispatcher->addListener(
            ListingEvents::PRE_LOAD,
            static function (ListingEvent $event) use (&$condition, &$table): void {
                $condition = $event->getListing()->getCondition();
                $table = $event->getListing()->getDao()->getTableName();
            }
        );
        $resolver = new QueryType($dispatcher, $this->class, null);
        $resolver->setGraphQLService(Pimcore::getContainer()->get(Service::class));
        $resolver->resolveListing([], [], $this->context);

        $this->assertNotSame('', $condition);

        return array_map(
            'intval',
            Db::get()->fetchFirstColumn(
                'SELECT id FROM ' . Db::get()->quoteIdentifier($table) . ' WHERE ' . $condition
            )
        );
    }

    /**
     * Evaluates the listing read condition against the generic objects table (aliased to the
     * listing table name), so that folders, which are not part of the class view, can be checked.
     *
     * @return int[]
     */
    private function listedIdsIncludingFolders(): array
    {
        $dispatcher = new EventDispatcher();
        $condition = '';
        $table = '';
        $dispatcher->addListener(
            ListingEvents::PRE_LOAD,
            static function (ListingEvent $event) use (&$condition, &$table): void {
                $condition = $event->getListing()->getCondition();
                $table = $event->getListing()->getDao()->getTableName();
            }
        );
        $resolver = new QueryType($dispatcher, $this->class, null);
        $resolver->setGraphQLService(Pimcore::getContainer()->get(Service::class));
        $resolver->resolveListing([], [], $this->context);

        $this->assertNotSame('', $condition);

        return array_map(
            'intval',
            Db::get()->fetchFirstColumn(
                'SELECT id FROM `objects` AS ' . Db::get()->quoteIdentifier($table) . ' WHERE ' . $condition
            )
        );
    }

    public function testAncestorFoldersOfWorkspaceChildAreStillListed(): void
    {
        $parent = $this->item('parent-item', $this->shared);
        $child = $this->item('child-item', $parent);
        $this->workspaceOn($child);

        $ids = $this->listedIdsIncludingFolders();

        $this->assertContains($this->shared->getId(), $ids);
        $this->assertNotContains($this->sharedness->getId(), $ids);
        $this->assertContains($child->getId(), $ids);
        $this->assertNotContains($parent->getId(), $ids);
    }

    public function testNonFolderParentOfWorkspaceChildIsNotListed(): void
    {
        $parent = $this->item('parent-item', $this->shared);
        $child = $this->item('child-item', $parent);
        $this->workspaceOn($child);

        $ids = $this->listedIds();

        $this->assertContains($child->getId(), $ids);
        $this->assertNotContains($parent->getId(), $ids);
        $this->assertNotContains($this->inShared->getId(), $ids);
    }
}
