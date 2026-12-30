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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL;

use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Mutation\MutationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use ReflectionClass;

class MutationTypeSwitchesTest extends Unit
{
    private const ELEMENT_ID = 987654311;

    /**
     * @var string[]
     */
    private array $registeredKeys = [];

    protected function _after(): void
    {
        foreach ($this->registeredKeys as $key) {
            RuntimeCache::set($key, null);
        }
        $this->registeredKeys = [];
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, null);
    }

    private function register(ElementInterface $element, string $elementType): void
    {
        $key = $elementType . '_' . self::ELEMENT_ID;
        RuntimeCache::set($key, $element);
        $this->registeredKeys[] = $key;
    }

    private function buildType(): MutationType
    {
        $type = (new ReflectionClass(MutationType::class))->newInstanceWithoutConstructor();
        $type->setGraphQLService(Pimcore::getContainer()->get(Service::class));
        $property = new \ReflectionProperty(MutationType::class, 'eventDispatcher');
        $property->setAccessible(true);
        $property->setValue($type, Pimcore::getContainer()->get('event_dispatcher'));
        $type->setOmitPermissionCheck(true);

        return $type;
    }

    private function configuration(array $special): Configuration
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSpecialEntities')->willReturn($special);
        $configuration->method('skipPermisssionCheck')->willReturn(true);
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, ['configuration' => $configuration]);

        return $configuration;
    }

    private function info(): ResolveInfo
    {
        return (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
    }

    private function assetResolver(string $builder, array $special, string $field): callable
    {
        $type = $this->buildType();
        $config = [];
        $type->$builder($config, ['configuration' => $this->configuration($special)]);
        $this->assertArrayHasKey($field, $config['fields']);

        return $config['fields'][$field]['resolve'];
    }

    private function assertRefused(array $result, string $message = 'Unknown id or fullpath'): void
    {
        $this->assertFalse($result['success']);
        $this->assertStringContainsString($message, $result['message']);
    }

    public function testUpdateAssetRefusesFolderWithoutFolderSwitch(): void
    {
        $folder = $this->createMock(Asset\Folder::class);
        $folder->expects($this->never())->method('save');
        $folder->expects($this->never())->method('setFilename');
        $this->register($folder, 'asset');

        $resolve = $this->assetResolver(
            'buildUpdateAssetMutation',
            ['asset' => ['update' => true], 'asset_folder' => ['update' => false]],
            'updateAsset'
        );
        $result = $resolve(null, ['id' => self::ELEMENT_ID, 'input' => ['filename' => 'renamed']], [], $this->info());
        $this->assertRefused($result);
    }

    public function testUpdateAssetUpdatesFolderWithFolderSwitch(): void
    {
        $folder = $this->createMock(Asset\Folder::class);
        $folder->expects($this->once())->method('save');
        $this->register($folder, 'asset');

        $resolve = $this->assetResolver(
            'buildUpdateAssetMutation',
            ['asset' => ['update' => true], 'asset_folder' => ['update' => true]],
            'updateAsset'
        );
        $result = $resolve(null, ['id' => self::ELEMENT_ID], [], $this->info());
        $this->assertTrue($result['success']);
    }

    public function testUpdateAssetStillUpdatesNonFolder(): void
    {
        $image = $this->createMock(Asset\Image::class);
        $image->expects($this->once())->method('save');
        $this->register($image, 'asset');

        $resolve = $this->assetResolver(
            'buildUpdateAssetMutation',
            ['asset' => ['update' => true], 'asset_folder' => ['update' => false]],
            'updateAsset'
        );
        $result = $resolve(null, ['id' => self::ELEMENT_ID], [], $this->info());
        $this->assertTrue($result['success']);
    }

    public function testCreateAssetRefusesFolderTypeWithoutFolderSwitch(): void
    {
        $parent = $this->createMock(Asset\Folder::class);
        $parent->method('getId')->willReturn(self::ELEMENT_ID);
        $this->register($parent, 'asset');

        $resolve = $this->assetResolver(
            'buildCreateAssetMutation',
            ['asset' => ['create' => true], 'asset_folder' => ['create' => false]],
            'createAsset'
        );
        foreach (['fOLDER', 'folder', 'Folder'] as $type) {
            $result = $resolve(
                null,
                ['parentId' => self::ELEMENT_ID, 'filename' => 'made', 'type' => $type],
                [],
                $this->info()
            );
            $this->assertFalse($result['success'], $type);
        }
    }

    public function testCreateAssetRefusesUnknownTypesWithoutException(): void
    {
        $parent = $this->createMock(Asset\Folder::class);
        $parent->method('getId')->willReturn(self::ELEMENT_ID);
        $this->register($parent, 'asset');

        $resolve = $this->assetResolver(
            'buildCreateAssetMutation',
            ['asset' => ['create' => true], 'asset_folder' => ['create' => true]],
            'createAsset'
        );
        foreach (['Service', 'Dao', 'foo'] as $type) {
            $result = $resolve(
                null,
                ['parentId' => self::ELEMENT_ID, 'filename' => 'made', 'type' => $type],
                [],
                $this->info()
            );
            $this->assertFalse($result['success'], $type);
        }
    }

    public function testDocumentFieldsRegisteredPerSwitch(): void
    {
        $type = $this->buildType();

        $config = [];
        $context = ['configuration' => $this->configuration(['document' => ['update' => true, 'create' => false]])];
        $type->buildUpdateDocumentMutation($config, $context, 'create', 'page');
        $type->buildUpdateDocumentMutation($config, $context, 'update', 'page');
        $this->assertArrayHasKey('updateDocumentPage', $config['fields']);
        $this->assertArrayNotHasKey('createDocumentPage', $config['fields']);

        $config = [];
        $context = ['configuration' => $this->configuration(['document' => ['update' => false, 'create' => true]])];
        $type->buildUpdateDocumentMutation($config, $context, 'create', 'page');
        $type->buildUpdateDocumentMutation($config, $context, 'update', 'page');
        $this->assertArrayHasKey('createDocumentPage', $config['fields']);
        $this->assertArrayNotHasKey('updateDocumentPage', $config['fields']);
    }

    private function documentResolver(string $documentType): callable
    {
        $type = $this->buildType();
        $config = [];
        $context = ['configuration' => $this->configuration(['document' => ['update' => true]])];
        $type->buildUpdateDocumentMutation($config, $context, 'update', $documentType);

        return $config['fields']['updateDocument' . ucfirst($documentType)]['resolve'];
    }

    public function testUpdateDocumentPageRefusesOtherDocumentTypes(): void
    {
        $resolve = $this->documentResolver('page');
        foreach ([Document\Folder::class, Document\Snippet::class, Document\Email::class] as $className) {
            $element = $this->createMock($className);
            $element->expects($this->never())->method('save');
            $this->register($element, 'document');
            $result = $resolve(null, ['id' => self::ELEMENT_ID, 'published' => false], [], $this->info());
            $this->assertRefused($result);
        }
    }

    public function testUpdateDocumentPageStillUpdatesPage(): void
    {
        $page = $this->createMock(Document\Page::class);
        $page->expects($this->once())->method('save');
        $this->register($page, 'document');
        $result = $this->documentResolver('page')(null, ['id' => self::ELEMENT_ID], [], $this->info());
        $this->assertTrue($result['success']);
    }
}
