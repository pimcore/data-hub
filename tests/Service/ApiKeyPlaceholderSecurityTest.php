<?php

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
use InvalidArgumentException;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Service\ImportService;
use Pimcore\Extension\Bundle\PimcoreBundleManager;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

class ApiKeyPlaceholderSecurityTest extends Unit
{
    public function testImportRefusesEnvPlaceholderApiKey(): void
    {
        $name = 'envimport' . uniqid();
        $json = json_encode([
            'type' => 'graphql',
            'path' => '',
            'name' => $name,
            'configuration' => [
                'general' => ['active' => false, 'type' => 'graphql', 'name' => $name, 'path' => ''],
                'security' => [
                    'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                    'apikey' => '%env(SOME_FOREIGN_VARIABLE_NAME)%',
                ],
                'workspaces' => [],
            ],
        ]);

        $bag = $this->createMock(ContainerBagInterface::class);
        $bag->method('get')->willReturn(['supported_types' => ['graphql' => 'graphql']]);
        $service = new ImportService($this->createMock(PimcoreBundleManager::class), $bag);

        try {
            $this->expectException(InvalidArgumentException::class);
            $service->importConfigurationJson($json);
        } finally {
            $created = Configuration::getByName($name);
            if ($created instanceof Configuration) {
                $created->delete();
            }
        }
    }

    public function testSaveErrorDoesNotEchoShortApiKey(): void
    {
        $secret = 'shortsecret';
        $configuration = new Configuration('graphql', '', 'shortkey' . uniqid(), [
            'general' => ['active' => true],
            'security' => [
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => $secret,
            ],
            'workspaces' => [],
        ]);

        try {
            $configuration->save();
            $this->fail('expected exception');
        } catch (\Exception $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('16', $e->getMessage());
        }
    }
}
