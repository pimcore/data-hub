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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\DocumentElementInputProcessor;

use ArrayObject;
use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementInputProcessor\Image;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Asset;
use Pimcore\Model\Document;
use Pimcore\Model\Document\Editable\Loader\EditableLoaderInterface;
use Pimcore\Tests\Support\Util\TestHelper;
use ReflectionClass;

/**
 * An image editable input whose asset is no image, does not exist or may not be read is refused with one message,
 * instead of clearing the editable and answering success.
 */
class ImageInputTest extends Unit
{
    private const CONFIG_NAME = 'imageinputtest';

    private const EDITABLE = 'teaserImage';

    private Asset\Image $readable;

    private Asset\Image $forbidden;

    private Asset\Text $text;

    /** @var array<string, array{0: bool, 1: mixed}> */
    private array $savedCache = [];

    private function cacheKeys(): array
    {
        return [
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset',
        ];
    }

    protected function _before(): void
    {
        foreach ($this->cacheKeys() as $key) {
            $registered = RuntimeCache::isRegistered($key);
            $this->savedCache[$key] = [$registered, $registered ? RuntimeCache::get($key) : null];
        }

        $this->readable = TestHelper::createImageAsset('datahub-doc-image-input-');
        $this->forbidden = TestHelper::createImageAsset('datahub-doc-image-input-');

        $this->text = new Asset\Text();
        $this->text->setFilename('datahub-doc-image-input-' . uniqid() . '.txt');
        $this->text->setParent(Asset::getById(1));
        $this->text->setData('not an image');
        $this->text->save();

        $configuration = $this->createMock(Configuration::class);
        $configuration->method('skipPermisssionCheck')->willReturn(false);
        $configuration->method('getName')->willReturn(self::CONFIG_NAME);
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, ['configuration' => $configuration]);

        $row = ['cid' => $this->readable->getId(), 'cpath' => $this->readable->getRealFullPath(),
            'create' => 0, 'read' => 1, 'update' => 0, 'delete' => 0, ];
        RuntimeCache::set(
            'datahub_workspace_permissions_' . self::CONFIG_NAME . '_asset',
            [$this->readable->getId() => $row]
        );
    }

    protected function _after(): void
    {
        foreach ([$this->readable, $this->forbidden, $this->text] as $asset) {
            $asset->delete();
        }
        foreach ($this->savedCache as $key => [$registered, $value]) {
            if ($registered) {
                RuntimeCache::set($key, $value);
            } else {
                RuntimeCache::getInstance()->offsetUnset($key);
            }
        }
    }

    private function info(): ResolveInfo
    {
        $info = (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
        $info->fieldNodes = new ArrayObject();

        return $info;
    }

    private function processor(): Image
    {
        $loader = $this->createMock(EditableLoaderInterface::class);
        $loader->method('build')->willReturnCallback(static fn () => new Document\Editable\Image());

        return new Image($loader, Pimcore::getContainer()->get(Service::class));
    }

    private function process(Document\Page $page, ?int $id): void
    {
        $this->processor()->process(
            $page,
            ['_editableName' => self::EDITABLE, '_editableType' => 'image', 'id' => $id],
            [],
            [],
            $this->info()
        );
    }

    private function page(): Document\Page
    {
        $page = new Document\Page();
        $image = new Document\Editable\Image();
        $image->setName(self::EDITABLE);
        $image->setDataFromEditmode(['id' => $this->readable->getId()]);
        $page->setEditable($image);

        return $page;
    }

    private function storedId(Document\Page $page): ?int
    {
        return $page->getEditable(self::EDITABLE)?->getData()['id'] ?? null;
    }

    public function testAReadableImageIsStored(): void
    {
        $page = new Document\Page();

        $this->process($page, $this->readable->getId());

        $this->assertSame($this->readable->getId(), $this->storedId($page));
    }

    public function testNullClearsTheImage(): void
    {
        $page = $this->page();

        $this->process($page, null);

        $this->assertNull($this->storedId($page));
    }

    /**
     * @dataProvider refusedIds
     */
    public function testAnAssetThatCannotBeUsedIsRefusedWithOneMessageAndTheEditableKept(string $case): void
    {
        $page = $this->page();
        $ids = [
            'unknown' => 999999999,
            'text' => $this->text->getId(),
            'forbidden' => $this->forbidden->getId(),
        ];
        $id = $ids[$case];

        try {
            $this->process($page, $id);
            $this->fail('The id of ' . $case . ' was accepted.');
        } catch (ClientSafeException $exception) {
            $this->assertSame(
                sprintf('Image asset with id %d not found. Nothing was saved.', $id),
                $exception->getMessage()
            );
        }

        $this->assertSame($this->readable->getId(), $this->storedId($page));
    }

    public static function refusedIds(): array
    {
        return [
            'an id that does not exist' => ['unknown'],
            'an asset that is no image' => ['text'],
            'an image the endpoint may not read' => ['forbidden'],
        ];
    }
}
