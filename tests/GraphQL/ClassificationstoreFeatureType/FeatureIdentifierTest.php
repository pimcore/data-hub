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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\ClassificationstoreFeatureType;

use Codeception\Test\Unit;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\BooleanSelectType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\CheckboxType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\DateType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\Helper;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\MultiValueType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreFeatureType\StringType;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassificationstoreType\QualifiedFeature;
use Pimcore\Bundle\DataHubBundle\GraphQL\FeatureDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\TypeInterface\CsFeature;
use Pimcore\Bundle\DataHubBundle\Tests\GraphQL\ServiceStubTrait;
use Pimcore\Model\DataObject\Classificationstore\KeyConfig;
use Pimcore\Model\DataObject\Classificationstore\StoreConfig;

/**
 * The key identifier is published on the csFeature* object types
 * and on csFeatureInterface. Every csFeature* type merges the same field map
 * (Helper::getCommonFields(), see ClassificationstoreFeatureType/StringType.php:35), so the map is
 * asserted directly; the per-type assertions cover the types that build without a wired Service -
 * MultiselectType and QuantityValueType take one (MultiselectType.php:36, QuantityValueType.php:34)
 * and merge the very same map.
 *
 * @internal
 */
class FeatureIdentifierTest extends Unit
{
    use ServiceStubTrait;

    private const ID = 'id';

    private const IDENTIFIER = 'identifier';

    private const TITLE = 'title';

    private const CHECKBOX_TYPE = 'csFeatureCheckbox';

    /**
     * No key config is saved under this id, so KeyConfig::getById() answers with null.
     */
    private const UNRESOLVABLE_KEY_ID = 999999999;

    /**
     * @var KeyConfig[]
     */
    private array $keyConfigs = [];

    private ?StoreConfig $store = null;

    protected function _after(): void
    {
        foreach ($this->keyConfigs as $keyConfig) {
            $keyConfig->delete();
        }
        $this->keyConfigs = [];

        $this->store?->delete();
        $this->store = null;
    }

    public function testCommonFieldsPublishNoIdAndNothingDeprecated(): void
    {
        $fields = Helper::getCommonFields();

        $this->assertSame(Type::string(), $fields[self::IDENTIFIER]['type']);
        $this->assertArrayNotHasKey(self::ID, $fields);

        foreach ($fields as $name => $field) {
            $this->assertArrayNotHasKey('deprecationReason', $field, $name);
        }
    }

    public function testTheMarkerOfTheRemovedIdIsGone(): void
    {
        $this->assertFalse(method_exists(Helper::class, 'getIdDeprecationReason'));
        $this->assertFalse(defined(Helper::class . '::ID_DEPRECATION_REASON'));
    }

    public function testTitleStaysPublishedAndResolvesToTheTitleOfTheKey(): void
    {
        $fields = Helper::getCommonFields();
        $this->assertSame(Type::string(), $fields[self::TITLE]['type']);
        $this->assertArrayNotHasKey('deprecationReason', $fields[self::TITLE]);

        $keyId = $this->createKeyConfig('datahub_feature_title', 'A key title');

        $this->assertSame('A key title', $this->resolve(self::TITLE, $this->createDescriptor($keyId)));
    }

    public function testTheFeatureTypesBuiltWithoutAServicePublishIdentifierAndNoId(): void
    {
        foreach (array_merge($this->featureTypes(), $this->addedTypes()) as $type) {
            $identifier = $type->getField(self::IDENTIFIER);
            $this->assertSame(Type::string(), $identifier->getType(), $type->name);
            $this->assertFalse($identifier->isDeprecated(), $type->name);

            $this->assertFalse($type->hasField(self::ID), $type->name);
            $this->assertTrue($type->hasField(self::TITLE), $type->name);
        }
    }

    public function testTheInterfaceDeclaresIdentifierExactlyLikeTheObjectTypes(): void
    {
        $interface = CsFeature::getInstance();
        $commonFields = Helper::getCommonFields();

        $this->assertFalse($interface->hasField(self::ID));
        $this->assertTrue($interface->hasField(self::TITLE));
        $this->assertSame($commonFields[self::IDENTIFIER]['type'], $interface->getField(self::IDENTIFIER)->getType());
        $this->assertFalse($interface->getField(self::IDENTIFIER)->isDeprecated());
    }

    public function testIntrospectionListsNoIdAndNothingDeprecated(): void
    {
        $schema = $this->buildSchema();
        $schema->assertValid();

        $fields = $this->introspectFields($schema, true);
        $this->assertArrayNotHasKey(self::ID, $fields);
        $this->assertArrayHasKey(self::IDENTIFIER, $fields);
        $this->assertArrayHasKey(self::TITLE, $fields);

        foreach ($fields as $name => $field) {
            $this->assertFalse($field['isDeprecated'], $name);
            $this->assertNull($field['deprecationReason'], $name);
        }
    }

    public function testAQueryResolvesIdentifierAndNameAndRejectsId(): void
    {
        $identifier = 'datahub_feature_query';
        $keyId = $this->createKeyConfig($identifier);
        $keyName = KeyConfig::getById($keyId)->getName();
        $descriptor = $this->createDescriptor($keyId);

        $schema = new Schema([
            'query' => new ObjectType([
                'name' => 'FeatureIdentifierTestQuery',
                'fields' => [
                    'feature' => [
                        'type' => CheckboxType::getInstance(),
                        'resolve' => static fn () => $descriptor,
                    ],
                ],
            ]),
            'types' => [CsFeature::getInstance()],
        ]);

        $result = GraphQL::executeQuery($schema, '{ feature { identifier name } }')->toArray();
        $this->assertArrayNotHasKey('errors', $result);
        $this->assertSame(['identifier' => $identifier, 'name' => $keyName], $result['data']['feature']);

        $rejected = GraphQL::executeQuery($schema, '{ feature { id } }')->toArray();
        $this->assertArrayHasKey('errors', $rejected);
    }

    public function testIdentifierResolvesToTheIdentifierOfTheKey(): void
    {
        $identifier = 'datahub_feature_identifier';
        $keyId = $this->createKeyConfig($identifier);
        $descriptor = $this->createDescriptor($keyId);

        $this->assertSame($identifier, $this->resolve(self::IDENTIFIER, $descriptor));
    }

    public function testIdentifierResolvesToNullForAKeyWithoutAnIdentifier(): void
    {
        $descriptor = $this->createDescriptor($this->createKeyConfig(null));

        $this->assertNull($this->resolve(self::IDENTIFIER, $descriptor));
    }

    public function testIdentifierResolvesToNullWhenTheKeyConfigDoesNotResolve(): void
    {
        $descriptor = $this->createDescriptor(self::UNRESOLVABLE_KEY_ID);

        $this->assertNull($this->resolve(self::IDENTIFIER, $descriptor));
    }

    /**
     * The csFeatureMultiValue type and the type of the qualified view, they publish the common fields too.
     *
     * @return ObjectType[]
     */
    private function addedTypes(): array
    {
        $service = $this->createServiceStub();

        return [MultiValueType::getInstance($service), new QualifiedFeature($service)];
    }

    /**
     * @return ObjectType[]
     */
    private function featureTypes(): array
    {
        return [
            CheckboxType::getInstance(),
            BooleanSelectType::getInstance(),
            DateType::getInstance(),
            StringType::getInstance('csFeatureInput', 'text'),
        ];
    }

    private function buildSchema(): Schema
    {
        $fields = [];
        foreach ($this->featureTypes() as $type) {
            $fields[$type->name] = ['type' => $type];
        }

        return new Schema([
            'query' => new ObjectType([
                'name' => 'FeatureIdentifierTestQuery',
                'fields' => $fields,
            ]),
            'types' => [CsFeature::getInstance()],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function introspectFields(Schema $schema, bool $includeDeprecated): array
    {
        $result = GraphQL::executeQuery(
            $schema,
            'query ($name: String!, $includeDeprecated: Boolean!) {
                __type(name: $name) {
                    fields(includeDeprecated: $includeDeprecated) {
                        name
                        isDeprecated
                        deprecationReason
                    }
                }
            }',
            null,
            null,
            ['name' => self::CHECKBOX_TYPE, 'includeDeprecated' => $includeDeprecated]
        )->toArray();

        $this->assertArrayNotHasKey('errors', $result);

        $fields = [];
        foreach ($result['data']['__type']['fields'] as $field) {
            $fields[$field['name']] = $field;
        }

        return $fields;
    }

    private function resolve(string $fieldName, FeatureDescriptor $descriptor): mixed
    {
        $resolve = CheckboxType::getInstance()->getField($fieldName)->resolveFn;

        return $resolve($descriptor);
    }

    private function createDescriptor(int $keyId): FeatureDescriptor
    {
        $descriptor = new FeatureDescriptor();
        $descriptor->setId($keyId);
        $descriptor->setType('checkbox');

        return $descriptor;
    }

    private function createKeyConfig(?string $identifier, ?string $title = null): int
    {
        if ($this->store === null) {
            $this->store = new StoreConfig();
            $this->store->setName('datahub-feature-identifier-' . uniqid());
            $this->store->save();
        }

        $keyConfig = new KeyConfig();
        $keyConfig->setStoreId($this->store->getId());
        $keyConfig->setName('datahub-feature-identifier-' . uniqid());
        $keyConfig->setType('checkbox');
        if ($title !== null) {
            $keyConfig->setTitle($title);
        }

        if ($identifier === null) {
            // KeyConfig::save() generates an identifier for every entity it creates, and
            // setIdentifier() takes a non-nullable string, so the one row shape this fixture is
            // about - a key an installation carries from before the backfill, with a NULL
            // identifier - is only reachable through the DAO.
            $keyConfig->getDao()->save();
        } else {
            $keyConfig->setIdentifier($identifier);
            $keyConfig->save();
        }

        $this->keyConfigs[] = $keyConfig;

        return $keyConfig->getId();
    }
}
