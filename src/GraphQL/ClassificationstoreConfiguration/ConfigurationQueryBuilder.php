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

use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use Pimcore\Model\DataObject\Classificationstore\LabelEntityType;

/**
 * Builds the configuration query fields for ONE endpoint. Every type is created here, per call, so two
 * endpoints with different flags in one process never share a type.
 *
 * @internal
 */
final class ConfigurationQueryBuilder
{
    private const FIELD_GET = 'getClassificationstoreConfiguration';

    private const FIELD_LISTING = 'getClassificationstoreConfigurationListing';

    private const PREFIX = 'ClassificationstoreConfig';

    private const DESCRIPTION = 'description';

    private const RESOLVE = 'resolve';

    private const BY_ID = 'In ascending order of id.';

    private const BY_SORTER = 'In ascending order of the sorter of the assignment, then of id.';

    public function __construct(
        private readonly ConfigurationResolver $resolver,
        private readonly bool $customMetadata
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function firstAfter(): array
    {
        return [
            'first' => [
                'type' => Type::int(),
                self::DESCRIPTION => 'The page size, a positive integer. 100 if omitted; there is no upper limit',
            ],
            'after' => ['type' => Type::int(), self::DESCRIPTION => 'The number of entries to skip'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function buildFields(): array
    {
        $key = $this->entity('Key', LabelEntityType::Key, [
            'identifier' => $this->identifierField(),
            'type' => ['type' => Type::string(), self::RESOLVE => static fn ($entity) => $entity->getType()],
            'enabled' => ['type' => Type::boolean(), self::RESOLVE => static fn ($entity) => $entity->getEnabled()],
            'localized' => [
                'type' => Type::boolean(),
                self::DESCRIPTION => 'true: localized, false: language independent, null: left to the class field',
                self::RESOLVE => static fn ($entity) => $entity->getLocalized(),
            ],
        ]);
        $keys = $this->connection('Key', $key);
        $subGroup = $this->entity('SubGroup', LabelEntityType::SubGroup, ['identifier' => $this->identifierField()]);
        $subGroups = $this->connection('SubGroup', $subGroup);
        $groupKeys = $this->connection('GroupKey', $key, ['subGroup' => [
            'type' => $subGroup,
            self::DESCRIPTION => 'The sub group of this assignment of the key to the group, null if it has none',
        ]], 'Key');

        $group = $this->entity('Group', LabelEntityType::Group, [
            'identifier' => $this->identifierField(),
            'keys' => [
                'type' => $groupKeys,
                'args' => $this->firstAfter(),
                self::DESCRIPTION => self::BY_SORTER,
                self::RESOLVE => fn ($group, array $args) => $this->resolver->groupKeys($group, $args),
            ],
        ]);
        $groups = $this->connection('Group', $group);

        $collection = $this->entity('Collection', LabelEntityType::Collection, [
            'identifier' => $this->identifierField(),
            'groups' => [
                'type' => $groups,
                'args' => $this->firstAfter(),
                self::DESCRIPTION => self::BY_SORTER,
                self::RESOLVE => fn ($collection, array $args) => $this->resolver->collectionGroups($collection, $args),
            ],
        ]);
        $collections = $this->connection('Collection', $collection);

        $store = $this->entity('Store', LabelEntityType::Store, [
            'identifier' => $this->identifierField(),
            'collections' => $this->storeList($collections, 'collections'),
            'groups' => $this->storeList($groups, 'groups'),
            'subGroups' => $this->storeList($subGroups, 'subGroups'),
            'keys' => $this->storeList($keys, 'keys'),
        ]);

        return [
            self::FIELD_GET => [
                'name' => self::FIELD_GET,
                'args' => [
                    'id' => ['type' => Type::nonNull(Type::int()), self::DESCRIPTION => 'The numeric id of the store'],
                ],
                'type' => $store,
                self::RESOLVE => fn ($value, array $args) => $this->resolver->getStore($args['id']),
            ],
            self::FIELD_LISTING => [
                'name' => self::FIELD_LISTING,
                'args' => $this->firstAfter(),
                'type' => $this->connection('Store', $store),
                self::DESCRIPTION => self::BY_ID,
                self::RESOLVE => fn ($value, array $args) => $this->resolver->stores($args),
            ],
        ];
    }

    private function identifierField(): array
    {
        return ['type' => Type::string(), self::RESOLVE => static fn ($entity) => $entity->getIdentifier()];
    }

    private function storeList(ObjectType $connection, string $method): array
    {
        return [
            'type' => $connection,
            'args' => $this->firstAfter(),
            self::DESCRIPTION => self::BY_ID,
            self::RESOLVE => fn ($store, array $args) => $this->resolver->$method($store, $args),
        ];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function entity(string $name, LabelEntityType $labelType, array $extra): ObjectType
    {
        $labelRow = new ObjectType([
            'name' => self::PREFIX . $name . 'Label',
            'fields' => [
                'language' => Type::nonNull(Type::string()),
                'title' => Type::string(),
                self::DESCRIPTION => Type::string(),
            ],
        ]);

        $fields = $extra + [
            'id' => ['type' => Type::int(), self::RESOLVE => static fn ($entity) => $entity->getId()],
            'name' => ['type' => Type::string(), self::RESOLVE => static fn ($entity) => $entity->getName()],
            self::DESCRIPTION => [
                'type' => Type::string(),
                self::RESOLVE => static fn ($entity) => $entity->getDescription(),
            ],
            'labels' => [
                'type' => Type::listOf(Type::nonNull($labelRow)),
                self::RESOLVE => fn ($entity) => $this->resolver->labels($labelType, $entity->getId()),
            ],
        ];

        if ($this->customMetadata && $labelType !== LabelEntityType::Store) {
            $fields['customMetadata'] = [
                'type' => Type::listOf(Type::nonNull(new ObjectType([
                    'name' => self::PREFIX . $name . 'Metadata',
                    'fields' => ['key' => Type::nonNull(Type::string()), 'value' => Type::string()],
                ]))),
                self::RESOLVE => fn ($entity) => $this->resolver->customMetadata($entity),
            ];
        }

        return new ObjectType(['name' => self::PREFIX . $name, 'fields' => $fields]);
    }

    /**
     * @param array<string, mixed> $edgeFields
     */
    private function connection(
        string $name,
        ObjectType $node,
        array $edgeFields = [],
        ?string $entries = null,
    ): ObjectType {
        $edge = new ObjectType([
            'name' => self::PREFIX . $name . 'Edge',
            'fields' => ['cursor' => Type::string(), 'node' => $node] + $edgeFields,
        ]);

        return new ObjectType([
            'name' => self::PREFIX . $name . 'Connection',
            'fields' => [
                'edges' => Type::listOf($edge),
                'totalCount' => [
                    'type' => Type::int(),
                    self::DESCRIPTION => 'The total count of all ' . ($entries ?? $name) . ' entries in this listing',
                ],
            ],
        ]);
    }
}
