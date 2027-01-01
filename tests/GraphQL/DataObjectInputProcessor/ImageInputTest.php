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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\DataObjectInputProcessor;

use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore\Bundle\DataHubBundle\GraphQL\DataObjectInputProcessor\Image;
use Pimcore\Bundle\DataHubBundle\GraphQL\DataObjectInputProcessor\ImageGallery;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Model\Asset;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\DataObject\Data\Hotspotimage;
use Pimcore\Model\DataObject\Data\ImageGallery as ImageGalleryData;
use Pimcore\Tests\Support\Util\TestHelper;
use ReflectionClass;

/**
 * An image input whose id is no image asset is refused before the field is touched: storing it as no image would
 * remove the image the object holds and still answer success.
 */
class ImageInputTest extends Unit
{
    private const NODE_IMAGE = ['attributes' => ['attribute' => 'mainImage']];

    private const NODE_GALLERY = ['attributes' => ['attribute' => 'gallery']];

    private const UNKNOWN_ID = 999999999;

    private Asset\Image $first;

    private Asset\Image $second;

    private Asset\Text $text;

    protected function _before(): void
    {
        $this->first = TestHelper::createImageAsset('datahub-image-input-');
        $this->second = TestHelper::createImageAsset('datahub-image-input-');

        $this->text = new Asset\Text();
        $this->text->setFilename('datahub-image-input-' . uniqid() . '.txt');
        $this->text->setParent(Asset::getById(1));
        $this->text->setData('not an image');
        $this->text->save();
    }

    protected function _after(): void
    {
        foreach ([$this->first, $this->second, $this->text] as $asset) {
            $asset->delete();
        }
    }

    private function info(): ResolveInfo
    {
        return (new ReflectionClass(ResolveInfo::class))->newInstanceWithoutConstructor();
    }

    private function object(?Asset\Image $image, ?ImageGalleryData $gallery = null): Concrete
    {
        return new class($image, $gallery) extends Concrete {
            public function __construct(private ?Asset\Image $mainImage, private mixed $gallery)
            {
            }

            public function getMainImage(): ?Asset\Image
            {
                return $this->mainImage;
            }

            public function setMainImage(?Asset\Image $image): static
            {
                $this->mainImage = $image;

                return $this;
            }

            public function getGallery(): mixed
            {
                return $this->gallery;
            }

            public function setGallery(mixed $gallery): static
            {
                $this->gallery = $gallery;

                return $this;
            }
        };
    }

    private function gallery(Asset\Image ...$images): ImageGalleryData
    {
        return new ImageGalleryData(array_map(static fn (Asset\Image $image) => new Hotspotimage($image), $images));
    }

    /**
     * @return int[]
     */
    private function galleryIds(Concrete $object): array
    {
        $items = $object->getGallery()->getItems();

        return array_map(static fn (Hotspotimage $item) => $item->getImage()?->getId(), $items);
    }

    private function processImage(Concrete $object, array $input): void
    {
        (new Image(self::NODE_IMAGE))->process($object, $input, [], [], $this->info());
    }

    private function processGallery(Concrete $object, mixed $input): void
    {
        (new ImageGallery(self::NODE_GALLERY))->process($object, $input, [], [], $this->info());
    }

    public function testAnImageIdIsStored(): void
    {
        $object = $this->object($this->first);

        $this->processImage($object, ['id' => $this->second->getId()]);

        $this->assertSame($this->second->getId(), $object->getMainImage()->getId());
    }

    public function testNullClearsTheImage(): void
    {
        $object = $this->object($this->first);

        $this->processImage($object, ['id' => null]);

        $this->assertNull($object->getMainImage());
    }

    /**
     * @dataProvider unresolvedIds
     */
    public function testAnIdThatIsNoImageIsRefusedAndTheImageKept(string $case): void
    {
        $object = $this->object($this->first);

        try {
            $this->processImage($object, ['id' => $this->idFor($case)]);
            $this->fail('The id of ' . $case . ' was accepted.');
        } catch (ClientSafeException $exception) {
            $this->assertStringContainsString('not found', $exception->getMessage());
        }

        $this->assertSame($this->first->getId(), $object->getMainImage()?->getId());
    }

    /**
     * @dataProvider unresolvedIds
     */
    public function testAGalleryEntryThatIsNoImageIsRefusedAndTheGalleryKept(string $case): void
    {
        foreach ([true, false] as $replace) {
            $object = $this->object(null, $this->gallery($this->first, $this->second));

            try {
                $this->processGallery($object, [
                    'replace' => $replace,
                    'images' => [['id' => $this->first->getId()], ['id' => $this->idFor($case)]],
                ]);
                $this->fail('The id of ' . $case . ' was accepted.');
            } catch (ClientSafeException $exception) {
                $this->assertStringContainsString('not found', $exception->getMessage());
            }

            $this->assertSame([$this->first->getId(), $this->second->getId()], $this->galleryIds($object));
        }
    }

    public function testAGalleryIsReplacedAndAppended(): void
    {
        $replaced = $this->object(null, $this->gallery($this->first));
        $this->processGallery($replaced, ['replace' => true, 'images' => [['id' => $this->second->getId()]]]);
        $this->assertSame([$this->second->getId()], $this->galleryIds($replaced));

        $appended = $this->object(null, $this->gallery($this->first));
        $this->processGallery($appended, ['images' => [['id' => $this->second->getId()]]]);
        $this->assertSame([$this->first->getId(), $this->second->getId()], $this->galleryIds($appended));
    }

    public function testNullClearsTheGallery(): void
    {
        $object = $this->object(null, $this->gallery($this->first));

        $this->processGallery($object, null);

        $this->assertSame([], $object->getGallery());
    }

    public static function unresolvedIds(): array
    {
        return [
            'an id that does not exist' => ['unknown'],
            'an asset that is no image' => ['text'],
        ];
    }

    private function idFor(string $case): int
    {
        return $case === 'text' ? $this->text->getId() : self::UNKNOWN_ID;
    }
}
