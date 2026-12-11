<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration;

use Pimcore\Db;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\CollectionGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;
use Pimcore\Tool;

/**
 * Reads the Classification Store configuration for the configuration query. Nothing here looks at a
 * data object, an active group or an enabled flag: it lists what is stored.
 *
 * @internal
 */
final class ConfigurationResolver
{
    private const STORES = StoreConfig\Dao::TABLE_NAME_STORES . ' t';

    private const STORE_ID = 't.storeId = ?';

    /** @var array<string, array<string, Label>> labels of the page just served, by `<type>-<id>` */
    private array $preloaded = [];

    /** @var array<string, array<int, true>> ids of the pages served whose labels were not asked for yet, by type */
    private array $pending = [];

    public function getStore(int $id): ?StoreConfig
    {
        return StoreConfig::getById($id);
    }

    public function stores(array $args): array
    {
        return $this->page(
            self::STORES,
            '1 = 1',
            [],
            $args,
            LabelEntityType::Store,
            static fn (int $id) => StoreConfig::getById($id),
        );
    }

    public function collections(StoreConfig $store, array $args): array
    {
        return $this->page(
            CollectionConfig\Dao::TABLE_NAME_COLLECTIONS . ' t',
            self::STORE_ID,
            [$store->getId()],
            $args,
            LabelEntityType::Collection,
            static fn (int $id) => CollectionConfig::getById($id)
        );
    }

    public function groups(StoreConfig $store, array $args): array
    {
        return $this->page(
            GroupConfig\Dao::TABLE_NAME_GROUPS . ' t',
            self::STORE_ID,
            [$store->getId()],
            $args,
            LabelEntityType::Group,
            static fn (int $id) => GroupConfig::getById($id)
        );
    }

    public function subGroups(StoreConfig $store, array $args): array
    {
        return $this->page(
            SubGroupConfig\Dao::TABLE_NAME_SUBGROUPS . ' t',
            self::STORE_ID,
            [$store->getId()],
            $args,
            LabelEntityType::SubGroup,
            static fn (int $id) => SubGroupConfig::getById($id)
        );
    }

    /**
     * Every key of the store, enabled or not: the core listing returns only one of the two states.
     */
    public function keys(StoreConfig $store, array $args): array
    {
        return $this->page(
            KeyConfig\Dao::TABLE_NAME_KEYS . ' t',
            self::STORE_ID,
            [$store->getId()],
            $args,
            LabelEntityType::Key,
            static fn (int $id) => KeyConfig::getById($id)
        );
    }

    public function collectionGroups(CollectionConfig $collection, array $args): array
    {
        return $this->page(
            GroupConfig\Dao::TABLE_NAME_GROUPS . ' t INNER JOIN '
                . CollectionGroupRelation\Dao::TABLE_NAME_RELATIONS . ' r ON r.groupId = t.id',
            'r.colId = ?',
            [$collection->getId()],
            $args,
            LabelEntityType::Group,
            static fn (int $id) => GroupConfig::getById($id)
        );
    }

    public function groupKeys(GroupConfig $group, array $args): array
    {
        return $this->page(
            KeyConfig\Dao::TABLE_NAME_KEYS . ' t INNER JOIN '
                . KeyGroupRelation\Dao::TABLE_NAME_RELATIONS . ' r ON r.keyId = t.id',
            'r.groupId = ?',
            [$group->getId()],
            $args,
            LabelEntityType::Key,
            static fn (int $id) => KeyConfig::getById($id)
        );
    }

    /**
     * One entry per configured language; title and description are null where no row is stored.
     *
     * @return array<int, array{language: string, title: ?string, description: ?string}>
     */
    public function labels(LabelEntityType $type, ?int $entityId): array
    {
        $stored = [];
        if ($entityId !== null) {
            $key = $type->value . '-' . $entityId;
            if (isset($this->preloaded[$key])) {
                $stored = $this->preloaded[$key];
                unset($this->preloaded[$key]);
            } else {
                $ids = array_keys($this->pending[$type->value] ?? []);
                $ids[] = $entityId;
                unset($this->pending[$type->value]);
                $byEntity = $this->loadLabels($type, $ids);
                foreach ($ids as $id) {
                    $this->preloaded[$type->value . '-' . $id] = $byEntity[$id] ?? [];
                }
                $stored = $this->preloaded[$key];
                unset($this->preloaded[$key]);
            }
        }

        $labels = [];
        foreach (Tool::getValidLanguages() as $language) {
            $labels[] = [
                'language' => $language,
                'title' => isset($stored[$language]) ? $stored[$language]->getTitle() : null,
                'description' => isset($stored[$language]) ? $stored[$language]->getDescription() : null,
            ];
        }

        return $labels;
    }

    /**
     * One listing for a whole page of entities.
     *
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, Label>> by entity id, then language
     */
    private function loadLabels(LabelEntityType $type, array $ids): array
    {
        $ids = array_map('intval', $ids);
        if ($ids === []) {
            return [];
        }

        $list = new Label\Listing();
        $list->setCondition('`entityType` = ? AND `entityId` IN (' . implode(',', $ids) . ')', [$type->value]);
        $byEntity = [];
        foreach ($list->load() as $label) {
            $byEntity[(int) $label->getEntityId()][$label->getLanguage()] = $label;
        }

        return $byEntity;
    }

    /**
     * @return array<int, array{key: string, value: ?string}>
     */
    public function customMetadata(CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity): array
    {
        $pairs = [];
        foreach ($entity->getCustomMetadata() ?? [] as $key => $value) {
            $pairs[] = [
                'key' => (string) $key,
                'value' => is_string($value) || $value === null ? $value : json_encode($value),
            ];
        }

        return $pairs;
    }

    /**
     * @param array<int, mixed> $params
     * @param callable(int): ?object $load
     */
    private function page(
        string $from,
        string $where,
        array $params,
        array $args,
        LabelEntityType $type,
        callable $load,
    ): array
    {
        $db = Db::get();
        $total = (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $from . ' WHERE ' . $where, $params);

        $limit = isset($args['first']) ? max(0, (int) $args['first']) : PHP_INT_MAX;
        $offset = isset($args['after']) ? max(0, (int) $args['after']) : 0;
        $ids = $db->fetchFirstColumn(
            'SELECT t.id FROM ' . $from . ' WHERE ' . $where . ' ORDER BY t.id LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );

        $edges = [];
        foreach ($ids as $id) {
            $node = $load((int) $id);
            if ($node !== null) {
                $edges[] = ['cursor' => $type->value . '-' . $id, 'node' => $node];
            }
        }

        // remember the page; the labels are only fetched if a node of it asks for them
        foreach ($ids as $id) {
            $this->pending[$type->value][(int) $id] = true;
        }

        return ['edges' => $edges, 'totalCount' => $total];
    }
}
