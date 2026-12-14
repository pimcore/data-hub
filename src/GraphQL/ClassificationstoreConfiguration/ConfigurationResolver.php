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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration;

use GraphQL\Error\UserError;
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

    private const BY_ID = 't.id';

    private const BY_SORTER = 'COALESCE(r.sorter, 0), t.id';

    private const DEFAULT_PAGE_SIZE = 100;

    /** @var array<string, array<string, Label>> labels of the page just served, by `<type>-<id>` */
    private array $preloaded = [];

    /** @var array<string, array<int, true>> ids of the pages served whose labels were not asked for yet, by type */
    private array $pending = [];

    public function __construct(private readonly StoreLoader $storeLoader)
    {
    }

    public function getStore(int $id): ?StoreConfig
    {
        return $this->storeLoader->load($id);
    }

    public function stores(array $args): array
    {
        return $this->page(
            self::STORES,
            '1 = 1',
            [],
            $args,
            LabelEntityType::Store,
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
            self::BY_SORTER,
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
            self::BY_SORTER,
            $group->getStoreId(),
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
     * @param array<int, int> $ids
     *
     * @return array<int, object> by id
     */
    private function byIds(object $listing, array $ids): array
    {
        $listing->setCondition('`id` IN (' . implode(',', array_map('intval', $ids)) . ')');
        $nodes = [];
        foreach ($listing->load() as $node) {
            $nodes[(int) $node->getId()] = $node;
        }

        return $nodes;
    }

    /**
     * The core key listing returns only enabled or only disabled keys, so both are read.
     *
     * @param array<int, int> $ids
     *
     * @return array<int, KeyConfig> by id
     */
    private function keysByIds(array $ids): array
    {
        $enabled = new KeyConfig\Listing();
        $disabled = new KeyConfig\Listing();
        $disabled->setIncludeDisabled(true);

        return $this->byIds($enabled, $ids) + $this->byIds($disabled, $ids);
    }

    /**
     * One query for the sub groups of a page, keyed on (storeId, identifier).
     *
     * @param array<int, ?string> $identifiers
     *
     * @return array<string, SubGroupConfig> by identifier
     */
    private function subGroupsByIdentifier(int $storeId, array $identifiers): array
    {
        $identifiers = array_values(array_unique(array_filter($identifiers, 'is_string')));
        if ($identifiers === []) {
            return [];
        }

        $list = new SubGroupConfig\Listing();
        $list->setCondition(
            '`storeId` = ? AND `identifier` IN (' . implode(',', array_fill(0, count($identifiers), '?')) . ')',
            [$storeId, ...$identifiers]
        );
        $byIdentifier = [];
        foreach ($list->load() as $subGroup) {
            $byIdentifier[(string) $subGroup->getIdentifier()] = $subGroup;
        }

        return $byIdentifier;
    }

    /**
     * The listing a page of $type is read from: the core listing of that entity, with the keys
     * read in both states.
     *
     * @param array<int, int> $ids
     *
     * @return array<int, object> by id
     */
    private function nodesByIds(LabelEntityType $type, array $ids): array
    {
        return match ($type) {
            LabelEntityType::Store => $this->byIds(new StoreConfig\Listing(), $ids),
            LabelEntityType::Collection => $this->byIds(new CollectionConfig\Listing(), $ids),
            LabelEntityType::Group => $this->byIds(new GroupConfig\Listing(), $ids),
            LabelEntityType::SubGroup => $this->byIds(new SubGroupConfig\Listing(), $ids),
            LabelEntityType::Key => $this->keysByIds($ids),
        };
    }

    /**
     * @param array<int, mixed> $params
     * @param ?int $subGroupStoreId set for a list of keys of one group: each edge then carries
     *                              the sub group of its relation row
     */
    private function page(
        string $from,
        string $where,
        array $params,
        array $args,
        LabelEntityType $type,
        string $order = self::BY_ID,
        ?int $subGroupStoreId = null,
    ): array {
        $db = Db::get();
        $total = (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $from . ' WHERE ' . $where, $params);

        if (isset($args['first']) && (int) $args['first'] < 1) {
            throw new UserError('The argument `first` must be a positive integer.');
        }
        $limit = isset($args['first']) ? (int) $args['first'] : self::DEFAULT_PAGE_SIZE;
        $offset = isset($args['after']) ? max(0, (int) $args['after']) : 0;
        $rows = $db->fetchAllAssociative(
            'SELECT t.id' . ($subGroupStoreId === null ? '' : ', r.subGroup AS subGroup') . ' FROM ' . $from
                . ' WHERE ' . $where . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        $ids = array_column($rows, 'id');
        $subGroups = $subGroupStoreId === null
            ? []
            : $this->subGroupsByIdentifier($subGroupStoreId, array_column($rows, 'subGroup'));

        // one listing query for the whole page, instead of one model query per edge
        $nodes = $ids === [] ? [] : $this->nodesByIds($type, array_map('intval', $ids));
        $edges = [];
        foreach ($rows as $row) {
            $node = $nodes[(int) $row['id']] ?? null;
            if ($node !== null) {
                $edge = ['cursor' => $type->value . '-' . $row['id'], 'node' => $node];
                if ($subGroupStoreId !== null) {
                    $edge['subGroup'] = $subGroups[$row['subGroup']] ?? null;
                }
                $edges[] = $edge;
            }
        }

        // remember the page; the labels are only fetched if a node of it asks for them
        foreach ($ids as $id) {
            $this->pending[$type->value][(int) $id] = true;
        }

        return ['edges' => $edges, 'totalCount' => $total];
    }
}
