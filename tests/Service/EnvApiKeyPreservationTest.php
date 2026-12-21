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
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDetailHydrator;
use Pimcore\Config\LocationAwareConfigRepository;
use Pimcore\Model\Dao\PimcoreLocationAwareConfigDao;

class EnvApiKeyPreservationTest extends Unit
{
    private const NAME = 'envkeytest';
    private const PLACEHOLDER = '%env(DATAHUB_TEST_API_KEY)%';
    private const SECRET = 'resolved-secret-0123456789abcdef';

    private string $dir = '';

    private string $file = '';

    protected function _before(): void
    {
        $param = \Pimcore::getContainer()->getParameter('pimcore_data_hub');
        $this->dir = rtrim((string)$param['config_location']['data_hub']['write_target']['options']['directory'], '/');
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0777, true);
        }
        $this->file = $this->dir . '/' . self::NAME . '.yaml';
        putenv('DATAHUB_TEST_API_KEY=' . self::SECRET);
        file_put_contents($this->file, $this->yaml());
    }

    protected function _after(): void
    {
        putenv('DATAHUB_TEST_API_KEY');
        if ($this->file !== '' && file_exists($this->file)) {
            unlink($this->file);
        }
    }

    private function yaml(): string
    {
        return "pimcore_data_hub:\n    configurations:\n        " . self::NAME . ":\n"
            . "            general:\n                type: graphql\n                name: " . self::NAME . "\n                active: true\n"
            . "            security:\n                method: datahub_apikey\n                apikey: '" . self::PLACEHOLDER . "'\n";
    }

    private function resolvedConfiguration(array $apikey = [self::SECRET]): Configuration
    {
        return new Configuration('graphql', null, self::NAME, [
            'general' => ['type' => 'graphql', 'name' => self::NAME, 'active' => true, 'description' => 'changed'],
            'security' => ['method' => Configuration::SECURITYCONFIG_AUTH_APIKEY, 'apikey' => $apikey],
            'workspaces' => [],
        ]);
    }

    /**
     * The test environment writes to the settings store; point the DAO at the YAML directory instead.
     */
    private function save(Configuration $configuration): void
    {
        $dao = $configuration->getDao();
        $storage = [
            'write_target' => ['type' => 'symfony-config', 'options' => ['directory' => $this->dir]],
            'read_target' => ['type' => 'symfony-config', 'options' => ['directory' => $this->dir]],
        ];
        $repository = new LocationAwareConfigRepository([], 'pimcore_data_hub', $storage);
        $property = new \ReflectionProperty(PimcoreLocationAwareConfigDao::class, 'locationAwareConfigRepository');
        $property->setValue($dao, $repository);
        $dao->save();
    }

    public function testSavingResolvedKeyKeepsPlaceholderOnDisk(): void
    {
        $this->save($this->resolvedConfiguration());

        $content = file_get_contents($this->file);
        $this->assertStringContainsString('description', $content, 'file must have been rewritten');
        $this->assertStringNotContainsString(self::SECRET, $content);
        $this->assertStringContainsString('DATAHUB_TEST_API_KEY', $content);
    }

    public function testSavingNewLiteralKeyStoresLiteral(): void
    {
        $new = 'brand-new-literal-key-0123456789';
        $this->save($this->resolvedConfiguration([$new]));

        $this->assertStringContainsString($new, file_get_contents($this->file));
    }

    public function testDetailHydrationDoesNotExposeResolvedKey(): void
    {
        $configuration = $this->resolvedConfiguration();
        $configuration->setModificationDate(1);
        $detail = (new ConfigurationDetailHydrator())->hydrate($configuration, [], []);

        $this->assertStringNotContainsString(self::SECRET, json_encode($detail->getConfiguration()));
    }
}
