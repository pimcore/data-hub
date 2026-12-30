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

use ArrayObject;
use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\Element;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;

class ElementKindRestrictionTest extends Unit
{
    private bool $hadContext = false;

    private mixed $savedContext = null;

    /** @var ElementInterface[] */
    private array $created = [];

    protected function _before(): void
    {
        $this->hadContext = RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        $this->savedContext = $this->hadContext ? RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY) : null;
        $this->created = [];
    }

    protected function _after(): void
    {
        foreach (array_reverse($this->created) as $element) {
            $element->delete();
        }
        if ($this->hadContext) {
            RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->savedContext);
        } else {
            RuntimeCache::getInstance()->offsetUnset(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        }
    }

    private function useConfiguration(array $read): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('skipPermisssionCheck')->willReturn(true);
        $configuration->method('getName')->willReturn('kindrestrict');
        $configuration->method('getSpecialEntities')->willReturn(array_map(
            static fn (bool $enabled): array => ['read' => $enabled],
            $read
        ));
        $configuration->method('getConfiguration')->willReturn(['schema' => ['queryEntities' => []]]);
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, ['configuration' => $configuration]);
    }

    private function service(): Service
    {
        return Pimcore::getContainer()->get(Service::class);
    }

    private function info(): ResolveInfo
    {
        $info = (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
        $info->fieldNodes = new ArrayObject();

        return $info;
    }

    private function page(): Document\Page
    {
        $page = new Document\Page();
        $page->setKey('kind-page-' . uniqid());
        $page->setParentId(1);
        $page->setPublished(true);
        $page->save();
        $this->created[] = $page;

        return $page;
    }

    private function textAsset(): Asset\Text
    {
        $asset = new Asset\Text();
        $asset->setFilename('kind-' . uniqid() . '.txt');
        $asset->setParentId(1);
        $asset->setData('content');
        $asset->save();
        $this->created[] = $asset;

        return $asset;
    }


    private function extract(string $type, ElementInterface $element): mixed
    {
        $service = $this->service();
        // the schema build normally initialises the union type map
        $service->buildGeneralType($type . '_tree')->getTypes();
        $resolver = new Element($type, $service);
        $method = (new ReflectionClass(Element::class))->getMethod('extractSingleElement');

        return $method->invoke($resolver, $element, [], [], $this->info());
    }

    private function folderGetter(string $type, int $id): mixed
    {
        $this->useConfiguration(['asset' => false, 'asset_listing' => false, 'document' => false]);
        $resolver = new QueryType(new EventDispatcher(), null, null, true);
        $resolver->setGraphQLService($this->service());

        return $resolver->resolveFolderGetter(null, ['id' => $id], [], $this->info(), $type);
    }

    public function testDocumentFolderGetterRejectsPage(): void
    {
        $this->assertNull($this->folderGetter('document', $this->page()->getId()));
    }

    public function testAssetFolderGetterRejectsFile(): void
    {
        $this->assertNull($this->folderGetter('asset', $this->textAsset()->getId()));
    }


    public function testDocumentFolderGetterStillReturnsFolder(): void
    {
        $folder = new Document\Folder();
        $folder->setKey('kind-docfolder-' . uniqid());
        $folder->setParentId(1);
        $folder->save();
        $this->created[] = $folder;

        $this->assertIsArray($this->folderGetter('document', $folder->getId()));
    }

    public function testAssetFolderGetterStillReturnsFolder(): void
    {
        $folder = new Asset\Folder();
        $folder->setFilename('kind-assetfolder-' . uniqid());
        $folder->setParentId(1);
        $folder->save();
        $this->created[] = $folder;

        $this->assertIsArray($this->folderGetter('asset', $folder->getId()));
    }

    public function testTreeFieldsOmitAssetWhenReadDisabled(): void
    {
        $this->useConfiguration(['asset' => false, 'asset_listing' => false, 'document' => false]);

        $this->assertNull($this->extract('asset', $this->textAsset()));
    }

    public function testTreeFieldsOmitPageWhenReadDisabled(): void
    {
        $this->useConfiguration(['asset' => false, 'asset_listing' => false, 'document' => false]);

        $this->assertNull($this->extract('document', $this->page()));
    }

    public function testTreeFieldsKeepFolderWhenReadDisabled(): void
    {
        // on this line a document folder in a tree field also needs the Document Folder read setting
        $this->useConfiguration([
            'asset' => false,
            'asset_listing' => false,
            'document' => false,
            'document_folder' => true,
        ]);
        $folder = new Document\Folder();
        $folder->setKey('kind-treefolder-' . uniqid());
        $folder->setParentId(1);
        $folder->save();
        $this->created[] = $folder;

        $this->assertNotNull($this->extract('document', $folder));
    }

    public function testTreeFieldsKeepAssetWhenAssetListingReadEnabled(): void
    {
        $this->useConfiguration(['asset' => false, 'asset_listing' => true, 'document' => false]);

        $this->assertNotNull($this->extract('asset', $this->textAsset()));
    }

    public function testTreeFieldsKeepPageWhenDocumentReadEnabled(): void
    {
        $this->useConfiguration(['asset' => false, 'asset_listing' => false, 'document' => true]);

        $this->assertNotNull($this->extract('document', $this->page()));
    }
}
