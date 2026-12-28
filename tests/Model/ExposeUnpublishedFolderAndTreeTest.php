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

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassTypeDefinitions;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\Element as ElementResolver;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;

/**
 * The `exposeUnpublished` security setting on the dedicated folder getters and on the element
 * fields that reach another element: `parent`, `children` and `siblings`.
 *
 * The single getters the root query binds and the object listing are in
 * {@see ExposeUnpublishedResolverTest}; the fixture both share is in
 * {@see ExposeUnpublishedTestCase}.
 */
class ExposeUnpublishedFolderAndTreeTest extends ExposeUnpublishedTestCase
{
    public function testUnpublishedDocumentFolderGetterResolvesToNullWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->folderGetter('document', $folder, $configuration));
    }

    public function testUnpublishedDocumentFolderGetterIsReturnedWhileTheSettingIsOn(): void
    {
        $folder = $this->documentFolder(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame($folder->getId(), $this->folderGetter('document', $folder, $configuration)['id'] ?? null);
    }

    public function testPublishedDocumentFolderGetterIsReturnedWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame($folder->getId(), $this->folderGetter('document', $folder, $configuration)['id'] ?? null);
    }

    /**
     * Neither folder getter restricts the type of the element it resolves, so an unpublished element
     * reached through one is gated like the same element reached through its own getter.
     */
    public function testObjectFolderGetterResolvesToNullForAnUnpublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->folderGetter('object', $object, $configuration));
    }

    public function testObjectFolderGetterReturnsAnUnpublishedObjectWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $configuration)['id'] ?? null
        );
    }

    public function testObjectFolderGetterReturnsAPublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $configuration)['id'] ?? null
        );
    }

    /**
     * Object folders and asset folders have no published state, so the setting may not reach them.
     *
     * @dataProvider unpublishableFolderTypes
     */
    public function testFolderGetterOfATypeWithoutAPublishedStateIsUnaffected(string $elementType, bool $expose): void
    {
        $folder = $elementType === 'object' ? $this->objectFolder() : $this->assetFolder();
        $configuration = $this->useConfiguration($expose);

        $this->assertSame(
            $folder->getId(),
            $this->folderGetter($elementType, $folder, $configuration)['id'] ?? null
        );
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function unpublishableFolderTypes(): array
    {
        return [
            'object folder, setting off' => ['object', false],
            'object folder, setting on' => ['object', true],
            'asset folder, setting off' => ['asset', false],
            'asset folder, setting on' => ['asset', true],
        ];
    }

    public function testDocumentFolderGetterByFullpathResolvesToNullForAnUnpublishedFolderWhileTheSettingIsOff(): void
    {
        $folder = $this->documentFolder(false);

        $this->assertNull($this->folderGetter('document', $folder, $this->useConfiguration(false), true));
    }

    public function testDocumentFolderGetterByFullpathReturnsAnUnpublishedFolderWhileTheSettingIsOn(): void
    {
        $folder = $this->documentFolder(false);

        $this->assertSame(
            $folder->getId(),
            $this->folderGetter('document', $folder, $this->useConfiguration(true), true)['id'] ?? null
        );
    }

    public function testObjectFolderGetterByFullpathResolvesToNullForAnUnpublishedObjectWhileTheSettingIsOff(): void
    {
        $object = $this->object(false);

        $this->assertNull($this->folderGetter('object', $object, $this->useConfiguration(false), true));
    }

    public function testObjectFolderGetterByFullpathReturnsAnUnpublishedObjectWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);

        $this->assertSame(
            $object->getId(),
            $this->folderGetter('object', $object, $this->useConfiguration(true), true)['id'] ?? null
        );
    }

    public function testParentResolvesToNullForAnUnpublishedParentWhileTheSettingIsOff(): void
    {
        $parent = $this->document(false);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->parentOf($child, $configuration));
    }

    public function testParentReturnsAnUnpublishedParentWhileTheSettingIsOn(): void
    {
        $parent = $this->document(false);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(true);

        $this->assertSame($parent->getId(), $this->parentOf($child, $configuration)['id'] ?? null);
    }

    public function testParentReturnsAPublishedParentWhileTheSettingIsOff(): void
    {
        $parent = $this->document(true);
        $child = $this->document(true, $parent->getId());
        $configuration = $this->useConfiguration(false);

        $this->assertSame($parent->getId(), $this->parentOf($child, $configuration)['id'] ?? null);
    }

    public function testParentResolvesToNullForAnUnpublishedObjectParentWhileTheSettingIsOff(): void
    {
        $parent = $this->object(false);
        $child = $this->object(true, $parent->getId());

        $this->assertNull($this->parentOf($child, $this->useConfiguration(false)));
    }

    public function testParentReturnsAnUnpublishedObjectParentWhileTheSettingIsOn(): void
    {
        $parent = $this->object(false);
        $child = $this->object(true, $parent->getId());

        $this->assertSame($parent->getId(), $this->parentOf($child, $this->useConfiguration(true))['id'] ?? null);
    }

    /**
     * The control for the two cases above: an object parent is answered for at all, so the null they
     * expect with the setting off is this gate and not the object tree union leaving the type out.
     */
    public function testParentReturnsAPublishedObjectParentWhileTheSettingIsOff(): void
    {
        $parent = $this->object(true);
        $child = $this->object(true, $parent->getId());

        $this->assertSame($parent->getId(), $this->parentOf($child, $this->useConfiguration(false))['id'] ?? null);
    }

    /**
     * The setting reaches `parent` only: core's getChildren() and getSiblings() leave unpublished
     * elements out on their own, and have to keep doing so with the setting in either position.
     *
     * @dataProvider settingPositions
     */
    public function testChildrenAndSiblingsExcludeAnUnpublishedChildWhateverTheSetting(bool $expose): void
    {
        $parent = $this->document(true);
        $published = $this->document(true, $parent->getId());
        // reached only through the two lists below, which both have to leave it out
        $this->document(false, $parent->getId());
        $configuration = $this->useConfiguration($expose);

        $this->assertSame([$published->getId()], $this->childIdsOf($parent, $configuration));
        $this->assertSame([], $this->siblingIdsOf($published, $configuration));
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function settingPositions(): array
    {
        return ['setting off' => [false], 'setting on' => [true]];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function folderGetter(
        string $elementType,
        ElementInterface $folder,
        Configuration $configuration,
        bool $byFullpath = false
    ): ?array {
        $getter = 'resolve' . ucfirst($elementType) . 'FolderGetter';
        $args = $byFullpath ? ['fullpath' => $folder->getRealFullPath()] : ['id' => $folder->getId()];

        return $this->objectResolver($configuration)
            ->$getter(null, $args, $this->context($configuration), $this->resolveInfo());
    }

    private function parentOf(ElementInterface $child, Configuration $configuration): mixed
    {
        return $this->elementResolver($child)
            ->resolveParent(['id' => $child->getId()], [], $this->context($configuration), $this->resolveInfo());
    }

    /**
     * @return int[]
     */
    private function childIdsOf(ElementInterface $parent, Configuration $configuration): array
    {
        $children = $this->elementResolver($parent)
            ->resolveChildren(['id' => $parent->getId()], [], $this->context($configuration), $this->resolveInfo());

        return array_map(
            static fn (array|ElementDescriptor $child): int => $child['id'],
            array_values($children)
        );
    }

    /**
     * @return int[]
     */
    private function siblingIdsOf(ElementInterface $element, Configuration $configuration): array
    {
        $siblings = $this->elementResolver($element)
            ->resolveSiblings(['id' => $element->getId()], [], $this->context($configuration), $this->resolveInfo());

        return array_map(
            static fn (array|ElementDescriptor $sibling): int => $sibling['id'],
            array_values($siblings)
        );
    }

    private function elementResolver(ElementInterface $element): ElementResolver
    {
        $elementType = $element instanceof Document ? 'document' : 'object';

        // the tree union answers from a type map that it only fills in getTypes(), which the schema
        // build calls before any query runs; the object one needs the class types built first, and
        // PimcoreObjectType::build() reads the clientname the runtime context carries beside the
        // configuration, so the whole context goes in rather than the configuration alone
        if ($elementType === 'object') {
            ClassTypeDefinitions::build($this->service, RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY));
        }
        $this->service->buildGeneralType($elementType . '_tree')->getTypes();

        return new ElementResolver($elementType, $this->service);
    }
}
