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
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Db;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\DataObject\ClassDefinition\Data\Classificationstore as ClassificationstoreField;
use Pimcore\Model\DataObject\Classificationstore\CollectionConfig;
use Pimcore\Model\DataObject\Classificationstore\CollectionGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\GroupConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\KeyGroupRelation;
use Pimcore\Model\DataObject\Classificationstore\Label;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;
use Pimcore\Model\DataObject\Classificationstore\OptionLabel;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;
use Pimcore\Model\DataObject\Classificationstore\SubGroupConfig;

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

    /**
     * @var array<int, array<int, array{option: string, language: string, label: ?string}>>
     *      option label rows by key id
     */
    private array $preloadedOptionLabels = [];

    /** @var array<int, true> ids of the key pages served whose option labels were not asked for yet */
    private array $pendingOptionLabels = [];

    private const DEFAULT_PAGE_SIZE = 100;

    /** @var array<int, int>|null the published store ids; the endpoint's classes do not change within a request */
    private ?array $storeIds = null;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly StoreLoader $storeLoader,
        private readonly ClassDefinitionReader $classReader,
    ) {
    }

    /**
     * One store by `id` or by `identifier`, exactly one of them; null if there is none or it is outside the
     * endpoint's store set.
     */
    public function getStore(array $args): ?StoreConfig
    {
        $id = $args['id'] ?? null;
        $identifier = $args['identifier'] ?? null;
        if (($id === null) === ($identifier === null)) {
            throw new UserError('Exactly one of the arguments `id` and `identifier` is required.');
        }

        $store = $id !== null
            ? $this->storeLoader->byId((int) $id)
            : $this->storeLoader->byIdentifier((string) $identifier);

        return $store !== null && in_array((int) $store->getId(), $this->storeIds(), true) ? $store : null;
    }

    /**
     * The stores the classificationstore columns of the endpoint's published classes reach, ascending.
     *
     * @return array<int, int>
     */
    private function storeIds(): array
    {
        if ($this->storeIds !== null) {
            return $this->storeIds;
        }

        $ids = [];
        foreach ($this->configuration->getQueryEntities() as $className) {
            $class = null;
            $this->collectStoreIds(
                $this->configuration->getQueryColumnConfig($className)['columns'] ?? [],
                (string) $className,
                $class,
                $ids
            );
        }

        $ids = array_keys($ids);
        sort($ids);

        $this->storeIds = $ids;

        return $ids;
    }

    /**
     * @param array<int, mixed> $columns the columns of a class, or the children of an operator
     * @param array<int, true> $ids
     */
    private function collectStoreIds(array $columns, string $className, ?ClassDefinition &$class, array &$ids): void
    {
        foreach ($columns as $column) {
            $attributes = $column['attributes'] ?? null;
            if (!is_array($attributes)) {
                continue;
            }

            if ($column['isOperator'] ?? false) {
                $children = $attributes['children'] ?? null;
                if (is_array($children)) {
                    $this->collectStoreIds($children, $className, $class, $ids);
                }

                continue;
            }

            if (($attributes['dataType'] ?? null) !== 'classificationstore') {
                continue;
            }

            // a class whose definition cannot be loaded exposes no field to read a store from, so it reaches none
            $class ??= $this->classReader->byName($className);
            $name = (string) ($attributes['attribute'] ?? '');
            $field = $class !== null ? $this->classReader->field($class, $name) : null;
            if ($field instanceof ClassificationstoreField) {
                $ids[$field->getStoreId()] = true;
            }
        }
    }

    public function stores(array $args): array
    {
        $ids = $this->storeIds();

        return $this->page(
            self::STORES,
            [$ids === [] ? '1 = 0' : 't.id IN (' . implode(',', $ids) . ')', []],
            $args,
            LabelEntityType::Store,
            fn (array $ids) => $this->byIds(new StoreConfig\Listing(), $ids),
        );
    }

    public function collections(StoreConfig $store, array $args): array
    {
        return $this->page(
            CollectionConfig\Dao::TABLE_NAME_COLLECTIONS . ' t',
            [self::STORE_ID, [$store->getId()]],
            $args,
            LabelEntityType::Collection,
            fn (array $ids) => $this->byIds(new CollectionConfig\Listing(), $ids)
        );
    }

    public function groups(StoreConfig $store, array $args): array
    {
        return $this->page(
            GroupConfig\Dao::TABLE_NAME_GROUPS . ' t',
            [self::STORE_ID, [$store->getId()]],
            $args,
            LabelEntityType::Group,
            fn (array $ids) => $this->byIds(new GroupConfig\Listing(), $ids)
        );
    }

    public function subGroups(StoreConfig $store, array $args): array
    {
        return $this->page(
            SubGroupConfig\Dao::TABLE_NAME_SUBGROUPS . ' t',
            [self::STORE_ID, [$store->getId()]],
            $args,
            LabelEntityType::SubGroup,
            fn (array $ids) => $this->byIds(new SubGroupConfig\Listing(), $ids)
        );
    }

    /**
     * Every key of the store, enabled or not: the core listing returns only one of the two states.
     */
    public function keys(StoreConfig $store, array $args): array
    {
        return $this->page(
            KeyConfig\Dao::TABLE_NAME_KEYS . ' t',
            [self::STORE_ID, [$store->getId()]],
            $args,
            LabelEntityType::Key,
            fn (array $ids) => $this->keysByIds($ids)
        );
    }

    public function collectionGroups(CollectionConfig $collection, array $args): array
    {
        return $this->page(
            GroupConfig\Dao::TABLE_NAME_GROUPS . ' t INNER JOIN '
                . CollectionGroupRelation\Dao::TABLE_NAME_RELATIONS . ' r ON r.groupId = t.id',
            ['r.colId = ?', [$collection->getId()]],
            $args,
            LabelEntityType::Group,
            fn (array $ids) => $this->byIds(new GroupConfig\Listing(), $ids),
            'r.sorter, t.id',
        );
    }

    public function groupKeys(GroupConfig $group, array $args): array
    {
        return $this->page(
            KeyConfig\Dao::TABLE_NAME_KEYS . ' t INNER JOIN '
                . KeyGroupRelation\Dao::TABLE_NAME_RELATIONS . ' r ON r.keyId = t.id',
            ['r.groupId = ?', [$group->getId()]],
            $args,
            LabelEntityType::Key,
            fn (array $ids) => $this->keysByIds($ids),
            'r.sorter, t.id',
            ['subGroup' => 'r.subGroup'],
        );
    }

    /**
     * One entry per stored label row, by ascending language; description is null where the row has none.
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

        ksort($stored);
        $labels = [];
        foreach ($stored as $language => $label) {
            $labels[] = [
                'language' => (string) $language,
                'title' => $label->getTitle(),
                'description' => $label->getDescription(),
            ];
        }

        return $labels;
    }

    /**
     * One entry per stored option label row of the key, as stored, ascending by option then language.
     *
     * @return array<int, array{option: string, language: string, label: ?string}>
     */
    public function optionLabels(?int $keyId): array
    {
        if ($keyId === null) {
            return [];
        }

        if (!isset($this->preloadedOptionLabels[$keyId])) {
            $ids = array_keys($this->pendingOptionLabels);
            $ids[] = $keyId;
            $this->pendingOptionLabels = [];
            $byKey = $this->loadOptionLabels($ids);
            foreach ($ids as $id) {
                $this->preloadedOptionLabels[$id] = $byKey[$id] ?? [];
            }
        }

        return $this->preloadedOptionLabels[$keyId];
    }

    /**
     * One listing for a whole page of keys.
     *
     * @param array<int, int> $ids
     *
     * @return array<int, array<int, array{option: string, language: string, label: ?string}>> by key id
     */
    private function loadOptionLabels(array $ids): array
    {
        $ids = array_map('intval', $ids);
        if ($ids === []) {
            return [];
        }

        $list = new OptionLabel\Listing();
        $list->setCondition('`keyId` IN (' . implode(',', $ids) . ')');
        $byKey = [];
        foreach ($list->load() as $row) {
            $byKey[$row->getKeyId()][] = [
                'option' => $row->getOptionValue(),
                'language' => $row->getLanguage(),
                'label' => $row->getLabel(),
            ];
        }
        // the columns are utf8mb4_bin, so a byte comparison is the order the table itself keeps;
        // strcmp, because <=> would compare numeric strings such as '10' and '2' as numbers
        foreach ($byKey as &$rows) {
            usort(
                $rows,
                static fn (array $a, array $b) => strcmp($a['option'], $b['option'])
                    ?: strcmp($a['language'], $b['language'])
            );
        }
        unset($rows);

        return $byKey;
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
     * @return array<int, array{key: string, value: mixed}>
     */
    public function customMetadata(CollectionConfig|GroupConfig|SubGroupConfig|KeyConfig $entity): array
    {
        $pairs = [];
        foreach ($entity->getCustomMetadata() ?? [] as $key => $value) {
            $pairs[] = ['key' => (string) $key, 'value' => $value];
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
     * @param array{0: string, 1: array<int, mixed>} $filter the WHERE condition and its parameters
     * @param callable(array<int, int>): array<int, object> $load
     * @param array<string, string> $edgeColumns edge field => selected column of the relation
     */
    private function page(
        string $from,
        array $filter,
        array $args,
        LabelEntityType $type,
        callable $load,
        string $order = 't.id',
        array $edgeColumns = [],
    ): array {
        [$where, $params] = $filter;
        $limit = $this->limit($args);
        $db = Db::get();
        $total = (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $from . ' WHERE ' . $where, $params);

        $offset = isset($args['after']) ? max(0, (int) $args['after']) : 0;
        $select = 't.id AS id';
        foreach ($edgeColumns as $field => $column) {
            $select .= ', ' . $column . ' AS ' . $field;
        }
        $rows = $db->fetchAllAssociative(
            'SELECT ' . $select . ' FROM ' . $from . ' WHERE ' . $where . ' ORDER BY ' . $order
                . ' LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        $ids = array_column($rows, 'id');

        // one listing query for the whole page, instead of one model query per edge
        $nodes = $ids === [] ? [] : $load(array_map('intval', $ids));
        $edges = [];
        foreach ($rows as $row) {
            $node = $nodes[(int) $row['id']] ?? null;
            if ($node !== null) {
                $edges[] = [
                    'cursor' => $type->value . '-' . $row['id'],
                    'node' => $node,
                ] + array_diff_key($row, ['id' => true]);
            }
        }

        // remember the page; the labels are only fetched if a node of it asks for them
        if ($type === LabelEntityType::Key) {
            // a page's nodes resolve right after it is served, so only the latest key page can still ask
            $this->pendingOptionLabels = [];
        }
        foreach ($ids as $id) {
            $this->pending[$type->value][(int) $id] = true;
            if ($type === LabelEntityType::Key && !isset($this->preloadedOptionLabels[(int) $id])) {
                $this->pendingOptionLabels[(int) $id] = true;
            }
        }

        return ['edges' => $edges, 'totalCount' => $total];
    }

    /**
     * Without `first` a page holds at most the default size; a larger `first` is honoured in full.
     */
    private function limit(array $args): int
    {
        if (!isset($args['first'])) {
            return self::DEFAULT_PAGE_SIZE;
        }
        if ((int) $args['first'] < 1) {
            throw new UserError('The argument `first` must be 1 or greater.');
        }

        return (int) $args['first'];
    }
}
