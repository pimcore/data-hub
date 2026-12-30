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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service;

use Codeception\Test\Unit;
use Exception;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Service\ImportService;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Extension\Bundle\PimcoreBundleManager;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

class ConfigurationNameValidationTest extends Unit
{
    /**
     * @return array<string, array{string}>
     */
    public static function invalidNames(): array
    {
        return [
            'slash' => ['../../tmp/x'],
            'backslash' => ['a\\b'],
            'dots' => ['..'],
        ];
    }

    /**
     * @dataProvider invalidNames
     */
    public function testImportRejectsInvalidName(string $name): void
    {
        $json = json_encode([
            'type' => 'graphql',
            'path' => '',
            'name' => $name,
            'configuration' => [
                'general' => ['active' => false, 'type' => 'graphql', 'name' => $name, 'path' => ''],
                'workspaces' => [],
            ],
        ]);
        $bag = $this->createMock(ContainerBagInterface::class);
        $bag->method('get')->willReturn(['supported_types' => ['graphql' => 'graphql']]);
        $service = new ImportService($this->createMock(PimcoreBundleManager::class), $bag);

        $threw = false;

        try {
            $service->importConfigurationJson($json);
        } catch (Exception) {
            $threw = true;
        } finally {
            $stored = $created = Configuration::getByName($name);
            if ($created instanceof Configuration) {
                try {
                    $created->delete();
                } catch (Exception) {
                }
            }
        }

        $this->assertTrue($threw, 'an invalid name must be rejected');
        $this->assertNull($stored, 'nothing may be stored under an invalid name');
    }

    /**
     * @dataProvider invalidNames
     */
    public function testSaveRejectsPathSeparators(string $name): void
    {
        $configuration = new Configuration('graphql', '', $name);
        $configuration->setConfiguration(['general' => ['active' => false], 'workspaces' => []]);

        $threw = false;

        try {
            $configuration->save();
        } catch (Exception) {
            $threw = true;
        } finally {
            $stored = Configuration::getByName($name);
            if ($stored instanceof Configuration) {
                try {
                    $configuration->delete();
                } catch (Exception) {
                }
            }
        }

        $this->assertTrue($threw, 'an invalid name must be rejected');
        $this->assertNull($stored, 'nothing may be stored under an invalid name');
    }

    public function testCacheTagHasNoReservedCharacters(): void
    {
        $method = new ReflectionMethod(WorkspaceHelper::class, 'getCacheTags');
        $method->setAccessible(true);

        $tags = $method->invoke(null, new Configuration('graphql', '', 'test:name{x}(y)@/\\'));
        $this->assertNotEmpty($tags);
        foreach ($tags as $tag) {
            $this->assertSame(0, preg_match('/[{}()\/\\\\@:]/', $tag), 'tag contains reserved characters: ' . $tag);
        }

        $other = $method->invoke(null, new Configuration('graphql', '', 'test:name{y}(y)@/\\'));
        $this->assertNotSame($tags, $other);
    }

    public function testCacheTagUnchangedForValidName(): void
    {
        $method = new ReflectionMethod(WorkspaceHelper::class, 'getCacheTags');
        $method->setAccessible(true);

        $this->assertSame(
            ['datahub_workspace_permissions_my-endpoint_2'],
            $method->invoke(null, new Configuration('graphql', '', 'my-endpoint_2'))
        );
    }
}
