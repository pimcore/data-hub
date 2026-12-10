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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\AssetType;

use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Definition\UnresolvedFieldDefinition;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetTypeEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\AssetTypeFieldsEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ServiceTrait;
use Pimcore\Bundle\DataHubBundle\GraphQL\TypeInterface\Element;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;

/**
 * @internal
 */
final class AssetType extends ObjectType
{
    use ServiceTrait;

    /**
     * @var string
     */
    protected $fieldname;

    /**
     * @var array<string, mixed> the fields of the type itself, before the listeners of the fields event
     */
    private array $coreFields = [];

    /**
     * @var array<string, FieldDefinition>|null the fields as resolved for $endpointFieldsFor
     */
    private ?array $endpointFields = null;

    private ?Configuration $endpointFieldsFor = null;

    /**
     * @param array $config
     * @param array $context
     *
     * @throws \Exception
     */
    public function __construct(Service $graphQlService, $config = ['name' => 'asset'], $context = [])
    {
        $config['interfaces'] = [Element::getInstance()];
        $this->setGraphQLService($graphQlService);
        $this->build($config);
        parent::__construct($config);
    }

    /**
     * @param array $config
     *
     * @throws \Exception
     */
    public function build(&$config)
    {
        $resolver = new Resolver\AssetType();
        $resolver->setGraphQLService($this->getGraphQlService());

        $service = $this->getGraphQlService();
        $assetTree = $service->buildGeneralType('asset_tree');
        $assetMetadataItemType = $service->buildAssetType('asset_metadataitem');
        $assetEmbeddedMetaInfoItemType = $service->buildAssetType('asset_embeddedmetainfoitem');
        $elementTagType = $service->buildGeneralType('element_tag');

        $propertyType = $this->getGraphQlService()->buildGeneralType('element_property');
        $elementResolver = new Resolver\Element('asset', $this->getGraphQlService());

        $dimensionsType = new ObjectType([
            'name' => 'dimensions',
            'fields' => [
                'width' => Type::int(),
                'height' => Type::int(),
            ],
        ]);
        $focalPointsType = new ObjectType([
            'name' => 'focalPoints',
            'fields' => [
                'x' => Type::float(),
                'y' => Type::float(),
            ],
        ]);

        // see https://developer.mozilla.org/en-US/docs/Learn/HTML/Multimedia_and_embedding/Responsive_images#Resolution_switching_Same_size_different_resolutions
        $resolutionsType = Type::listOf(new ObjectType([
            'name' => 'resolutions',
            'fields' => [
                'url' => Type::string(),
                'resolution' => Type::float(),
            ],
        ]));
        $resolutionsArgumentsType = [
            'type' => Type::listOf(Type::float()),
            'description' => 'List of resolution types [2, 5, ...]',
            'defaultValue' => [2],
        ];

        $fields = [
            'creationDate' => [
                'type' => Type::string(),
                'resolve' => [$resolver, 'resolveCreationDate'],
            ],
            'id' => [
                'name' => 'id',
                'type' => Type::id(),
            ],
            'filename' => Type::string(),
            'fullpath' => [
                'type' => Type::string(),
                'args' => [
                    'thumbnail' => ['type' => Type::string()],
                    'format' => ['type' => Type::string()],
                    'deferred' => ['type' => Type::boolean(), 'defaultValue' => false],
                ],
                'resolve' => [$resolver, 'resolvePath'],
            ],
            'resolutions' => [
                'type' => $resolutionsType,
                'args' => [
                    'thumbnail' => ['type' => Type::nonNull(Type::string())],
                    'format' => ['type' => Type::string()],
                    'types' => $resolutionsArgumentsType,
                ],
                'resolve' => [$resolver, 'resolveResolutions'],
            ],
            'dimensions' => [
                'type' => $dimensionsType,
                'args' => [
                    'thumbnail' => ['type' => Type::string()],
                    'format' => ['type' => Type::string()],
                ],
                'resolve' => [$resolver, 'resolveDimensions'],
            ],
            'duration' => [
                'type' => Type::float(),
                'resolve' => [$resolver, 'resolveDuration'],
            ],
            'focalPoints' => [
                'type' => $focalPointsType,
                'resolve' => [$resolver, 'resolveFocalPoints'],
            ],
            'srcset' => [
                'type' => Type::listOf(new ObjectType([
                    'name' => 'srcset',
                    'fields' => [
                        'descriptor' => Type::string(),
                        'url' => Type::string(),
                        'resolutions' => [
                            'type' => $resolutionsType,
                            'args' => [
                                'types' => $resolutionsArgumentsType,
                            ],
                            'resolve' => [$resolver, 'resolveResolutions'],
                        ],
                    ],
                ])),
                'args' => [
                    'thumbnail' => ['type' => Type::nonNull(Type::string())],
                    'format' => ['type' => Type::string()],
                    'deferred' => ['type' => Type::boolean(), 'defaultValue' => false],
                ],
                'resolve' => [$resolver, 'resolveSrcSet'],
            ],
            'mimetype' => Type::string(),
            'modificationDate' => [
                'type' => Type::string(),
                'resolve' => [$resolver, 'resolveModificationDate'],
            ],
            'type' => Type::string(),
            'filesize' => Type::int(),
            'version' => [
                'type' => Type::int(),
                'resolve' => [$resolver, 'resolveVersion'],
            ],
            'data' => [
                'type' => Type::string(),
                'args' => [
                    'thumbnail' => ['type' => Type::string()],
                    'format' => ['type' => Type::string()],
                ],
                'resolve' => [$resolver, 'resolveData'],
            ],
            'tags' => [
                'type' => Type::listOf($elementTagType),
                'args' => [
                    'name' => ['type' => Type::string()],
                ],
                'resolve' => [$resolver, 'resolveTag'],
            ],
            'metadata' => [
                'type' => Type::listOf($assetMetadataItemType),
                'args' => [
                    'language' => ['type' => Type::string()],
                    'ignore_language' => ['type' => Type::boolean()],
                    'keys' => [
                        'type' => Type::listOf(Type::string()),
                        'description' => 'List of metadata names to include '
                            . '(if omitted, all metadata is returned).',
                    ],
                ],
                'resolve' => [$resolver, 'resolveMetadata'],
            ],
            'embeddedMetaInfo' => [
                'type' => Type::listOf($assetEmbeddedMetaInfoItemType),
                'resolve' => [$resolver, 'resolveEmbeddedMetaInfo'],
            ],
            'properties' => [
                'type' => Type::listOf($propertyType),
                'args' => [
                    'keys' => [
                        'type' => Type::listOf(Type::string()),
                        'description' => 'List of property key names to include '
                            . '(if omitted, all properties are returned).',
                    ],
                ],
                'resolve' => [$elementResolver, 'resolveProperties'],
            ],
            'parent' => [
                'type' => $assetTree,
                'resolve' => [$elementResolver, 'resolveParent'],
            ],
            'children' => [
                'type' => Type::listOf($assetTree),
                'resolve' => [$elementResolver, 'resolveChildren'],
            ],
            '_siblings' => [
                'type' => Type::listOf($assetTree),
                'resolve' => [$elementResolver, 'resolveSiblings'],
            ],
        ];

        // The fields of the endpoint are resolved by getFields() when the schema is used, not here: the type is built
        // whenever a service needs it, which can be while the container is booting and before an endpoint request
        // has set its context.
        $this->coreFields = $fields;
        $config['fields'] = $fields;
    }

    /**
     * The type is one instance per process, shared by the schemas of all endpoints, and the listeners of the
     * fields event add fields per endpoint. webonyx would resolve the fields once and keep them, so the first
     * endpoint of a long-running process would decide the fields of every later one. The fields are therefore kept
     * for the configuration of the endpoint they were resolved for and resolved again for another one.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFields(): array
    {
        $configuration = $this->currentConfiguration();

        if ($this->endpointFields === null || $this->endpointFieldsFor !== $configuration) {
            $fields = FieldDefinition::defineFieldMap(
                $this,
                $this->dispatchFieldsEvent($this->coreFields, $configuration)
            );
            foreach ($fields as $name => $field) {
                if ($field instanceof UnresolvedFieldDefinition) {
                    $fields[$name] = $field->resolve();
                }
            }

            $this->endpointFields = $fields;
            $this->endpointFieldsFor = $configuration;
        }

        return $this->endpointFields;
    }

    public function findField(string $name): ?FieldDefinition
    {
        return $this->getFields()[$name] ?? null;
    }

    public function hasField(string $name): bool
    {
        return isset($this->getFields()[$name]);
    }

    /**
     * Lets listeners add fields to the type, e.g. bundles that expose their own asset data.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function dispatchFieldsEvent(array $fields, ?Configuration $configuration): array
    {
        $event = new AssetTypeFieldsEvent($fields, $configuration, $this->getGraphQlService());
        \Pimcore::getContainer()->get('event_dispatcher')->dispatch($event, AssetTypeEvents::FIELDS);

        return $event->getFields();
    }

    /**
     * The configuration of the endpoint that is being served, null outside of an endpoint request.
     */
    private function currentConfiguration(): ?Configuration
    {
        $context = RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            ? RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            : null;
        $configuration = $context['configuration'] ?? null;

        return $configuration instanceof Configuration ? $configuration : null;
    }

    public function getFieldname(): string
    {
        return $this->fieldname;
    }

    public function setFieldname(string $fieldname): void
    {
        $this->fieldname = $fieldname;
    }
}
