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
use Pimcore\Bundle\DataHubBundle\GraphQL\Service as GraphQlService;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDehydratorInterface;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDetailHydratorInterface;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationHydratorInterface;
use Pimcore\Bundle\DataHubBundle\Service\ImportService;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Extension\Bundle\PimcoreBundleManager;
use Pimcore\Model\User;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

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

    public function testImportDoesNotPersistInvalidNestedName(): void
    {
        $outer = 'nested_name_check';
        $nested = '../../tmp/nested_name_check';
        $json = json_encode([
            'type' => 'graphql',
            'path' => '',
            'name' => $outer,
            'configuration' => [
                'general' => ['active' => false, 'type' => 'graphql', 'name' => $nested, 'path' => ''],
                'workspaces' => [],
            ],
        ]);
        $bag = $this->createMock(ContainerBagInterface::class);
        $bag->method('get')->willReturn(['supported_types' => ['graphql' => 'graphql']]);
        $service = new ImportService($this->createMock(PimcoreBundleManager::class), $bag);

        $nestedName = null;

        try {
            $service->importConfigurationJson($json);
        } catch (Exception) {
            // rejecting the payload is an acceptable outcome
        } finally {
            $stored = Configuration::getByName($outer);
            if ($stored instanceof Configuration) {
                $nestedName = $stored->getConfiguration()['general']['name'] ?? null;

                try {
                    $stored->delete();
                } catch (Exception) {
                }
            }
            $leaked = Configuration::getByName($nested);
            if ($leaked instanceof Configuration) {
                try {
                    $leaked->delete();
                } catch (Exception) {
                }
            }
        }

        $this->assertTrue(
            $nestedName === null || $nestedName === $outer,
            'the nested general.name must be rejected or normalized to the validated name'
        );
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

    public function testStudioImportDoesNotPersistInvalidNestedName(): void
    {
        $outer = 'studio_nested_name_check';
        $nested = '../../tmp/studio_nested_name_check';
        $json = json_encode([
            'type' => 'graphql',
            'path' => '',
            'name' => $outer,
            'configuration' => [
                'general' => ['active' => false, 'type' => 'graphql', 'name' => $nested, 'path' => ''],
                'workspaces' => [],
            ],
        ]);

        $user = new User();
        $user->setAdmin(true);
        $security = $this->createMock(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);
        $bag = $this->createMock(ContainerBagInterface::class);
        $bag->method('get')->willReturn(['supported_types' => ['graphql' => 'graphql']]);

        $service = new ConfigurationService(
            $this->createMock(EventDispatcherInterface::class),
            $this->createMock(ConfigurationHydratorInterface::class),
            $this->createMock(ConfigurationDetailHydratorInterface::class),
            $this->createMock(ConfigurationDehydratorInterface::class),
            (new ReflectionClass(GraphQlService::class))->newInstanceWithoutConstructor(),
            $security,
            $bag
        );

        $nestedName = null;

        try {
            $service->importConfiguration($json);
        } catch (Exception) {
            // rejecting the payload is an acceptable outcome
        } finally {
            foreach ([$outer, $nested] as $name) {
                $stored = Configuration::getByName($name);
                if ($stored instanceof Configuration) {
                    if ($name === $outer) {
                        $nestedName = $stored->getConfiguration()['general']['name'] ?? null;
                    }

                    try {
                        $stored->delete();
                    } catch (Exception) {
                    }
                }
            }
        }

        $this->assertTrue(
            $nestedName === null || $nestedName === $outer,
            'the nested general.name must be rejected or normalized to the validated name'
        );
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
