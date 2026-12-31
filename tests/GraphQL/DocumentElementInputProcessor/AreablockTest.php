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

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementInputProcessor\Areablock;
use Pimcore\Bundle\DataHubBundle\GraphQL\DocumentElementInputProcessor\Input;
use Pimcore\Bundle\DataHubBundle\GraphQL\Mutation\MutationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Model\Document\Editable;
use Pimcore\Model\Document\Editable\Loader\EditableLoaderInterface;
use Pimcore\Model\Document\Page;
use ReflectionClass;

class AreablockTest extends Unit
{
    private array $originalTypeCache;

    protected function _before(): void
    {
        $this->originalTypeCache = MutationType::$typeCache;
        MutationType::$typeCache = [];
    }

    protected function _after(): void
    {
        MutationType::$typeCache = $this->originalTypeCache;
    }

    public static function nestedChildEditableProvider(): array
    {
        return [
            'input' => ['input', 'headline', ['text' => 'Hello']],
            'image' => ['image', 'pic', ['id' => 1]],
            'embed' => ['embed', 'e', ['url' => 'https://example.com']],
            'multiselect' => ['multiselect', 'm', ['values' => ['a']]],
        ];
    }

    #[DataProvider('nestedChildEditableProvider')]
    public function testNestedChildKeepsPrefixedNameAndGetsItsType(string $type, string $name, array $payload): void
    {
        $received = [];
        MutationType::$typeCache[$type] = [
            'processor' => static function ($document, $editableData) use (&$received): void {
                $received[] = $editableData;
            },
        ];

        $this->createAreablock()->process(
            $this->createPage(),
            $this->areablockValue($type, $name, $payload),
            [],
            null,
            $this->createMock(ResolveInfo::class)
        );

        $this->assertCount(1, $received);
        $this->assertSame('content:1.' . $name, $received[0]['_editableName']);
        $this->assertSame($type, $received[0]['_editableType']);
    }

    public function testNestedInputIsStoredUnderPrefixedName(): void
    {
        $loader = $this->createLoader();
        MutationType::$typeCache['input'] = [
            'processor' => [new Input($loader, $this->createServiceWithoutConstructor()), 'process'],
        ];

        $document = $this->createPage();
        $this->createAreablock($loader)->process(
            $document,
            $this->areablockValue('input', 'headline', ['text' => 'Hello']),
            [],
            null,
            $this->createMock(ResolveInfo::class)
        );

        $editable = $document->getEditable('content:1.headline');
        $this->assertInstanceOf(Editable\Input::class, $editable);
        $this->assertSame('Hello', $editable->getData());
        $this->assertInstanceOf(Editable\Areablock::class, $document->getEditable('content'));
    }

    private function createPage(): Page
    {
        // an empty editables list keeps the document from loading them from the database
        return (new Page())->setEditables([]);
    }

    private function areablockValue(string $type, string $name, array $payload): array
    {
        return [
            '_editableName' => 'content',
            '_editableType' => 'areablock',
            'items' => [
                [
                    'type' => 'headlines',
                    'editables' => [
                        $type => [
                            ['_editableName' => $name] + $payload,
                        ],
                    ],
                ],
            ],
        ];
    }

    private function createAreablock(?EditableLoaderInterface $loader = null): Areablock
    {
        return new Areablock($loader ?? $this->createLoader(), $this->createServiceWithoutConstructor());
    }

    private function createLoader(): EditableLoaderInterface
    {
        $loader = $this->createMock(EditableLoaderInterface::class);
        $loader->method('build')->willReturnCallback(
            static fn (string $type) => match ($type) {
                'areablock' => new Editable\Areablock(),
                'input' => new Editable\Input(),
                default => throw new \InvalidArgumentException($type),
            }
        );

        return $loader;
    }

    private function createServiceWithoutConstructor(): Service
    {
        return (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    }
}
