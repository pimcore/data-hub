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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service\Studio;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Model\SpecialEntitySetting;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Yaml\Yaml;

class ConfigurationServiceSpecialEntitiesTest extends Unit
{
    private const NAMES = ['classificationstore_configuration', 'classificationstore_custom_metadata'];

    public function testTheClassificationStoreFlagsAreOffAndOnlyReadIsGrantable(): void
    {
        $settings = $this->hydrate([]);

        foreach (self::NAMES as $name) {
            $this->assertArrayHasKey($name, $settings);
            $setting = $settings[$name];
            $this->assertTrue($setting->isReadPossible());
            $this->assertFalse($setting->isCreatePossible());
            $this->assertFalse($setting->isUpdatePossible());
            $this->assertFalse($setting->isDeletePossible());
            $this->assertFalse($setting->isReadAllowed());
            $this->assertFalse($setting->isCreateAllowed());
            $this->assertFalse($setting->isUpdateAllowed());
            $this->assertFalse($setting->isDeleteAllowed());
        }
    }

    public function testTheTwoFlagsAreStoredIndependently(): void
    {
        $settings = $this->hydrate(['classificationstore_configuration' => ['read' => true]]);

        $this->assertTrue($settings['classificationstore_configuration']->isReadAllowed());
        $this->assertFalse($settings['classificationstore_custom_metadata']->isReadAllowed());
    }

    public function testEveryFlagHasAHumanLabelInEveryStudioLocale(): void
    {
        $files = glob(dirname(__DIR__, 3) . '/src/Resources/translations/studio.*.yaml');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            if (str_contains($file, 'api_docs')) {
                continue;
            }
            $translations = Yaml::parseFile($file);
            foreach (self::NAMES as $name) {
                $this->assertNotEmpty($translations['data-hub.schema.special.' . $name] ?? null, $file . ' ' . $name);
            }
        }
    }

    /**
     * @return array<string, SpecialEntitySetting>
     */
    private function hydrate(array $stored): array
    {
        $reflection = new \ReflectionClass(ConfigurationService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('eventDispatcher')->setValue($service, new EventDispatcher());

        $config = $reflection->getMethod('processSpecialEntities')->invoke(
            $service,
            ['schema' => ['specialEntities' => $stored]]
        );

        $byName = [];
        foreach ($config['schema']['specialEntities'] as $setting) {
            $byName[$setting->getName()] = $setting;
        }

        return $byName;
    }
}
