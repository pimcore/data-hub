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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\ClassificationstoreConfiguration;

use Codeception\Test\Unit;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\ConfigurationQueryBuilder;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\ConfigurationResolver;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\StoreLoader;
use Pimcore\Bundle\DataHubBundle\GraphQL\Query\QueryType;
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
 * The configuration query: the shape it publishes per flag pair, and what it returns for a store
 * that has a group active on no object, a key in no group and a disabled key.
 */
class ConfigurationQueryBuilderTest extends Unit
{
    private const GROUP = 'ClassificationstoreConfigGroup';

    private const KEY = 'ClassificationstoreConfigKey';

    private const STORE = 'ClassificationstoreConfigStore';

    private const IDENTIFIER = 'identifier';

    private const CUSTOM_METADATA = 'customMetadata';

    private const FIRST = 'first';

    private const SORTER_KEYS = 'cs-sorter-';

    private const BY_ID_DESCRIPTION = 'In ascending order of id.';

    private const QUERY_BY_ID = '{ getClassificationstoreConfiguration(id: ';

    private const CONFIGURATION = 'classificationstore_configuration';

    private const METADATA_FLAG = 'classificationstore_custom_metadata';

    /**
     * @var object[]
     */
    private array $created = [];

    protected function _after(): void
    {
        foreach (array_reverse($this->created) as $entity) {
            $entity->delete();
        }
        $this->created = [];
    }

    public function testBothRootFieldsAreOfferedWithTheirPagedConnections(): void
    {
        $schema = $this->schema(true);
        $query = $schema->getQueryType();

        $this->assertTrue($query->hasField('getClassificationstoreConfiguration'));
        $this->assertTrue($query->hasField('getClassificationstoreConfigurationListing'));

        $this->assertSame(
            ['id'],
            array_map(static fn ($arg) => $arg->name, $query->getField('getClassificationstoreConfiguration')->args)
        );

        $listing = $query->getField('getClassificationstoreConfigurationListing');
        $this->assertSame(['first', 'after'], array_map(static fn ($arg) => $arg->name, $listing->args));

        $connections = [
            [self::STORE, 'collections', 'Collection'],
            [self::STORE, 'groups', 'Group'],
            [self::STORE, 'subGroups', 'SubGroup'],
            [self::STORE, 'keys', 'Key'],
            ['ClassificationstoreConfigCollection', 'groups', 'Group'],
            [self::GROUP, 'keys', 'Key'],
        ];
        foreach ($connections as [$owner, $field, $node]) {
            $definition = $this->type($schema, $owner)->getField($field);
            $this->assertSame(['first', 'after'], array_map(static fn ($arg) => $arg->name, $definition->args), $field);
            $this->assertSame(['edges', 'totalCount'], $definition->getType()->getFieldNames(), $field);
            $edge = $definition->getType()->getField('edges')->getType()->getWrappedType();
            $expected = $owner === self::GROUP ? ['cursor', 'node', 'subGroup'] : ['cursor', 'node'];
            $this->assertSame($expected, $edge->getFieldNames(), $field);
            $this->assertSame('ClassificationstoreConfig' . $node, $edge->getField('node')->getType()->name, $field);
        }
        $this->assertSame(['edges', 'totalCount'], $listing->getType()->getFieldNames());
    }

    public function testCustomMetadataAndIdentifierAreOnlyOnTheEntitiesThatCarryThem(): void
    {
        $schema = $this->schema(true);

        $this->assertFalse($this->type($schema, self::STORE)->hasField(self::CUSTOM_METADATA));
        foreach (['Collection', 'Group', 'SubGroup', 'Key'] as $name) {
            $type = $this->type($schema, 'ClassificationstoreConfig' . $name);
            $this->assertTrue($type->hasField(self::CUSTOM_METADATA), $name);
        }
        $withIdentifier = [
            self::STORE,
            self::GROUP,
            self::KEY,
            'ClassificationstoreConfigCollection',
            'ClassificationstoreConfigSubGroup',
        ];
        foreach ($withIdentifier as $name) {
            $this->assertSame('String', $this->type($schema, $name)->getField(self::IDENTIFIER)->getType()->name);
        }
    }

    public function testAKeyPublishesItsLocalizedFlagAndNoTitle(): void
    {
        $key = $this->type($this->schema(true), self::KEY);

        $this->assertSame('Boolean', $key->getField('localized')->getType()->name);
        $this->assertFalse($key->hasField('title'));
    }

    public function testTwoEndpointsInOneProcessGetTheirOwnFieldSets(): void
    {
        $withMetadata = $this->schema(true);
        $without = $this->schema(false);

        $this->assertTrue($this->type($withMetadata, self::KEY)->hasField(self::CUSTOM_METADATA));
        $this->assertFalse($this->type($without, self::KEY)->hasField(self::CUSTOM_METADATA));
        $this->assertTrue($this->type($without, self::KEY)->hasField('labels'));
        $this->assertTrue($this->type($withMetadata, self::KEY)->hasField(self::CUSTOM_METADATA));
    }

    /**
     * @dataProvider flagProvider
     */
    public function testTheQueryTypeOffersTheFieldsOnlyWhenTheConfigurationFlagIsOn(
        array $entities,
        bool $expected
    ): void {
        $queryType = (new \ReflectionClass(QueryType::class))->newInstanceWithoutConstructor();
        $config = ['name' => 'Query', 'fields' => []];
        $queryType->buildClassificationstoreConfigurationQueries(
            $config,
            ['configuration' => $this->configuration($entities)],
        );

        $fields = $config['fields'] ?: ['noop' => \GraphQL\Type\Definition\Type::string()];
        $query = new ObjectType(['name' => 'Query', 'fields' => $fields]);
        $schema = new Schema(['query' => $query]);
        $result = GraphQL::executeQuery(
            $schema,
            '{ __type(name: "Query") { fields(includeDeprecated: true) { name } } }'
        )->toArray();
        $names = array_column($result['data']['__type']['fields'], 'name');

        $this->assertSame($expected, in_array('getClassificationstoreConfiguration', $names, true));
        $this->assertSame($expected, in_array('getClassificationstoreConfigurationListing', $names, true));
    }

    public function flagProvider(): array
    {
        return [
            'never set' => [[], false],
            'both off' => [[self::CONFIGURATION => ['read' => false], self::METADATA_FLAG => ['read' => false]], false],
            'metadata alone publishes nothing' => [[self::METADATA_FLAG => ['read' => true]], false],
            'configuration on' => [[self::CONFIGURATION => ['read' => true]], true],
        ];
    }

    public function testTheSurfaceListsWhatNoObjectUses(): void
    {
        $languages = Tool::getValidLanguages();
        $store = $this->fixtureStore();
        $collection = $this->save(new CollectionConfig(), $store, 'cs-collection');
        $active = $this->save(
            new GroupConfig(),
            $store,
            'cs-group-with-identifier',
            'datahub_cfg_group',
            ['gk' => 'group-pair'],
        );
        $unused = $this->nullIdentifierGroup($store);
        $enabled = $this->key($store, 'cs-key-enabled', 'input', true, 'datahub_cfg_key');
        $disabled = $this->key($store, 'cs-key-disabled', 'structuredTable', false, null, ['kk' => 'key-pair']);
        $loose = $this->key($store, 'cs-key-password', 'password', true, null, null, true);
        $this->relate($active, $enabled);
        $this->relate($active, $disabled);

        $label = new Label();
        $label->setEntityType(LabelEntityType::Group);
        $label->setEntityId($active->getId());
        $label->setLanguage($languages[0]);
        $label->setTitle('Stored title');
        $label->save();
        $this->created[] = $label;

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') {
                 groups { totalCount edges { node { id identifier customMetadata { key value }
                     labels { language title description }
                     keys { totalCount edges { node { name type enabled identifier } } } } } }
                 keys { totalCount edges { node { name type enabled identifier customMetadata { key value } } } }
                 collections { totalCount } } }'
        )['getClassificationstoreConfiguration'];

        $groups = array_column(array_column($data['groups']['edges'], 'node'), null, 'id');
        $this->assertSame(2, $data['groups']['totalCount']);
        $this->assertNull($groups[$unused->getId()][self::IDENTIFIER]);
        $this->assertSame('datahub_cfg_group', $groups[$active->getId()][self::IDENTIFIER]);
        $this->assertSame([['key' => 'gk', 'value' => 'group-pair']], $groups[$active->getId()][self::CUSTOM_METADATA]);

        $labels = $groups[$active->getId()]['labels'];
        $this->assertSame($languages, array_column($labels, 'language'));
        $this->assertSame('Stored title', $labels[0]['title']);
        foreach (array_slice($labels, 1) as $row) {
            $this->assertNull($row['title']);
            $this->assertNull($row['description']);
        }

        $this->assertSame(3, $data['keys']['totalCount']);
        $keys = array_column(array_column($data['keys']['edges'], 'node'), null, 'name');
        $this->assertTrue($keys['cs-key-enabled']['enabled']);
        $this->assertFalse($keys['cs-key-disabled']['enabled']);
        $this->assertSame('structuredTable', $keys['cs-key-disabled']['type']);
        $this->assertSame('password', $keys['cs-key-password']['type']);
        $this->assertNull($keys['cs-key-password'][self::IDENTIFIER]);
        $this->assertSame([['key' => 'kk', 'value' => 'key-pair']], $keys['cs-key-disabled'][self::CUSTOM_METADATA]);
        $this->assertSame(2, $groups[$active->getId()]['keys']['totalCount']);
        $this->assertSame(1, $data['collections']['totalCount']);
        $this->assertNotNull($loose->getId());
        $this->assertNotNull($collection->getId());
    }

    public function testSubGroupsCollectionGroupsAndAnAbsentTitleResolve(): void
    {
        $languages = Tool::getValidLanguages();
        $store = $this->fixtureStore();
        $group = $this->save(new GroupConfig(), $store, 'cs-group-in-collection');
        $collection = $this->save(new CollectionConfig(), $store, 'cs-collection-with-group');
        $relation = new CollectionGroupRelation();
        $relation->setColId($collection->getId());
        $relation->setGroupId($group->getId());
        $relation->save();

        $subGroup = new SubGroupConfig();
        $subGroup->setStoreId($store->getId());
        $subGroup->setName('cs-subgroup');
        $subGroup->save();
        array_unshift($this->created, $subGroup);

        // a description without a title: the title must stay null, not fall back to the name
        $label = new Label();
        $label->setEntityType(LabelEntityType::Group);
        $label->setEntityId($group->getId());
        $label->setLanguage($languages[0]);
        $label->setDescription('Only a description');
        $label->save();
        $this->created[] = $label;

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') {
                 subGroups { totalCount edges { cursor node { name labels { language } } } }
                 collections { edges { node { groups { totalCount edges {
                     node { name labels { language title description } } } } } } } } }'
        )['getClassificationstoreConfiguration'];

        $this->assertSame(1, $data['subGroups']['totalCount']);
        $this->assertSame('cs-subgroup', $data['subGroups']['edges'][0]['node']['name']);
        $this->assertSame('subgroup-' . $subGroup->getId(), $data['subGroups']['edges'][0]['cursor']);

        $groups = $data['collections']['edges'][0]['node']['groups'];
        $this->assertSame(1, $groups['totalCount']);
        $this->assertSame('cs-group-in-collection', $groups['edges'][0]['node']['name']);
        $labels = $groups['edges'][0]['node']['labels'];
        $this->assertNull($labels[0]['title']);
        $this->assertSame('Only a description', $labels[0]['description']);
    }

    public function testAMissingStoreIdIsNull(): void
    {
        $data = $this->execute(self::QUERY_BY_ID . '2147483646) { name } }');
        $this->assertNull($data['getClassificationstoreConfiguration']);
    }

    public function testFirstAndAfterReachTheRestWhileTotalCountCountsAll(): void
    {
        $store = $this->fixtureStore();
        foreach (['a', 'b', 'c'] as $name) {
            $this->key($store, 'cs-page-' . $name, 'input', true);
        }

        $page = static fn (int $after) => self::QUERY_BY_ID . $store->getId()
            . ') { keys(first: 2, after: ' . $after . ') { totalCount edges { cursor node { name } } } } }';

        $first = $this->execute($page(0))['getClassificationstoreConfiguration']['keys'];
        $second = $this->execute($page(2))['getClassificationstoreConfiguration']['keys'];

        $this->assertSame(3, $first['totalCount']);
        $this->assertSame(3, $second['totalCount']);
        $this->assertSame(['cs-page-a', 'cs-page-b'], array_column(array_column($first['edges'], 'node'), 'name'));
        $this->assertSame(['cs-page-c'], array_column(array_column($second['edges'], 'node'), 'name'));
    }

    public function testWithoutFirstAPageHoldsOneHundredEdgesAndFirstAboveThatIsHonoured(): void
    {
        $store = $this->fixtureStore();
        for ($i = 0; $i < 103; $i++) {
            $this->key($store, 'cs-bulk-' . $i, 'input', true);
        }

        $query = static fn (string $args) => self::QUERY_BY_ID . $store->getId()
            . ') { keys' . $args . ' { totalCount edges { cursor } } } }';
        $default = $this->execute($query(''))['getClassificationstoreConfiguration']['keys'];
        $above = $this->execute($query('(first: 150)'))['getClassificationstoreConfiguration']['keys'];

        $this->assertCount(100, $default['edges']);
        $this->assertSame(103, $default['totalCount']);
        $this->assertCount(103, $above['edges']);
        $this->assertSame(103, $above['totalCount']);
    }

    /**
     * @dataProvider pagedFieldProvider
     */
    public function testANonPositiveFirstIsAnErrorNamingTheArgument(string $selection): void
    {
        $store = $this->fixtureStore();
        $collection = $this->save(new CollectionConfig(), $store, 'cs-first-collection');
        $group = $this->save(new GroupConfig(), $store, 'cs-first-group');
        $this->key($store, 'cs-first-key', 'input', true);
        $this->relate($group, $this->key($store, 'cs-first-related', 'input', true));
        $this->relateCollection($collection, $group);

        foreach ([0, -5] as $first) {
            $query = $selection === 'listing'
                ? '{ getClassificationstoreConfigurationListing(first: ' . $first
                    . ') { totalCount edges { cursor } } }'
                : self::QUERY_BY_ID . $store->getId() . ') { '
                    . str_replace('FIRST', (string) $first, $selection) . ' } }';
            $result = GraphQL::executeQuery($this->schema(true), $query)->toArray();

            $this->assertArrayHasKey('errors', $result, $selection);
            $this->assertStringContainsString(self::FIRST, $result['errors'][0]['message'], $selection);
            $this->assertStringNotContainsString('"edges":[]', json_encode($result['data'] ?? []), $selection);
        }
    }

    public function pagedFieldProvider(): array
    {
        $tail = '{ totalCount edges { cursor } }';

        return [
            'root listing' => ['listing'],
            'store collections' => ['collections(first: FIRST) ' . $tail],
            'store groups' => ['groups(first: FIRST) ' . $tail],
            'store subGroups' => ['subGroups(first: FIRST) ' . $tail],
            'store keys' => ['keys(first: FIRST) ' . $tail],
            'collection groups' => ['collections { edges { node { groups(first: FIRST) ' . $tail . ' } } }'],
            'group keys' => ['groups { edges { node { keys(first: FIRST) ' . $tail . ' } } }'],
        ];
    }

    public function testTheOtherConnectionsComeBackInAscendingIdOrder(): void
    {
        $store = $this->fixtureStore();
        foreach (['z', 'a', 'm'] as $name) {
            $this->key($store, self::SORTER_KEYS . $name, 'input', true);
            $this->save(new GroupConfig(), $store, self::SORTER_KEYS . 'group-' . $name);
            $this->save(new CollectionConfig(), $store, self::SORTER_KEYS . 'collection-' . $name);
            $this->subGroup($store, self::SORTER_KEYS . 'sub-' . $name);
        }

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') {
            collections { edges { node { id } } } groups { edges { node { id } } }
            subGroups { edges { node { id } } } keys { edges { node { id } } } } }'
        )['getClassificationstoreConfiguration'];

        foreach (['collections', 'groups', 'subGroups', 'keys'] as $field) {
            $ids = array_column(array_column($data[$field]['edges'], 'node'), 'id');
            $sorted = $ids;
            sort($sorted);
            $this->assertCount(3, $ids, $field);
            $this->assertSame($sorted, $ids, $field);
        }

        $schema = $this->schema(true);
        foreach (['collections', 'groups', 'subGroups', 'keys'] as $field) {
            $this->assertSame(
                self::BY_ID_DESCRIPTION,
                $this->type($schema, self::STORE)->getField($field)->description,
                $field
            );
        }
        $this->assertSame(
            self::BY_ID_DESCRIPTION,
            $schema->getQueryType()->getField('getClassificationstoreConfigurationListing')->description
        );
    }

    public function testGroupKeysAndCollectionGroupsFollowTheSorterOfTheAssignment(): void
    {
        $store = $this->fixtureStore();
        $group = $this->save(new GroupConfig(), $store, 'cs-sorter-group');
        $first = $this->key($store, self::SORTER_KEYS . 'first', 'input', true);
        $second = $this->key($store, self::SORTER_KEYS . 'second', 'input', true);
        $third = $this->key($store, self::SORTER_KEYS . 'third', 'input', true);
        // inserted out of sorter order; the last two share a sorter and fall back to id
        $this->relate($group, $third, 1);
        $this->relate($group, $second, 5);
        $this->relate($group, $first, 5);

        $collection = $this->save(new CollectionConfig(), $store, 'cs-sorter-collection');
        $other = $this->save(new GroupConfig(), $store, 'cs-sorter-other-group');
        $this->relateCollection($collection, $group, 9);
        $this->relateCollection($collection, $other, 2);

        $page = static fn (string $args) => self::QUERY_BY_ID . $store->getId() . ') {
            groups { edges { node { id keys' . $args . ' { totalCount edges { node { name } } } } } }
            collections { edges { node { groups { edges { node { name } } } } } } } }';
        $data = $this->execute($page(''))['getClassificationstoreConfiguration'];
        $names = static fn (array $connection) => array_column(array_column($connection['edges'], 'node'), 'name');
        $groups = array_column(array_column($data['groups']['edges'], 'node'), null, 'id');

        $this->assertSame(
            [self::SORTER_KEYS . 'third', self::SORTER_KEYS . 'first', self::SORTER_KEYS . 'second'],
            $names($groups[$group->getId()]['keys'])
        );
        $this->assertSame(
            ['cs-sorter-other-group', 'cs-sorter-group'],
            $names($data['collections']['edges'][0]['node']['groups'])
        );

        $paged = $this->execute($page('(first: 1, after: 1)'))['getClassificationstoreConfiguration'];
        $pagedGroups = array_column(array_column($paged['groups']['edges'], 'node'), null, 'id');
        $this->assertSame([self::SORTER_KEYS . 'first'], $names($pagedGroups[$group->getId()]['keys']));
        $this->assertSame(3, $pagedGroups[$group->getId()]['keys']['totalCount']);
    }

    public function testIdentifierResolvesOnEveryTypeAndIsNullWhereNoneIsStored(): void
    {
        $store = $this->fixtureStore();
        $this->save(new CollectionConfig(), $store, 'cs-ident-collection', 'datahub_cfg_collection');
        $subGroup = $this->subGroup($store, 'cs-ident-subgroup');
        $bare = new SubGroupConfig();
        $bare->setStoreId($store->getId());
        $bare->setName('cs-ident-bare');
        $bare->getDao()->save();
        array_unshift($this->created, $bare);

        $data = $this->execute(self::QUERY_BY_ID . $store->getId() . ') { identifier
            collections { edges { node { identifier } } }
            subGroups { edges { node { name identifier } } } } }')['getClassificationstoreConfiguration'];

        $this->assertSame($store->getIdentifier(), $data[self::IDENTIFIER]);
        $this->assertSame('datahub_cfg_collection', $data['collections']['edges'][0]['node'][self::IDENTIFIER]);
        $identifiers = array_column(array_column($data['subGroups']['edges'], 'node'), self::IDENTIFIER, 'name');
        $this->assertSame($subGroup->getIdentifier(), $identifiers['cs-ident-subgroup']);
        $this->assertNull($identifiers['cs-ident-bare']);

        $bareCollection = new CollectionConfig();
        $bareCollection->setStoreId($store->getId());
        $bareCollection->setName('cs-ident-bare-collection');
        // save() generates an identifier, so an entity that has none is only reachable through the DAO
        $bareCollection->getDao()->save();
        array_unshift($this->created, $bareCollection);

        $bareStore = new StoreConfig();
        $bareStore->setName('datahub-cs-config-bare-' . uniqid());
        $bareStore->setEngine('document');
        $bareStore->getDao()->save();
        $this->created[] = $bareStore;

        $bare = $this->execute(self::QUERY_BY_ID . $store->getId() . ') {
            collections { edges { node { name identifier } } } } }')['getClassificationstoreConfiguration'];
        $bareNodes = array_column($bare['collections']['edges'], 'node');
        $collectionIdentifiers = array_column($bareNodes, self::IDENTIFIER, 'name');
        $this->assertSame('datahub_cfg_collection', $collectionIdentifiers['cs-ident-collection']);
        $this->assertNull($collectionIdentifiers['cs-ident-bare-collection']);

        $bareData = $this->execute(
            self::QUERY_BY_ID . $bareStore->getId() . ') { identifier } }'
        )['getClassificationstoreConfiguration'];
        $this->assertNull($bareData[self::IDENTIFIER]);
    }

    public function testALocalizedFlagKeepsItsThreeStates(): void
    {
        $store = $this->fixtureStore();
        foreach (['yes' => true, 'no' => false, 'unset' => null] as $name => $localized) {
            $key = $this->key($store, 'cs-localized-' . $name, 'input', true);
            $key->setLocalized($localized);
            $key->save();
        }

        $keys = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { edges { node { name localized } } } } }'
        )['getClassificationstoreConfiguration']['keys'];
        $byName = array_column(array_column($keys['edges'], 'node'), 'localized', 'name');

        $this->assertTrue($byName['cs-localized-yes']);
        $this->assertFalse($byName['cs-localized-no']);
        $this->assertNull($byName['cs-localized-unset']);
    }

    public function testEachGroupKeyEdgeCarriesTheSubGroupOfItsOwnAssignment(): void
    {
        $store = $this->fixtureStore();
        $north = $this->subGroup($store, 'cs-edge-north');
        $south = $this->subGroup($store, 'cs-edge-south');
        $groupA = $this->save(new GroupConfig(), $store, 'cs-edge-group-a');
        $groupB = $this->save(new GroupConfig(), $store, 'cs-edge-group-b');
        $shared = $this->key($store, 'cs-edge-shared', 'input', true);
        $plain = $this->key($store, 'cs-edge-plain', 'input', true);
        $this->relate($groupA, $shared, 1, $north->getIdentifier());
        $this->relate($groupA, $plain, 2);
        $this->relate($groupB, $shared, 1, $south->getIdentifier());

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { groups { edges { node { name
            keys { edges { cursor node { name } subGroup { id name identifier } } } } } } } }'
        )['getClassificationstoreConfiguration'];
        $edges = [];
        foreach ($data['groups']['edges'] as $groupEdge) {
            foreach ($groupEdge['node']['keys']['edges'] as $edge) {
                $edges[$groupEdge['node']['name'] . '/' . $edge['node']['name']] = $edge['subGroup'];
            }
        }

        $this->assertSame('cs-edge-north', $edges['cs-edge-group-a/cs-edge-shared']['name']);
        $this->assertSame($north->getIdentifier(), $edges['cs-edge-group-a/cs-edge-shared'][self::IDENTIFIER]);
        $this->assertNull($edges['cs-edge-group-a/cs-edge-plain']);
        $this->assertSame('cs-edge-south', $edges['cs-edge-group-b/cs-edge-shared']['name']);
    }

    public function testTheSelectCountDoesNotGrowWithTheNumberOfEdgesOfAPage(): void
    {
        $store = $this->fixtureStore();
        $subGroup = $this->subGroup($store, 'cs-batch-subgroup');
        $group = $this->save(new GroupConfig(), $store, 'cs-batch-group');
        for ($i = 0; $i < 5; $i++) {
            $key = $this->key($store, 'cs-batch-key-' . $i, 'input', true);
            $this->relate($group, $key, $i, $subGroup->getIdentifier());
        }

        $selects = function (string $first) use ($store): int {
            $db = Db::get();
            $sql = "SHOW SESSION STATUS LIKE 'Com_select'";
            $status = static fn (): int => (int) $db->fetchAssociative($sql)['Value'];
            $before = $status();
            $this->execute(self::QUERY_BY_ID . $store->getId() . ') { groups { edges { node {
                keys(first: ' . $first . ') { edges { subGroup { name } } } } } } } }');

            return $status() - $before;
        };

        $this->assertSame($selects('1'), $selects('5'));

        $whole = $this->execute(
            self::QUERY_BY_ID . $store->getId()
            . ') { groups { edges { node { keys { edges { subGroup { name } } } } } } } }'
        )['getClassificationstoreConfiguration'];
        $this->assertCount(5, $whole['groups']['edges'][0]['node']['keys']['edges']);
    }

    private function schema(bool $customMetadata): Schema
    {
        $builder = new ConfigurationQueryBuilder(new ConfigurationResolver(new StoreLoader()), $customMetadata);
        $fields = $builder->buildFields();

        return new Schema(['query' => new ObjectType(['name' => 'Query', 'fields' => $fields])]);
    }

    private function type(Schema $schema, string $name): ObjectType
    {
        return $schema->getType($name);
    }

    private function execute(string $query): array
    {
        $result = GraphQL::executeQuery($this->schema(true), $query)->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result['errors'] ?? []));

        return $result['data'];
    }

    private function configuration(array $entities): Configuration
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSpecialEntities')->willReturn($entities);

        return $configuration;
    }

    private function fixtureStore(): StoreConfig
    {
        $store = new StoreConfig();
        $store->setName('datahub-cs-config-' . uniqid());
        // structuredTable is held by no value column of the default EAV engine
        $store->setEngine('document');
        $store->save();
        $this->created[] = $store;

        return $store;
    }

    private function save(
        CollectionConfig|GroupConfig $entity,
        StoreConfig $store,
        string $name,
        ?string $identifier = null,
        ?array $metadata = null
    ): CollectionConfig|GroupConfig {
        $entity->setStoreId($store->getId());
        $entity->setName($name);
        if ($identifier !== null) {
            $entity->setIdentifier($identifier);
        }
        if ($metadata !== null) {
            $entity->setCustomMetadata($metadata);
        }
        $entity->save();
        array_unshift($this->created, $entity);

        return $entity;
    }

    private function nullIdentifierGroup(StoreConfig $store): GroupConfig
    {
        // save() generates an identifier, so a group that has none is only reachable through the DAO
        $group = new GroupConfig();
        $group->setStoreId($store->getId());
        $group->setName('cs-group-unused');
        $group->getDao()->save();
        array_unshift($this->created, $group);

        return $group;
    }

    private function key(
        StoreConfig $store,
        string $name,
        string $type,
        bool $enabled,
        ?string $identifier = null,
        ?array $metadata = null,
        bool $withoutIdentifier = false,
    ): KeyConfig {
        $key = new KeyConfig();
        $key->setStoreId($store->getId());
        $key->setName($name);
        $key->setType($type);
        $key->setEnabled($enabled);
        if ($identifier !== null) {
            $key->setIdentifier($identifier);
        }
        if ($metadata !== null) {
            $key->setCustomMetadata($metadata);
        }
        // save() generates an identifier, so a key that has none is only reachable through the DAO
        $withoutIdentifier ? $key->getDao()->save() : $key->save();
        array_unshift($this->created, $key);

        return $key;
    }

    private function relate(GroupConfig $group, KeyConfig $key, int $sorter = 0, ?string $subGroup = null): void
    {
        $relation = new KeyGroupRelation();
        $relation->setGroupId($group->getId());
        $relation->setKeyId($key->getId());
        $relation->setSorter($sorter);
        if ($subGroup !== null) {
            $relation->setSubGroup($subGroup);
        }
        $relation->save();
    }

    private function relateCollection(CollectionConfig $collection, GroupConfig $group, int $sorter = 0): void
    {
        $relation = new CollectionGroupRelation();
        $relation->setColId($collection->getId());
        $relation->setGroupId($group->getId());
        $relation->setSorter($sorter);
        $relation->save();
    }

    private function subGroup(StoreConfig $store, string $name): SubGroupConfig
    {
        $subGroup = new SubGroupConfig();
        $subGroup->setStoreId($store->getId());
        $subGroup->setName($name);
        $subGroup->save();
        array_unshift($this->created, $subGroup);

        return $subGroup;
    }
}
