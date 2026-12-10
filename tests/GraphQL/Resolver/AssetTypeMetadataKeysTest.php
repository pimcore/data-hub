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
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetMetadataEvents;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\AssetType as AssetTypeResolver;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\Model\Asset;
use Pimcore\Tests\Support\Util\TestHelper;

/**
 * The `keys` argument of an asset's `metadata` field.
 */
class AssetTypeMetadataKeysTest extends Unit
{
    private const LICENSE = 'Pexels License';

    private AssetTypeResolver $resolver;

    private Asset\Image $image;

    private bool $hadContext = false;

    private mixed $backupContext = null;

    protected function setUp(): void
    {
        $this->resolver = new AssetTypeResolver();

        if (RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)) {
            $this->hadContext = true;
            $this->backupContext = RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        }
        $this->useConfigurationWithoutPermissionCheck();

        $this->image = TestHelper::createImageAsset('datahub-metadata-keys-');
        $this->image->addMetadata('author', 'input', 'Mike', '');
        $this->image->addMetadata('license', 'input', self::LICENSE, '');
        $this->image->addMetadata('title', 'input', 'Title', '');
        $this->image->addMetadata('title', 'input', 'Titel', 'de');
        $this->image->save();
    }

    protected function tearDown(): void
    {
        if ($this->hadContext) {
            RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->backupContext);
        } elseif (RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)) {
            RuntimeCache::getInstance()->offsetUnset(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        }

        $this->image->delete();
    }

    public function testWithoutKeysAllMetadataIsReturned(): void
    {
        $this->assertSame(
            ['author' => 'Mike', 'license' => self::LICENSE, 'title' => 'Titel'],
            $this->namesToData($this->resolve(['language' => 'de']))
        );
    }

    public function testKeysLimitTheMetadataToTheGivenNames(): void
    {
        $this->assertSame(
            ['license' => self::LICENSE, 'title' => 'Titel'],
            $this->namesToData($this->resolve(['language' => 'de', 'keys' => ['title', 'license']]))
        );
    }

    public function testKeysApplyWhenTheLanguageIsIgnored(): void
    {
        $result = $this->resolve(['ignore_language' => true, 'keys' => ['title']]);

        $this->assertSame(['title', 'title'], array_column($result, 'name'));
        $this->assertEqualsCanonicalizing(['', 'de'], array_column($result, 'language'));
    }

    public function testKeysThatMatchNothingReturnAnEmptyList(): void
    {
        $this->assertSame([], $this->resolve(['language' => 'de', 'keys' => ['unknown']]));
        $this->assertSame([], $this->resolve(['language' => 'de', 'keys' => []]));
        $this->assertSame([], $this->resolve(['ignore_language' => true, 'keys' => []]));
    }

    public function testAnAssetWithoutMetadataReturnsNullWithoutKeysAndAnEmptyListWithKeys(): void
    {
        $asset = TestHelper::createImageAsset('datahub-metadata-keys-empty-');

        try {
            $this->assertNull($this->resolver->resolveMetadata(new ElementDescriptor($asset), []));
            $this->assertSame(
                [],
                $this->resolver->resolveMetadata(new ElementDescriptor($asset), ['keys' => ['author']])
            );
        } finally {
            $asset->delete();
        }
    }

    public function testKeysFilterTheMetadataAfterThePreResolveEvent(): void
    {
        $eventDispatcher = Pimcore::getContainer()->get('event_dispatcher');
        $listener = static function (AssetEvent $event): void {
            $metadata = $event->getArgument('metadata');
            $metadata[] = ['name' => 'computed', 'language' => '', 'type' => 'input', 'data' => 'from listener'];
            foreach ($metadata as &$item) {
                if ($item['name'] === 'author') {
                    $item['name'] = 'creator';
                }
            }
            unset($item);
            $event->setArgument('metadata', $metadata);
        };
        $eventDispatcher->addListener(AssetMetadataEvents::PRE_RESOLVE, $listener);

        try {
            $this->assertSame(
                ['computed' => 'from listener', 'creator' => 'Mike'],
                $this->namesToData($this->resolve(['language' => 'de', 'keys' => ['computed', 'creator', 'author']]))
            );
        } finally {
            $eventDispatcher->removeListener(AssetMetadataEvents::PRE_RESOLVE, $listener);
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    private function resolve(array $args): ?array
    {
        return $this->resolver->resolveMetadata(new ElementDescriptor($this->image), $args);
    }

    /**
     * @param array<int, array<string, mixed>>|null $metadata
     *
     * @return array<string, mixed>
     */
    private function namesToData(?array $metadata): array
    {
        $result = array_column($metadata ?? [], 'data', 'name');
        ksort($result);

        return $result;
    }

    private function useConfigurationWithoutPermissionCheck(): void
    {
        $configuration = new Configuration('graphql', '/1', 'datahub-metadata-keys-test');
        $configuration->setConfiguration([
            'security' => ['skipPermissionCheck' => true],
        ]);

        RuntimeCache::set(
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            ['clientname' => 'datahub-metadata-keys-test', 'configuration' => $configuration]
        );
    }
}
