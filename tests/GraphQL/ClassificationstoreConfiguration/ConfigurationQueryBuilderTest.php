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
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\ClassDefinitionReader;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\ConfigurationQueryBuilder;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\ConfigurationResolver;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreConfiguration\StoreLoader;
use Pimcore\Bundle\DataHubBundle\GraphQL\Query\QueryType;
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

    private const QUERY_BY_ID = '{ getClassificationstoreConfiguration(id: ';

    private const CONFIGURATION = 'classificationstore_configuration';

    private const METADATA_FLAG = 'classificationstore_custom_metadata';

    private const SCOPE_CLASS = 'DatahubCsScopeClass';

    private const CS_FIELD = 'cs';

    private const QUERY_FIELD = 'getClassificationstoreConfiguration';

    private const LISTING_FIELD = 'getClassificationstoreConfigurationListing';

    private const KEYS_WITH_ID = ') { keys { edges { node { id ';

    private const CLOSE_FIVE = ' } } } } }';

    private const OPTION_LABELS_FIELD = 'optionLabels';

    private const OPTION_LABELS = 'optionLabels { option language label }';

    private const GROUP_KEYS_QUERY = ') { groups { edges { node { id keys'
        . ' { edges { subGroup node { id name } } } } } } } }';

    /**
     * @var array<string, array{defined: array<string, int>, exposed: list<string>}> published classes by name
     */
    private array $published = [];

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
            $edgeFields = $owner === self::GROUP && $field === 'keys'
                ? ['cursor', 'node', 'subGroup']
                : ['cursor', 'node'];
            $this->assertSame($edgeFields, $edge->getFieldNames(), $field);
            $this->assertSame('ClassificationstoreConfig' . $node, $edge->getField('node')->getType()->name, $field);
        }
        $this->assertSame(['edges', 'totalCount'], $listing->getType()->getFieldNames());
    }

    public function testCustomMetadataValueIsOneSharedAnyScalarAndPassesStructureThrough(): void
    {
        $schema = $this->schema(true);
        $types = [];
        foreach (['Collection', 'Group', 'SubGroup', 'Key'] as $name) {
            $pair = $this->type($schema, 'ClassificationstoreConfig' . $name . 'Metadata');
            $types[] = $pair->getField('value')->getType();
        }
        $this->assertSame($types[0], $types[1]);
        $this->assertSame($types[0], $types[2]);
        $this->assertSame($types[0], $types[3]);

        $key = new KeyConfig();
        $key->setCustomMetadata(['list' => [1, 2], 'obj' => ['a' => ['b' => 1]], 'json' => '{"a":1}', 'none' => null]);
        $this->assertSame(
            [
                ['key' => 'list', 'value' => [1, 2]],
                ['key' => 'obj', 'value' => ['a' => ['b' => 1]]],
                ['key' => 'json', 'value' => '{"a":1}'],
                ['key' => 'none', 'value' => null],
            ],
            $this->resolver()->customMetadata($key)
        );
    }

    public function testCustomMetadataAndIdentifierAreOnlyOnTheEntitiesThatCarryThem(): void
    {
        $schema = $this->schema(true);

        $this->assertFalse($this->type($schema, self::STORE)->hasField(self::CUSTOM_METADATA));
        foreach (['Collection', 'Group', 'SubGroup', 'Key'] as $name) {
            $type = $this->type($schema, 'ClassificationstoreConfig' . $name);
            $this->assertTrue($type->hasField(self::CUSTOM_METADATA), $name);
        }
        foreach (['Store', 'Collection', 'SubGroup', 'Group', 'Key'] as $name) {
            $type = $this->type($schema, 'ClassificationstoreConfig' . $name);
            $this->assertSame('String', $type->getField(self::IDENTIFIER)->getType()->name, $name);
        }
        $this->assertFalse($this->type($schema, self::KEY)->hasField('title'));
    }

    public function testIdentifierIsPublishedOnStoreCollectionAndSubGroupAndNullWhereThereIsNone(): void
    {
        $store = $this->fixtureStore();
        $collection = $this->save(new CollectionConfig(), $store, 'cs-collection-ident', 'datahub_cfg_collection');
        $subGroup = new SubGroupConfig();
        $subGroup->setStoreId($store->getId());
        $subGroup->setName('cs-subgroup-ident');
        // save() generates an identifier, so a sub group that has none is only reachable through the DAO
        $subGroup->getDao()->save();
        array_unshift($this->created, $subGroup);

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { identifier
                 collections { edges { node { identifier } } } subGroups { edges { node { identifier } } } } }'
        )[self::QUERY_FIELD];

        $this->assertSame($store->getIdentifier(), $data[self::IDENTIFIER]);
        $this->assertSame('datahub_cfg_collection', $data['collections']['edges'][0]['node'][self::IDENTIFIER]);
        $this->assertNull($data['subGroups']['edges'][0]['node'][self::IDENTIFIER]);
        $this->assertNotNull($collection->getId());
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
        $languages = ['de', 'en'];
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

        $this->assertSame(
            [['language' => $languages[0], 'title' => 'Stored title', 'description' => null]],
            $groups[$active->getId()]['labels']
        );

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
        $label->setLanguage('de');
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

    public function testAStoreIsFetchedByIdentifierAndAnOutOfScopeOrUnknownOneIsNull(): void
    {
        $store = $this->fixtureStore();
        $outside = $this->fixtureStore(false);
        $query = static fn (string $identifier) => '{ getClassificationstoreConfiguration(identifier: "'
            . $identifier . '") { id name identifier } }';

        $data = $this->execute($query($store->getIdentifier()))[self::QUERY_FIELD];
        $this->assertSame($store->getId(), $data['id']);
        $this->assertNull($this->execute($query($outside->getIdentifier()))[self::QUERY_FIELD]);
        $this->assertNull($this->execute($query('no-such-store-identifier'))[self::QUERY_FIELD]);
    }

    public function testExactlyOneOfIdAndIdentifierIsRequired(): void
    {
        $store = $this->fixtureStore();
        foreach (['', '(id: ' . $store->getId() . ', identifier: "' . $store->getIdentifier() . '")'] as $arguments) {
            $result = GraphQL::executeQuery(
                $this->schema(true),
                '{ getClassificationstoreConfiguration' . $arguments . ' { name } }'
            )->toArray();
            $this->assertStringContainsString('`id` and `identifier`', $result['errors'][0]['message']);
        }
    }

    public function testAKeyPublishesItsStoredDefinitionDecoded(): void
    {
        $store = $this->fixtureStore();
        $key = $this->key($store, 'cs-definition-key', 'select', true);
        $key->setDefinition('{"fieldtype":"select","options":[{"key":"A","value":"a"},{"key":"B","value":"b"}]}');
        $key->save();

        $node = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { edges { node { definition } } } } }'
        )[self::QUERY_FIELD]['keys']['edges'][0]['node'];

        // the JSON column stores an object with its keys reordered, so compare without regard to key order
        $this->assertEquals(
            ['fieldtype' => 'select', 'options' => [['key' => 'A', 'value' => 'a'], ['key' => 'B', 'value' => 'b']]],
            $node['definition']
        );
    }

    public function testAKeyWithoutADefinitionPublishesAnEmptyOne(): void
    {
        $store = $this->fixtureStore();
        $null = $this->key($store, 'cs-definition-null', 'input', true);
        // no setDefinition(): KeyConfig::setDefinition() takes a string, so a key never given one is the null case
        $null->save();

        $edges = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { edges { node { definition } } } } }'
        )[self::QUERY_FIELD]['keys']['edges'];

        $this->assertCount(1, $edges);
        $this->assertSame([], $edges[0]['node']['definition']);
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

        $default = $this->execute($query(''))[self::QUERY_FIELD]['keys'];
        $large = $this->execute($query('(first: 150)'))[self::QUERY_FIELD]['keys'];

        $this->assertCount(100, $default['edges']);
        $this->assertSame(103, $default['totalCount']);
        $this->assertCount(103, $large['edges']);
        $this->assertSame(103, $large['totalCount']);
    }

    public function testAFirstBelowOneIsRefusedNamingTheArgument(): void
    {
        $store = $this->fixtureStore();
        $this->key($store, 'cs-refused', 'input', true);

        foreach ([0, -3] as $first) {
            $result = GraphQL::executeQuery(
                $this->schema(true),
                self::QUERY_BY_ID . $store->getId() . ') { keys(first: ' . $first . ') { edges { cursor } } } }'
            )->toArray();

            $this->assertStringContainsString('first', $result['errors'][0]['message']);
            $this->assertNull($result['data'][self::QUERY_FIELD]['keys']);
        }
    }

    public function testTwoKeysSharingANameAreBothPublished(): void
    {
        $store = $this->fixtureStore();
        $first = $this->key($store, 'cs-same-name', 'input', true);
        $second = $this->key($store, 'cs-same-name', 'input', true);

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { totalCount edges { node { id name } } } } }'
        )[self::QUERY_FIELD]['keys'];

        $this->assertSame(2, $data['totalCount']);
        $this->assertEqualsCanonicalizing(
            [$first->getId(), $second->getId()],
            array_column(array_column($data['edges'], 'node'), 'id')
        );
    }

    public function testRelationConnectionsAreOrderedBySorter(): void
    {
        $store = $this->fixtureStore();
        $collection = $this->save(new CollectionConfig(), $store, 'cs-sorted-collection');
        $groups = [];
        foreach (['a', 'b', 'c'] as $name) {
            $groups[$name] = $this->save(new GroupConfig(), $store, 'cs-sorted-group-' . $name);
        }
        // by id: a, b, c; by sorter: b (1), then the tie a and c (5) by id
        $this->relateCollection($collection, $groups['a'], 5);
        $this->relateCollection($collection, $groups['b'], 1);
        $this->relateCollection($collection, $groups['c'], 5);

        $keys = [];
        foreach (['a', 'b', 'c'] as $name) {
            $keys[$name] = $this->key($store, 'cs-sorted-key-' . $name, 'input', true);
        }
        $this->relate($groups['a'], $keys['a'], 7);
        $this->relate($groups['a'], $keys['b'], 2);
        $this->relate($groups['a'], $keys['c'], 7);

        $data = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') {
                 collections { edges { node { groups { edges { node { id } } } } } }
                 groups { edges { node { id keys { edges { node { id } } } } } }
                 keys { edges { node { id } } } } }'
        )[self::QUERY_FIELD];

        $ids = static fn (array $connection) => array_column(array_column($connection['edges'], 'node'), 'id');
        $this->assertSame(
            [$groups['b']->getId(), $groups['a']->getId(), $groups['c']->getId()],
            $ids($data['collections']['edges'][0]['node']['groups'])
        );
        $this->assertSame(
            [$groups['a']->getId(), $groups['b']->getId(), $groups['c']->getId()],
            $ids($data['groups'])
        );
        $this->assertSame(
            [$keys['a']->getId(), $keys['b']->getId(), $keys['c']->getId()],
            $ids($data['keys'])
        );
        $this->assertSame(
            [$keys['b']->getId(), $keys['a']->getId(), $keys['c']->getId()],
            $ids($data['groups']['edges'][0]['node']['keys'])
        );
    }

    public function testAKeyPublishesItsLocalizedFlagAndNullWhereItHasNone(): void
    {
        $store = $this->fixtureStore();
        $localized = $this->key($store, 'cs-localized', 'input', true);
        $localized->setLocalized(true);
        $localized->save();
        $this->key($store, 'cs-inherits', 'input', true);

        $keys = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { edges { node { name localized } } } } }'
        )[self::QUERY_FIELD]['keys'];

        $byName = array_column(array_column($keys['edges'], 'node'), 'localized', 'name');
        $this->assertTrue($byName['cs-localized']);
        $this->assertNull($byName['cs-inherits']);
    }

    public function testAGroupKeyEdgeCarriesTheSubGroupOfThatAssignment(): void
    {
        $store = $this->fixtureStore();
        $one = $this->save(new GroupConfig(), $store, 'cs-assign-one');
        $two = $this->save(new GroupConfig(), $store, 'cs-assign-two');
        $shared = $this->key($store, 'cs-assigned', 'input', true);
        foreach (['sub_one', 'sub_two'] as $identifier) {
            $subGroup = new SubGroupConfig();
            $subGroup->setStoreId($store->getId());
            $subGroup->setName('cs-' . $identifier);
            $subGroup->setIdentifier($identifier);
            $subGroup->save();
            array_unshift($this->created, $subGroup);
        }
        $this->relate($one, $shared, 0, 'sub_one');
        $this->relate($two, $shared, 0, 'sub_two');
        $bare = $this->key($store, 'cs-assigned-bare', 'input', true);
        $this->relate($one, $bare);

        $groups = $this->execute(
            self::QUERY_BY_ID . $store->getId() . self::GROUP_KEYS_QUERY
        )[self::QUERY_FIELD]['groups']['edges'];

        $subGroups = [];
        foreach ($groups as $group) {
            foreach ($group['node']['keys']['edges'] as $edge) {
                $subGroups[$group['node']['id']][$edge['node']['name']] = $edge['subGroup'];
            }
        }
        $this->assertSame(['cs-assigned' => 'sub_one', 'cs-assigned-bare' => null], $subGroups[$one->getId()]);
        $this->assertSame(['cs-assigned' => 'sub_two'], $subGroups[$two->getId()]);
    }

    public function testLabelsArePublishedFromTheStoredRows(): void
    {
        $store = $this->fixtureStore();
        $stored = $this->save(new GroupConfig(), $store, 'cs-labelled');
        $bare = $this->save(new GroupConfig(), $store, 'cs-unlabelled');
        // stored out of order and in a language outside the valid set
        foreach ([['sq_MK', 'Titulli', 'Pershkrimi'], ['de', 'Titel', null]] as [$language, $title, $description]) {
            $label = new Label();
            $label->setEntityType(LabelEntityType::Group);
            $label->setEntityId($stored->getId());
            $label->setLanguage($language);
            $label->setTitle($title);
            if ($description !== null) {
                $label->setDescription($description);
            }
            $label->save();
            $this->created[] = $label;
        }

        $groups = $this->execute(
            self::QUERY_BY_ID . $store->getId()
                . ') { groups { edges { node { id labels { language title description } } } } } }'
        )[self::QUERY_FIELD]['groups']['edges'];

        $labels = array_column(array_column($groups, 'node'), 'labels', 'id');
        $this->assertSame([
            ['language' => 'de', 'title' => 'Titel', 'description' => null],
            ['language' => 'sq_MK', 'title' => 'Titulli', 'description' => 'Pershkrimi'],
        ], $labels[$stored->getId()]);
        $this->assertSame([], $labels[$bare->getId()]);
    }

    public function testAKeyPublishesItsOptionLabelRowsAsStoredInOptionThenLanguageOrder(): void
    {
        $store = $this->fixtureStore();
        $select = $this->key($store, 'cs-options', 'select', true);
        $bare = $this->key($store, 'cs-options-bare', 'select', true);
        // out of order, a language outside the valid set, and an option the definition does not list
        $this->optionLabel($select, 'b', 'de', 'Bee');
        $this->optionLabel($select, 'a', 'sq_MK', 'Aje');
        $this->optionLabel($select, 'a', 'de', null);
        $this->optionLabel($select, 'gone', 'de', 'Weg');

        $keys = $this->execute(
            self::QUERY_BY_ID . $store->getId() . self::KEYS_WITH_ID . self::OPTION_LABELS . self::CLOSE_FIVE
        )[self::QUERY_FIELD]['keys']['edges'];

        $byId = array_column(array_column($keys, 'node'), self::OPTION_LABELS_FIELD, 'id');
        $this->assertSame([
            ['option' => 'a', 'language' => 'de', 'label' => null],
            ['option' => 'a', 'language' => 'sq_MK', 'label' => 'Aje'],
            ['option' => 'b', 'language' => 'de', 'label' => 'Bee'],
            ['option' => 'gone', 'language' => 'de', 'label' => 'Weg'],
        ], $byId[$select->getId()]);
        $this->assertSame([], $byId[$bare->getId()]);
    }

    public function testOptionLabelsAreOnTheKeyUnderAGroupToo(): void
    {
        $store = $this->fixtureStore();
        $group = $this->save(new GroupConfig(), $store, 'cs-options-group');
        $key = $this->key($store, 'cs-options-grouped', 'select', true);
        $this->relate($group, $key);
        $this->optionLabel($key, 'a', 'de', 'Ah');

        $groups = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { groups { edges { node { keys { edges { node { '
                . self::OPTION_LABELS . ' } } } } } } } }'
        )[self::QUERY_FIELD]['groups']['edges'];

        $this->assertSame(
            [['option' => 'a', 'language' => 'de', 'label' => 'Ah']],
            $groups[0]['node']['keys']['edges'][0]['node'][self::OPTION_LABELS_FIELD]
        );
    }

    public function testTheOptionLabelFieldIsANonNullListOfNonNullRowsWithExactlyThreeFields(): void
    {
        $field = $this->type($this->schema(false), self::KEY)->getField(self::OPTION_LABELS_FIELD);

        $list = $field->getType();
        $this->assertSame('[ClassificationstoreKeyOptionLabel!]!', (string) $list);
        $row = $list->getInnermostType();
        $this->assertSame(['option', 'language', 'label'], array_keys($row->getFields()));
        $this->assertSame('String!', (string) $row->getField('option')->getType());
        $this->assertSame('String!', (string) $row->getField('language')->getType());
        $this->assertSame('String', (string) $row->getField('label')->getType());
    }

    public function testOptionLabelsCostOneStatementForAPageHoweverManyKeysItHolds(): void
    {
        $store = $this->fixtureStore();
        foreach (range(1, 15) as $number) {
            $key = $this->key($store, 'cs-count-' . $number, 'select', true);
            $this->optionLabel($key, 'a', 'de', 'A');
            $this->optionLabel($key, 'a', 'en', 'A');
        }
        $query = static fn (int $first, string $fields) => self::QUERY_BY_ID . $store->getId()
            . ') { keys(first: ' . $first . ') { edges { node { id ' . $fields . self::CLOSE_FIVE;

        $five = $this->selects($query(5, self::OPTION_LABELS));
        $fifteen = $this->selects($query(15, self::OPTION_LABELS));
        $withLabels = $this->selects($query(15, self::OPTION_LABELS . ' labels { language }'));
        $without = $this->selects($query(15, ''));

        $this->assertSame($five, $fifteen);
        $this->assertSame($fifteen, $withLabels - 1);
        $this->assertSame($without + 1, $fifteen);
    }

    public function testAKeyReachedThroughStoreAndGroupInOneQueryLoadsItsOptionLabelsOnce(): void
    {
        $store = $this->fixtureStore();
        $group = $this->save(new GroupConfig(), $store, 'cs-twice-group');
        $key = $this->key($store, 'cs-twice', 'select', true);
        $this->relate($group, $key);
        $this->optionLabel($key, 'a', 'de', 'Ah');
        $query = static fn (string $fields) => self::QUERY_BY_ID . $store->getId()
            . self::KEYS_WITH_ID . $fields . ' } } } groups { edges { node { keys { edges { node { id '
            . $fields . ' } } } } } } } }';

        $without = $this->selects($query(''));
        $with = $this->selects($query(self::OPTION_LABELS));

        $this->assertSame($without + 1, $with);
    }

    public function testAPageWhereNoKeyHasAnyRowPublishesEmptyListsForAll(): void
    {
        $store = $this->fixtureStore();
        $this->key($store, 'cs-norows-one', 'select', true);
        $this->key($store, 'cs-norows-two', 'select', true);

        $keys = $this->execute(
            self::QUERY_BY_ID . $store->getId() . ') { keys { edges { node { ' . self::OPTION_LABELS . self::CLOSE_FIVE
        )[self::QUERY_FIELD]['keys']['edges'];

        $this->assertSame([[], []], array_column(array_column($keys, 'node'), self::OPTION_LABELS_FIELD));
    }

    public function testAQueryWithoutOptionLabelsIssuesNoStatementForThemWhateverTheKeysCarry(): void
    {
        $withRows = $this->fixtureStore();
        $withoutRows = $this->fixtureStore();
        foreach ([$withRows, $withoutRows] as $store) {
            foreach (['one', 'two'] as $name) {
                $key = $this->key($store, 'cs-lazy-' . $name, 'select', true);
                if ($store === $withRows) {
                    $this->optionLabel($key, 'a', 'de', 'A');
                }
            }
        }
        $query = static fn (StoreConfig $store, string $fields) => self::QUERY_BY_ID . $store->getId()
            . self::KEYS_WITH_ID . $fields . self::CLOSE_FIVE;

        $this->assertSame($this->selects($query($withoutRows, '')), $this->selects($query($withRows, '')));
        $this->assertSame(
            $this->selects($query($withRows, '')) + 1,
            $this->selects($query($withRows, self::OPTION_LABELS))
        );
    }

    public function testPagingIsUnchangedWhenOptionLabelsAreSelectedOnKeysCarryingSeveralRows(): void
    {
        $store = $this->fixtureStore();
        foreach (['a', 'b', 'c'] as $name) {
            $key = $this->key($store, 'cs-opt-page-' . $name, 'select', true);
            foreach (['de', 'en', 'fr'] as $language) {
                $this->optionLabel($key, 'x', $language, $language);
            }
        }
        $page = static fn (int $after) => self::QUERY_BY_ID . $store->getId()
            . ') { keys(first: 2, after: ' . $after . ') { totalCount edges { node { name ' . self::OPTION_LABELS
            . self::CLOSE_FIVE;

        $first = $this->execute($page(0))[self::QUERY_FIELD]['keys'];
        $second = $this->execute($page(2))[self::QUERY_FIELD]['keys'];

        $this->assertSame([3, 3], [$first['totalCount'], $second['totalCount']]);
        $firstNames = array_column(array_column($first['edges'], 'node'), 'name');
        $this->assertSame(['cs-opt-page-a', 'cs-opt-page-b'], $firstNames);
        $this->assertSame(['cs-opt-page-c'], array_column(array_column($second['edges'], 'node'), 'name'));
        $this->assertCount(3, $second['edges'][0]['node'][self::OPTION_LABELS_FIELD]);
    }

    public function testTheListingReturnsOnlyTheStoresThePublishedClassesReach(): void
    {
        $reached = $this->fixtureStore();
        $alsoReached = $this->fixtureStore();
        $unreached = $this->fixtureStore(false);
        $unexposed = $this->fixtureStore(false);
        $this->publish('DatahubCsOtherClass', $unexposed, false);
        $this->save(new GroupConfig(), $reached, 'cs-group-no-class-uses');

        $listing = $this->execute(
            '{ ' . self::LISTING_FIELD . ' { totalCount edges { node { id groups { totalCount } } } } }'
        )[self::LISTING_FIELD];

        $this->assertSame(2, $listing['totalCount']);
        $nodes = array_column($listing['edges'], 'node');
        $this->assertSame([$reached->getId(), $alsoReached->getId()], array_column($nodes, 'id'));
        $this->assertNotContains($unreached->getId(), array_column($nodes, 'id'));
        $this->assertNotContains($unexposed->getId(), array_column($nodes, 'id'));
        $this->assertSame(1, $nodes[0]['groups']['totalCount']);
    }

    public function testAStoreReachedOnlyThroughAnOperatorChildIsInScope(): void
    {
        $store = $this->fixtureStore(false);
        $this->publish('DatahubCsOperatorClass', $store, false);
        $field = self::CS_FIELD . $store->getId();
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getQueryEntities')->willReturn(['DatahubCsOperatorClass']);
        $configuration->method('getQueryColumnConfig')->willReturn(['columns' => [[
            'isOperator' => true,
            'attributes' => ['children' => [[
                'isOperator' => false,
                'attributes' => ['attribute' => $field, 'dataType' => 'classificationstore'],
            ]]],
        ]]]);
        $resolver = new ConfigurationResolver($configuration, new StoreLoader(), $this->resolverReader());

        $this->assertSame($store->getId(), $resolver->getStore(['id' => $store->getId()])?->getId());
    }

    public function testAnOutOfScopeStoreResolvesToNullWithoutAnError(): void
    {
        $this->fixtureStore();
        $outside = $this->fixtureStore(false);

        $data = $this->execute(self::QUERY_BY_ID . $outside->getId() . ') { name } }');

        $this->assertNull($data[self::QUERY_FIELD]);
    }

    public function testTheSettingOnWithNoPublishedClassesYieldsAnEmptyListing(): void
    {
        $this->fixtureStore(false);

        $data = $this->executeThroughTheProductionWiring(
            $this->configuration([self::CONFIGURATION => ['read' => true]]),
            '{ ' . self::LISTING_FIELD . ' { totalCount edges { cursor } } }'
        );

        $this->assertSame(['totalCount' => 0, 'edges' => []], $data[self::LISTING_FIELD]);
    }

    public function testTheProductionWiringPassesBothReaders(): void
    {
        $store = $this->fixtureStore(false);
        $name = self::SCOPE_CLASS . str_replace('.', '', uniqid('', true));
        $field = new ClassificationstoreField();
        $field->setName(self::CS_FIELD);
        $field->setTitle(self::CS_FIELD);
        $field->setStoreId($store->getId());
        $panel = new ClassDefinition\Layout\Panel();
        $panel->setName('layout');
        $panel->setChildren([$field]);
        $class = new ClassDefinition();
        $class->setName($name);
        $class->setLayoutDefinitions($panel);
        $class->save();
        $this->created[] = $class;

        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSpecialEntities')->willReturn([self::CONFIGURATION => ['read' => true]]);
        $configuration->method('getQueryEntities')->willReturn([$name]);
        $configuration->method('getQueryColumnConfig')->willReturn(['columns' => [[
            'isOperator' => false,
            'attributes' => ['attribute' => self::CS_FIELD, 'dataType' => 'classificationstore'],
        ]]]);

        $data = $this->executeThroughTheProductionWiring(
            $configuration,
            '{ ' . self::LISTING_FIELD . ' { totalCount edges { node { id } } } '
                . self::QUERY_FIELD . '(id: ' . $store->getId() . ') { id } }'
        );

        $this->assertSame(1, $data[self::LISTING_FIELD]['totalCount']);
        $this->assertSame($store->getId(), $data[self::LISTING_FIELD]['edges'][0]['node']['id']);
        $this->assertSame($store->getId(), $data[self::QUERY_FIELD]['id']);
    }

    private function executeThroughTheProductionWiring(Configuration $configuration, string $query): array
    {
        $queryType = (new \ReflectionClass(QueryType::class))->newInstanceWithoutConstructor();
        $config = ['name' => 'Query', 'fields' => []];
        $queryType->buildClassificationstoreConfigurationQueries($config, ['configuration' => $configuration]);

        $schema = new Schema(['query' => new ObjectType(['name' => 'Query', 'fields' => $config['fields']])]);
        $result = GraphQL::executeQuery($schema, $query)->toArray();
        $this->assertArrayNotHasKey('errors', $result, json_encode($result['errors'] ?? []));

        return $result['data'];
    }

    private function schema(bool $customMetadata): Schema
    {
        $fields = (new ConfigurationQueryBuilder($this->resolver(), $customMetadata))->buildFields();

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

    private function resolver(): ConfigurationResolver
    {
        $classes = $this->published;
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getQueryEntities')->willReturn(array_keys($classes));
        $configuration->method('getQueryColumnConfig')->willReturnCallback(
            static fn (string $class) => ['columns' => array_map(
                static fn (string $field) => [
                    'isOperator' => false,
                    'attributes' => ['attribute' => $field, 'dataType' => 'classificationstore'],
                ],
                $classes[$class]['exposed']
            )]
        );

        $reader = $this->resolverReader();

        return new ConfigurationResolver($configuration, new StoreLoader(), $reader);
    }

    private function resolverReader(): ClassDefinitionReader
    {
        $classes = $this->published;
        $reader = $this->createMock(ClassDefinitionReader::class);
        $reader->method('byName')->willReturnCallback(function (string $name) {
            // ClassDefinition is final and cannot be doubled
            $definition = new ClassDefinition();
            $definition->setName($name);

            return $definition;
        });
        $reader->method('field')->willReturnCallback(
            function (ClassDefinition $class, string $field) use ($classes) {
                $storeId = $classes[$class->getName()]['defined'][$field] ?? null;
                if ($storeId === null) {
                    return null;
                }
                $definition = $this->createMock(ClassificationstoreField::class);
                $definition->method('getStoreId')->willReturn($storeId);

                return $definition;
            }
        );

        return $reader;
    }

    private function publish(string $class, StoreConfig $store, bool $exposed = true): void
    {
        $this->published[$class]['defined'][self::CS_FIELD . $store->getId()] = $store->getId();
        $this->published[$class]['exposed'] ??= [];
        if ($exposed) {
            $this->published[$class]['exposed'][] = self::CS_FIELD . $store->getId();
        }
    }

    private function configuration(array $entities, array $queryEntities = []): Configuration
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSpecialEntities')->willReturn($entities);
        $configuration->method('getQueryEntities')->willReturn($queryEntities);

        return $configuration;
    }

    private function fixtureStore(bool $reachable = true): StoreConfig
    {
        $store = new StoreConfig();
        $store->setName('datahub-cs-config-' . uniqid());
        // structuredTable is held by no value column of the default EAV engine
        $store->setEngine('document');
        $store->save();
        $this->created[] = $store;
        if ($reachable) {
            $this->publish(self::SCOPE_CLASS, $store);
        }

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

    private function optionLabel(KeyConfig $key, string $option, string $language, ?string $label): void
    {
        $row = new OptionLabel();
        $row->setKeyId($key->getId());
        $row->setOptionValue($option);
        $row->setLanguage($language);
        $row->setLabel($label);
        $row->save();
        $this->created[] = $row;
    }

    private function selects(string $query): int
    {
        $db = Db::get();
        $count = static fn () => (int) $db->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $before = $count();
        $this->execute($query);

        return $count() - $before;
    }

    private function relate(GroupConfig $group, KeyConfig $key, int $sorter = 0, ?string $subGroup = null): void
    {
        $relation = new KeyGroupRelation();
        $relation->setGroupId($group->getId());
        $relation->setKeyId($key->getId());
        $relation->setSorter($sorter);
        $relation->setSubGroup($subGroup);
        $relation->save();
    }

    private function relateCollection(CollectionConfig $collection, GroupConfig $group, int $sorter): void
    {
        $relation = new CollectionGroupRelation();
        $relation->setColId($collection->getId());
        $relation->setGroupId($group->getId());
        $relation->setSorter($sorter);
        $relation->save();
    }
}
