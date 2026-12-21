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
use InvalidArgumentException;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Configuration\ApiKeyConfigurationReadException;
use Pimcore\Bundle\DataHubBundle\Configuration\ApiKeyPlaceholderHelper;
use Pimcore\Bundle\DataHubBundle\Service\Studio\ConfigurationService;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ValidationFailedException;
use Pimcore\Config\LocationAwareConfigRepository;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

class ApiKeyPlaceholderSecurityTest extends Unit
{
    public function testImportRefusesEnvPlaceholderApiKey(): void
    {
        $configuration = [
            'general' => ['active' => false, 'type' => 'graphql', 'name' => 'envimport', 'path' => ''],
            'security' => [
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => '%env(SOME_FOREIGN_VARIABLE_NAME)%',
            ],
            'workspaces' => [],
        ];

        try {
            $this->invokeStudio(
                'runApiKeyCheck',
                static fn () => ApiKeyPlaceholderHelper::assertNoPlaceholders($configuration)
            );
            $this->fail('expected a ValidationFailedException');
        } catch (ValidationFailedException $e) {
            $this->assertSame('data-hub.api-key-validation-failed', $e->getErrorKey());
            $this->assertStringContainsString('environment placeholders', $e->getMessage());
        }
    }

    public function testPostedForeignPlaceholderIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiKeyPlaceholderHelper::mapPosted(['%env(SOME_FOREIGN_VARIABLE_NAME)%'], null, ['plainplainplain1234']);
    }

    public function testPostedOwnPlaceholderMapsToResolvedValueByIndex(): void
    {
        $this->assertSame(
            ['resolvedresolved01', 'plainplainplain1234'],
            ApiKeyPlaceholderHelper::mapPosted(
                ['%env(A)%', 'plainplainplain1234'],
                ['%env(A)%', 'plainplainplain1234'],
                ['resolvedresolved01', 'plainplainplain1234']
            )
        );
    }

    public function testMaskAndRestorePairByIndex(): void
    {
        $raw = ['%env(A)%', '%env(B)%'];
        $resolved = ['samesamesamesame01', 'samesamesamesame01'];

        $masked = ApiKeyPlaceholderHelper::mask(['security' => ['apikey' => $resolved]], $raw);
        $this->assertSame($raw, $masked['security']['apikey']);
        $this->assertSame($raw, ApiKeyPlaceholderHelper::restore($resolved, $raw, $resolved));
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

        try {
            $this->invokeStudio('validateApiKeys', [
                'general' => ['active' => true],
                'security' => ['method' => Configuration::SECURITYCONFIG_AUTH_APIKEY, 'apikey' => [$secret]],
            ]);
            $this->fail('expected a ValidationFailedException');
        } catch (ValidationFailedException $e) {
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('16', $e->getMessage());
        }
    }

    private function invokeStudio(string $method, mixed ...$arguments): mixed
    {
        $service = (new ReflectionClass(ConfigurationService::class))->newInstanceWithoutConstructor();

        return (new ReflectionMethod(ConfigurationService::class, $method))->invoke($service, ...$arguments);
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
