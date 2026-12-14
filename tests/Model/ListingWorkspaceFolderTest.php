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

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\AssetListing;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Loader\ImplementationLoader\ClassMapLoader;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Factory;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Asset and data object listings must apply a workspace to its folder and what is below it, not
 * to every path that starts with the same characters.
 *
 * This is a Model test because that suite runs the bundle installer, which creates the workspace
 * tables, and because the condition has to be evaluated by the database.
 */
class ListingWorkspaceFolderTest extends Unit
{
    private const ASSET = 'asset';

    private const OBJECT = 'object';

    private const WORKSPACES_TABLE = 'plugin_datahub_workspaces_';

    private const CONFIGURATION = 'configuration';

    /**
     * Folders below the test root, parents first.
     */
    private const FOLDERS = [
        'shop', 'shop/inside', 'shop-internal', 'shop-internal/other', 'tree', 'tree/b', 'tree/bc',
        'tree/bc/inside', 'deny', 'deny/b', 'deny/b/hidden', 'deny/bc', 'deny/bc/allowed',
    ];

    /**
     * Workspaces below the test root and whether they grant read.
     */
    private const WORKSPACES = ['shop' => 1, 'tree/bc' => 1, 'deny' => 1, 'deny/b' => 0];

    private const READABLE = [
        'deny', 'deny/bc', 'deny/bc/allowed', 'shop', 'shop/inside', 'tree', 'tree/bc', 'tree/bc/inside',
    ];

    /**
     * @var ElementInterface[] keyed by the path below the test root
     */
    private array $elements = [];

    private string $configName;

    private string $rootName;

    protected function _before(): void
    {
        // no underscore in the names: they are compared with the paths the resolvers return
        $this->rootName = 'datahub-listing-folders-' . bin2hex(random_bytes(4));
        $this->configName = $this->rootName;
    }

    protected function _after(): void
    {
        foreach ([self::ASSET, self::OBJECT] as $elementType) {
            Db::get()->delete(self::WORKSPACES_TABLE . $elementType, [self::CONFIGURATION => $this->configName]);
        }
        if (isset($this->elements[''])) {
            $this->elements['']->delete();
        }
        $this->elements = [];
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, null);
    }

    public static function elementTypes(): array
    {
        return [self::ASSET => [self::ASSET], self::OBJECT => [self::OBJECT]];
    }

    /**
     * @dataProvider elementTypes
     */
    public function testWorkspacesEndAtFolderBoundaries(string $elementType): void
    {
        $this->createFolders($elementType);
        $this->saveWorkspaces($elementType, self::WORKSPACES);

        [$totalCount, $paths] = $this->listFolders($elementType);

        $this->assertSame(self::READABLE, $paths);
        $this->assertSame(count(self::READABLE), $totalCount);
    }

    /**
     * @dataProvider elementTypes
     */
    public function testRootWorkspaceCoversEverything(string $elementType): void
    {
        $this->createFolders($elementType);
        $this->saveRows($elementType, [['/', 1]]);

        [$totalCount, $paths] = $this->listFolders($elementType);

        $expected = self::FOLDERS;
        sort($expected);
        $this->assertSame($expected, $paths);
        $this->assertSame(count($expected), $totalCount);
    }

    /**
     * @dataProvider elementTypes
     */
    public function testRootFolderIsListedAboveAWorkspace(string $elementType): void
    {
        $this->createFolders($elementType);
        $this->saveWorkspaces($elementType, ['shop' => 1]);

        [$totalCount] = $this->listFolders($elementType, [1]);

        $this->assertSame(1, $totalCount);
    }

    /**
     * @dataProvider elementTypes
     */
    public function testNothingIsListedWithoutWorkspaces(string $elementType): void
    {
        $this->createFolders($elementType);

        [$totalCount, $paths] = $this->listFolders($elementType);

        $this->assertSame([], $paths);
        $this->assertSame(0, $totalCount);
    }

    private function createFolders(string $elementType): void
    {
        $this->elements[''] = $this->createFolder($elementType, $this->rootName, 1);
        foreach (self::FOLDERS as $path) {
            $slash = strrpos($path, '/');
            $parent = $slash === false ? '' : substr($path, 0, $slash);
            $name = $slash === false ? $path : substr($path, $slash + 1);
            $this->elements[$path] = $this->createFolder($elementType, $name, $this->elements[$parent]->getId());
        }
    }

    private function createFolder(string $elementType, string $name, int $parentId): ElementInterface
    {
        $folder = $elementType === self::ASSET ? new Asset\Folder() : new DataObject\Folder();
        $folder->setParentId($parentId);
        $elementType === self::ASSET ? $folder->setFilename($name) : $folder->setKey($name);
        $folder->save();

        return $folder;
    }

    /**
     * @param array<string, int> $workspaces path below the test root and read
     */
    private function saveWorkspaces(string $elementType, array $workspaces): void
    {
        $rows = [];
        foreach ($workspaces as $path => $read) {
            $rows[] = [$this->elements[$path]->getRealFullPath(), $read, $this->elements[$path]->getId()];
        }
        $this->saveRows($elementType, $rows);
    }

    /**
     * @param array<array{0: string, 1: int, 2?: int}> $rows cpath, read and cid
     */
    private function saveRows(string $elementType, array $rows): void
    {
        foreach ($rows as $row) {
            Db::get()->insert(self::WORKSPACES_TABLE . $elementType, [
                'cid' => $row[2] ?? 1,
                'cpath' => $row[0],
                self::CONFIGURATION => $this->configName,
                '`read`' => $row[1],
            ]);
        }
    }

    /**
     * Runs the listing resolver, limited to the given ids (all test folders by default).
     *
     * @param int[]|null $ids
     *
     * @return array{0: int, 1: string[]} totalCount and the returned paths below the test root
     */
    private function listFolders(string $elementType, ?array $ids = null): array
    {
        $ids ??= array_map(
            fn (string $path): int => $this->elements[$path]->getId(),
            self::FOLDERS
        );
        $context = [self::CONFIGURATION => new Configuration('graphql', null, $this->configName)];
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $context);

        $connection = $elementType === self::ASSET
            ? $this->assetResolver()->resolveListing(null, ['ids' => $ids], $context)
            : $this->objectResolver()->resolveListing(null, ['ids' => $ids], $context);

        if ($elementType === self::ASSET) {
            $totalCount = $connection['totalCount'];
            $elements = array_column($connection['edges'], 'node');
        } else {
            $totalCount = $connection['totalCount']();
            $elements = $connection['edges']();
        }

        $prefix = '/' . $this->rootName . '/';
        $paths = array_map(
            static fn (ElementInterface $element): string => str_replace($prefix, '', $element->getRealFullPath()),
            $elements
        );
        sort($paths);

        return [$totalCount, $paths];
    }

    private function assetResolver(): AssetListing
    {
        return new AssetListing($this->graphQlService(), new EventDispatcher());
    }

    private function objectResolver(): QueryType
    {
        $class = new ClassDefinition();
        $class->setName('Folder');

        $resolver = new QueryType(new EventDispatcher(), $class);
        $resolver->setGraphQLService($this->graphQlService());

        return $resolver;
    }

    private function graphQlService(): Service
    {
        // folders have no listing class of their own, so the resolver gets the generic object listing
        $factory = new Factory([new ClassMapLoader([
            Asset\Listing::class => Asset\Listing::class,
            'Pimcore\\Model\\DataObject\\Folder\\Listing' => DataObject\Listing::class,
        ])]);

        // the service is final and only its model factory is used here
        $service = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Service::class, 'modelFactory'))->setValue($service, $factory);

        return $service;
    }
}
