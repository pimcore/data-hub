<?php

/**
 * Pimcore
 *
 * This source file is available under two different licenses:
 * - GNU General Public License version 3 (GPLv3)
 * - Pimcore Commercial License (PCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (http://www.pimcore.org)
 *  @license    http://www.pimcore.org/license     GPLv3 and PCL
 */

namespace Pimcore\Bundle\DataHubBundle\Tests\Service;

use Codeception\Test\Unit;
use Pimcore;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Db;
use Pimcore\Bundle\DataHubBundle\Tests\Service\Support\NoPermissionConfigController;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

class ConfigSaveEnvPlaceholderTest extends Unit
{
    private const NAME = 'envplaceholdertest';
    private const ENV_NAME = 'DATAHUB_TEST_API_KEY';
    private const SECRET = 'resolved-secret-key-1234567890';

    private string $file;

    private array $originalParameter;

    protected function _before(): void
    {
        $this->createWorkspaceTables();
        $this->originalParameter = Pimcore::getContainer()->getParameter('pimcore_data_hub');
        $dir = $this->originalParameter['config_location']['data_hub']['write_target']['options']['directory'];
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $this->file = $dir . '/' . self::NAME . '.yaml';
        putenv(self::ENV_NAME . '=' . self::SECRET);

        // raw configuration on disk declares the placeholder
        file_put_contents($this->file, Yaml::dump([
            'pimcore_data_hub' => [
                'configurations' => [self::NAME => $this->payload(['%env(' . self::ENV_NAME . ')%'])],
            ],
        ], 10));

        // the model is hydrated from the container parameter, where Symfony already resolved the placeholder
        $parameter = $this->originalParameter;
        $parameter['configurations'][self::NAME] = $this->payload([self::SECRET]);
        $parameter['config_location']['data_hub']['write_target']['type'] = 'symfony-config';
        $parameter['config_location']['data_hub']['write_target']['options']['directory'] = $dir;
        unset($parameter['config_location']['data_hub']['read_target']);
        $this->setParameter($parameter);
    }

    protected function _after(): void
    {
        $this->setParameter($this->originalParameter);
        if (file_exists($this->file)) {
            unlink($this->file);
        }
        putenv(self::ENV_NAME);
    }

    private function createWorkspaceTables(): void
    {
        $db = Db::get();
        foreach (['document', 'asset', 'object'] as $type) {
            $db->executeStatement(
                'CREATE TABLE IF NOT EXISTS `plugin_datahub_workspaces_' . $type . '` (
                    `cid` INT(11) UNSIGNED NOT NULL DEFAULT 0,
                    `cpath` VARCHAR(765) NULL DEFAULT NULL,
                    `configuration` VARCHAR(80) NOT NULL DEFAULT "0",
                    `create` TINYINT(1) UNSIGNED NULL DEFAULT 0,
                    `read` TINYINT(1) UNSIGNED NULL DEFAULT 0,
                    `update` TINYINT(1) UNSIGNED NULL DEFAULT 0,
                    `delete` TINYINT(1) UNSIGNED NULL DEFAULT 0,
                    PRIMARY KEY (`cid`, `configuration`)
                ) ENGINE=InnoDB'
            );
        }
    }

    private function setParameter(array $value): void
    {
        $container = Pimcore::getContainer();
        $class = new ReflectionClass($container);
        $parameters = $class->getProperty('parameters');
        $current = $parameters->getValue($container);
        $current['pimcore_data_hub'] = $value;
        $parameters->setValue($container, $current);
        foreach (['loadedDynamicParameters', 'dynamicParameters'] as $name) {
            if ($class->hasProperty($name)) {
                $property = $class->getProperty($name);
                $dynamic = $property->getValue($container);
                unset($dynamic['pimcore_data_hub']);
                $property->setValue($container, $dynamic);
            }
        }
    }

    private function payload(array $apikey): array
    {
        return [
            'general' => [
                'type' => 'graphql',
                'name' => self::NAME,
                'description' => '',
                'active' => true,
                'path' => null,
                'writeable' => true,
                'modificationDate' => 1,
                'createDate' => 1,
            ],
            'schema' => ['queryEntities' => [], 'mutationEntities' => [], 'specialEntities' => []],
            'security' => ['method' => 'datahub_apikey', 'apikey' => $apikey, 'skipPermissionCheck' => false],
        ];
    }

    private function save(string $apikeyText): string
    {
        $config = Configuration::getByName(self::NAME);
        $this->assertNotNull($config);
        $this->assertTrue($config->isAllowed('update'), 'update not allowed');
        $this->assertTrue(
            $config->isWriteable(),
            'not writeable, debug=' . var_export(Pimcore::getKernel()->isDebug(), true)
            . ' target=' . $config->getDao()->getWriteTarget()
        );

        $payload = $this->payload([]);
        $payload['security']['apikey'] = $apikeyText;
        $payload['general']['description'] = 'changed';

        $controller = new NoPermissionConfigController();
        $controller->setContainer(Pimcore::getContainer());
        $request = new Request([], ['data' => json_encode($payload), 'modificationDate' => 1]);
        $response = $controller->saveAction($request);
        $result = json_decode((string) $response->getContent(), true);
        $this->assertTrue($result['success'] ?? false, (string) $response->getContent());

        return (string) file_get_contents($this->file);
    }

    public function testUnchangedEnvKeyKeepsPlaceholderOnSave(): void
    {
        $written = $this->save(self::SECRET);

        $this->assertStringNotContainsString(self::SECRET, $written);
        $this->assertStringContainsString('%env(' . self::ENV_NAME . ')%', $written);
    }

    public function testChangedKeyIsWrittenAsPostedValue(): void
    {
        $written = $this->save("brand-new-literal-key-987654321\n");

        $this->assertStringContainsString('brand-new-literal-key-987654321', $written);
        $this->assertStringNotContainsString(self::SECRET, $written);
    }

    public function testUnparseableStoredYamlFailsClosedAndNeverWritesSecret(): void
    {
        file_put_contents($this->file, "pimcore_data_hub: [unclosed\n  : : {");

        $config = Configuration::getByName(self::NAME);
        $this->assertNotNull($config);

        $payload = $this->payload([]);
        $payload['security']['apikey'] = self::SECRET;
        $payload['general']['description'] = 'changed';

        $controller = new NoPermissionConfigController();
        $controller->setContainer(Pimcore::getContainer());
        $request = new Request([], ['data' => json_encode($payload), 'modificationDate' => 1]);
        try {
            $controller->saveAction($request);
        } catch (\Exception $e) {
            // aborting the save is the expected fail-closed behaviour
        }

        $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($this->file));
    }

    private function declareKeys(array $raw, array $resolved): void
    {
        file_put_contents($this->file, Yaml::dump([
            'pimcore_data_hub' => ['configurations' => [self::NAME => $this->payload($raw)]],
        ], 10));
        $parameter = Pimcore::getContainer()->getParameter('pimcore_data_hub');
        $parameter['configurations'][self::NAME] = $this->payload($resolved);
        $this->setParameter($parameter);
    }

    public function testDistinctPlaceholdersWithSameValueStayDistinct(): void
    {
        putenv('DATAHUB_TEST_API_KEY_B=' . self::SECRET);
        $this->declareKeys(
            ['%env(' . self::ENV_NAME . ')%', '%env(DATAHUB_TEST_API_KEY_B)%'],
            [self::SECRET, self::SECRET]
        );

        try {
            $written = $this->save(self::SECRET . "\n" . self::SECRET);
        } finally {
            putenv('DATAHUB_TEST_API_KEY_B');
        }

        $this->assertStringNotContainsString(self::SECRET, $written);
        $this->assertStringContainsString('%env(' . self::ENV_NAME . ')%', $written);
        $this->assertStringContainsString('%env(DATAHUB_TEST_API_KEY_B)%', $written);
    }

    public function testAddedLiteralEqualToResolvedValueIsNotRewrittenToPlaceholder(): void
    {
        $written = $this->save(self::SECRET . "\n" . self::SECRET);

        $parsed = Yaml::parse($written);
        $keys = $parsed['pimcore_data_hub']['configurations'][self::NAME]['security']['apikey'];
        $this->assertSame(['%env(' . self::ENV_NAME . ')%', self::SECRET], array_values($keys));
    }

    public function testCloneKeepsPlaceholderInNewFile(): void
    {
        $newName = 'envplaceholdertestclone';
        $newFile = dirname($this->file) . '/' . $newName . '.yaml';

        try {
            $this->assertTrue(Configuration::getByName(self::NAME)->isWriteable());
            $controller = new NoPermissionConfigController();
            $controller->setContainer(Pimcore::getContainer());
            $request = new Request(['name' => $newName, 'originalName' => self::NAME]);
            $response = $controller->cloneAction($request);
            $result = json_decode((string) $response->getContent(), true);
            $this->assertTrue($result['success'] ?? false, (string) $response->getContent());

            $this->assertFileExists($newFile);
            $written = (string) file_get_contents($newFile);
            $this->assertStringNotContainsString(self::SECRET, $written);
            $this->assertStringContainsString('%env(' . self::ENV_NAME . ')%', $written);
        } finally {
            if (file_exists($newFile)) {
                unlink($newFile);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function structurallyInvalidYamlProvider(): array
    {
        return [
            'null document' => ["~\n"],
            'scalar document' => ["just a string\n"],
            'empty array' => ["{}\n"],
            'configuration missing' => [
                "pimcore_data_hub:\n  configurations:\n    other: { general: { name: other } }\n",
            ],
            'apikey section missing' => [
                "pimcore_data_hub:\n  configurations:\n    " . self::NAME . ":\n      general: { name: "
                . self::NAME . " }\n",
            ],
        ];
    }

    /**
     * @dataProvider structurallyInvalidYamlProvider
     */
    public function testStructurallyInvalidStoredYamlFailsClosedAndNeverWritesSecret(string $content): void
    {
        file_put_contents($this->file, $content);

        $config = Configuration::getByName(self::NAME);
        $this->assertNotNull($config);

        $payload = $this->payload([]);
        $payload['security']['apikey'] = self::SECRET;
        $payload['general']['description'] = 'changed';

        $controller = new NoPermissionConfigController();
        $controller->setContainer(Pimcore::getContainer());
        $request = new Request([], ['data' => json_encode($payload), 'modificationDate' => 1]);
        try {
            $controller->saveAction($request);
        } catch (\Exception $e) {
            // aborting the save is the expected fail-closed behaviour
        }

        $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($this->file));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function envProcessorPlaceholderProvider(): array
    {
        return [
            'string processor' => ['%env(string:' . self::ENV_NAME . ')%'],
            'resolve processor' => ['%env(resolve:' . self::ENV_NAME . ')%'],
            'trim processor' => ['%env(trim:' . self::ENV_NAME . ')%'],
            'chained processors' => ['%env(trim:string:' . self::ENV_NAME . ')%'],
        ];
    }

    /**
     * @dataProvider envProcessorPlaceholderProvider
     */
    public function testUnchangedKeyWithEnvProcessorKeepsPlaceholderOnSave(string $placeholder): void
    {
        $this->declareKeys([$placeholder], [self::SECRET]);

        $written = $this->save(self::SECRET);

        $this->assertStringNotContainsString(self::SECRET, $written);
        $this->assertStringContainsString($placeholder, $written);
    }

    public function testMixedKeysKeepPlaceholderAndAddLiteral(): void
    {
        $written = $this->save(self::SECRET . "\nadded-literal-key-555555555");

        $this->assertStringNotContainsString(self::SECRET, $written);
        $this->assertStringContainsString('%env(' . self::ENV_NAME . ')%', $written);
        $this->assertStringContainsString('added-literal-key-555555555', $written);
    }
}
