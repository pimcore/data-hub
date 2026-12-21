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

use Closure;
use Codeception\Test\Unit;
use Exception;
use InvalidArgumentException;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Configuration\ApiKeyConfigurationReadException;
use Pimcore\Bundle\DataHubBundle\Configuration\ApiKeyPlaceholderHelper;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Config\LocationAwareConfigRepository;
use Pimcore\Model\User;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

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

        try {
            $this->importService()->importConfiguration($json);
            $this->fail('Expected a ValidationFailedException.');
        } catch (ValidationFailedException $e) {
            $this->assertSame('data-hub.api-key-validation-failed', $e->getErrorKey());
            $this->assertStringContainsString(
                'environment placeholders can only be set in the configuration file',
                $e->getMessage()
            );
        } finally {
            $created = Configuration::getByName($name);
            if ($created instanceof Configuration) {
                $created->delete();
            }
        }
    }

    public function testReadPlaceholdersFailsClosedOnUnparsableYaml(): void
    {
        $dir = $this->makeDir();
        $name = 'broken';
        file_put_contents($dir . '/' . $name . '.yaml', "pimcore_data_hub: [unclosed\n  : : {\n\tbad");

        try {
            $threw = false;
            $result = null;

            try {
                $result = ApiKeyPlaceholderHelper::readPlaceholders($name, $this->storage($dir));
            } catch (Exception) {
                $threw = true;
            }
            $this->assertTrue($threw, 'unparsable YAML must not be treated as "no placeholders"');
            $this->assertNull($result);
        } finally {
            unlink($dir . '/' . $name . '.yaml');
            rmdir($dir);
        }
    }

    public function testReadPlaceholdersReturnsRawListAndNullForMissingFile(): void
    {
        $dir = $this->makeDir();
        $file = $dir . '/ok.yaml';
        file_put_contents($file, "pimcore_data_hub:\n  configurations:\n    ok:\n      security:\n"
            . "        apikey: ['%env(A)%', 'plainplainplain1234']\n");

        try {
            $this->assertSame(
                ['%env(A)%', 'plainplainplain1234'],
                ApiKeyPlaceholderHelper::readPlaceholders('ok', $this->storage($dir))
            );
            $this->assertNull(ApiKeyPlaceholderHelper::readPlaceholders('missing', $this->storage($dir)));
        } finally {
            unlink($file);
            rmdir($dir);
        }
    }

    public function testReadPlaceholdersThrowsDedicatedException(): void
    {
        $dir = $this->makeDir();
        $name = 'broken2';
        file_put_contents($dir . '/' . $name . '.yaml', "pimcore_data_hub: [unclosed\n  : : {\n\tbad");

        try {
            $this->expectException(ApiKeyConfigurationReadException::class);
            ApiKeyPlaceholderHelper::readPlaceholders($name, $this->storage($dir));
        } finally {
            unlink($dir . '/' . $name . '.yaml');
            rmdir($dir);
        }
    }

    public function testRestoreUnpairedUnchangedKeepsOnDiskList(): void
    {
        $resolved = ['k1k1k1k1k1k1k1k1', 'k2k2k2k2k2k2k2k2'];
        $this->assertSame(['%env(A)%'], ApiKeyPlaceholderHelper::restore($resolved, ['%env(A)%'], $resolved));
    }

    public function testRestoreUnpairedChangedKeysThrows(): void
    {
        $resolved = ['k1k1k1k1k1k1k1k1', 'k2k2k2k2k2k2k2k2'];
        $this->expectException(InvalidArgumentException::class);
        ApiKeyPlaceholderHelper::restore(['k1k1k1k1k1k1k1k1', 'newplainkey123456'], ['%env(A)%'], $resolved);
    }

    public function testRestoreUnpairedClearedKeysThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiKeyPlaceholderHelper::restore([], ['%env(A)%'], ['k1k1k1k1k1k1k1k1', 'k2k2k2k2k2k2k2k2']);
    }

    public function testMapPostedUnpairedAcceptsOnlyRawList(): void
    {
        $resolved = ['k1k1k1k1k1k1k1k1', 'k2k2k2k2k2k2k2k2'];
        $this->assertSame($resolved, ApiKeyPlaceholderHelper::mapPosted(['%env(A)%'], ['%env(A)%'], $resolved));

        foreach ([['%env(A)%', 'newplainkey123456'], ['k1k1k1k1k1k1k1k1']] as $posted) {
            try {
                ApiKeyPlaceholderHelper::mapPosted($posted, ['%env(A)%'], $resolved);
                $this->fail('expected exception');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMaskPairedNeverExposesResolvedSecret(): void
    {
        $config = ['security' => ['apikey' => ['envsecret12345678', 'plainplainplain1234']]];
        $masked = ApiKeyPlaceholderHelper::mask($config, ['%env(A)%', 'plainplainplain1234']);
        $this->assertSame(['%env(A)%', 'plainplainplain1234'], $masked['security']['apikey']);
    }

    public function testRestorePairedNextToPlainKey(): void
    {
        $raw = ['%env(A)%', 'plainplainplain1234'];
        $resolved = ['envsecret12345678', 'plainplainplain1234'];
        $this->assertSame($raw, ApiKeyPlaceholderHelper::restore($resolved, $raw, $resolved));
        $this->assertSame($raw, ApiKeyPlaceholderHelper::restore($raw, $raw, $resolved));
        $this->assertSame(
            ['plainplainplain1234', '%env(A)%'],
            ApiKeyPlaceholderHelper::restore(['plainplainplain1234', 'envsecret12345678'], $raw, $resolved)
        );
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
        } catch (Exception $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('16', $e->getMessage());
        }
    }

    public function testStudioValidationErrorDoesNotEchoShortApiKey(): void
    {
        $secret = 'shortsecret';
        $service = (new ReflectionClass(ConfigurationService::class))->newInstanceWithoutConstructor();

        try {
            (new ReflectionMethod(ConfigurationService::class, 'validateApiKeys'))->invoke($service, [
                'general' => ['active' => true],
                'security' => ['method' => Configuration::SECURITYCONFIG_AUTH_APIKEY, 'apikey' => [$secret]],
            ]);
            $this->fail('Expected a ValidationFailedException.');
        } catch (ValidationFailedException $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('16', $e->getMessage());
        }
    }

    /**
     * The service's GraphQL collaborator is final, so the service is built without its constructor and only the
     * collaborators the import uses are set.
     */
    private function importService(): ConfigurationService
    {
        $user = new User();
        $user->setId(7);
        $user->setAdmin(true);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $adapters = $this->createStub(AdapterAvailabilityServiceInterface::class);
        $adapters->method('isEnabled')->willReturn(true);

        $service = (new ReflectionClass(ConfigurationService::class))->newInstanceWithoutConstructor();
        Closure::bind(function () use ($security, $adapters): void {
            $this->securityService = $security;
            $this->adapterAvailabilityService = $adapters;
        }, $service, ConfigurationService::class)();

        return $service;
    }

    private function makeDir(): string
    {
        $dir = sys_get_temp_dir() . '/dh_placeholder_' . uniqid();
        mkdir($dir);

        return $dir;
    }

    private function storage(string $dir): array
    {
        return ['write_target' => [
            'type' => LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG,
            'options' => ['directory' => $dir],
        ]];
    }
}
