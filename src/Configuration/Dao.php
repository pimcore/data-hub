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

namespace Pimcore\Bundle\DataHubBundle\Configuration;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Config;
use Pimcore\Model;
use Symfony\Component\Uid\Uuid as Uid;
use Symfony\Component\Yaml\Yaml;

/**
 * Class Dao
 *
 * @package Pimcore\Bundle\DataHubBundle\Configuration
 *
 * @property Configuration $model
 */
class Dao extends Model\Dao\PimcoreLocationAwareConfigDao
{
    public const ROOT_PATH = '/';

    /**
     * path to the configuration file
     */
    public const CONFIG_FILE = 'datahub-configurations.php';

    /**
     * @var null|array
     */
    private static $_config = null;

    /**
     * @deprecated Will be removed in Pimcore 11
     */
    private const LEGACY_FILE = 'datahub-configurations.php';

    private ?array $storageConfig = null;

    private ?string $placeholderSourceName = null;

    /**
     * @internal
     *
     * Name of the stored configuration whose `%env()%` API key placeholders are kept on the next save
     * (used when a configuration is saved under a new name, e.g. on clone).
     */
    public function setPlaceholderSourceName(?string $name): void
    {
        $this->placeholderSourceName = $name;
    }

    /**
     * @deprecated Will be removed as soon as Pimcore 10.6 isn´t supported anymore.
     */
    public const CONFIG_PATH = PIMCORE_CONFIGURATION_DIRECTORY . '/data_hub';

    public function configure(): void
    {
        $config = \Pimcore::getContainer()->getParameter('pimcore_data_hub');

        if (\Pimcore\Version::getMajorVersion() >= 11) {
            $storageConfig = $config['config_location']['data_hub'];
            $this->storageConfig = $storageConfig;

            parent::configure([
                'containerConfig' => $config['configurations'] ?? [],
                'settingsStoreScope' => 'pimcore_data_hub',
                'storageConfig' => $storageConfig,
            ]);
        } else {
            $storageConfig = Config\LocationAwareConfigRepository::getStorageConfigurationCompatibilityLayer(
                $config,
                'data_hub',
                'PIMCORE_CONFIG_STORAGE_DIR_DATA_HUB',
                'PIMCORE_WRITE_TARGET_DATA_HUB'
            );

            parent::configure([
                'containerConfig' => $config['configurations'] ?? [],
                'settingsStoreScope' => 'pimcore_data_hub',
                'storageDirectory' => $storageConfig,
                'legacyConfigFile' => self::LEGACY_FILE,
            ]);
        }
    }

    /**
     * save a configuration.
     */
    public function save(): void
    {
        if (!$this->model->getName()) {
            $this->model->setName(Uid::v4());
        }

        $ts = time();
        if (!$this->model->getCreationDate()) {
            $this->model->setCreationDate($ts);
        }
        $this->model->setModificationDate($ts);

        $data = $this->model->getObjectVars();
        $data = $this->restoreApiKeyEnvPlaceholders($this->placeholderSourceName ?? $this->model->getName(), $data);
        $this->saveData($this->model->getName(), $data);
    }

    /**
     * Puts back the `%env(...)%` placeholders of the stored API keys for keys whose value was not changed,
     * so that saving a configuration never writes the resolved secret into the YAML file.
     */
    private function restoreApiKeyEnvPlaceholders(string $name, array $data): array
    {
        if (!isset($data['security']['apikey'])) {
            return $data;
        }

        $placeholders = $this->getStoredApiKeyEnvPlaceholders($name);
        if ($placeholders === []) {
            return $data;
        }

        $apiKeys = $data['security']['apikey'];
        $isArray = is_array($apiKeys);
        if (!$isArray) {
            $apiKeys = [$apiKeys];
        }

        $used = [];
        $unmatched = [];
        // prefer the entry at the same position, so placeholder identity is kept
        foreach ($apiKeys as $index => $apiKey) {
            if (is_string($apiKey) && $apiKey !== '' && isset($placeholders[$index])
                && hash_equals($placeholders[$index]['resolved'], $apiKey)) {
                $apiKeys[$index] = $placeholders[$index]['placeholder'];
                $used[$index] = true;
            } else {
                $unmatched[] = $index;
            }
        }
        // otherwise (e.g. a key before it was removed), use each remaining placeholder only once
        foreach ($unmatched as $index) {
            $apiKey = $apiKeys[$index];
            if (!is_string($apiKey) || $apiKey === '') {
                continue;
            }
            foreach ($placeholders as $position => $entry) {
                if (!isset($used[$position]) && hash_equals($entry['resolved'], $apiKey)) {
                    $apiKeys[$index] = $entry['placeholder'];
                    $used[$position] = true;

                    break;
                }
            }
        }

        $data['security']['apikey'] = $isArray ? $apiKeys : reset($apiKeys);

        return $data;
    }

    /**
     * @return array<int, array{placeholder: string, resolved: string}> stored position => placeholder and value
     */
    private function getStoredApiKeyEnvPlaceholders(string $name): array
    {
        $writeTarget = $this->storageConfig['write_target'] ?? null;
        if (($writeTarget['type'] ?? null) !== Config\LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG
            || !isset($writeTarget['options']['directory'])) {
            return [];
        }

        $file = rtrim((string) $writeTarget['options']['directory'], '/\\') . '/' . $name . '.yaml';
        if (!is_file($file)) {
            return [];
        }

        try {
            $raw = Yaml::parseFile($file);
        } catch (\Exception $e) {
            // fail closed: never fall back to writing the resolved secrets
            throw new \RuntimeException(
                sprintf('Unable to parse the existing configuration file "%s": %s', $file, $e->getMessage()),
                0,
                $e
            );
        }

        $configurations = is_array($raw) ? ($raw['pimcore_data_hub']['configurations'] ?? null) : null;
        if (!is_array($configurations) || !isset($configurations[$name]) || !is_array($configurations[$name])) {
            // fail closed: never fall back to writing the resolved secrets
            throw new \RuntimeException(
                sprintf('Unexpected structure of the existing configuration file "%s".', $file)
            );
        }
        // the container parameter holds the values with all env placeholders (and processors) already resolved
        $containerConfig = \Pimcore::getContainer()->getParameter('pimcore_data_hub');
        $resolvedKeys = $containerConfig['configurations'][$name]['security']['apikey'] ?? [];
        if (!is_array($resolvedKeys)) {
            $resolvedKeys = [$resolvedKeys];
        }
        $resolvedKeys = array_values($resolvedKeys);
        $hasResolvedKeys = array_filter(
            $resolvedKeys,
            static fn ($key): bool => is_string($key) && $key !== ''
        ) !== [];

        $storedSecurity = $configurations[$name]['security'] ?? null;
        if ($hasResolvedKeys
            && (!is_array($storedSecurity) || !array_key_exists('apikey', $storedSecurity))) {
            // fail closed: the stored file does not declare the API keys the loaded configuration has,
            // so it cannot tell which of them are placeholders; never fall back to writing the resolved secrets
            throw new \RuntimeException(
                sprintf('The existing configuration file "%s" does not declare the API keys.', $file)
            );
        }

        $apiKeys = $storedSecurity['apikey'] ?? [];
        if (!is_array($apiKeys)) {
            $apiKeys = [$apiKeys];
        }

        $placeholders = [];
        foreach (array_values($apiKeys) as $position => $apiKey) {
            if (!is_string($apiKey) || preg_match('/^%env\([^%()]+\)%$/', $apiKey) !== 1) {
                continue;
            }
            $resolved = $resolvedKeys[$position] ?? null;
            if (is_string($resolved) && $resolved !== '') {
                $placeholders[$position] = ['placeholder' => $apiKey, 'resolved' => $resolved];
            }
        }

        return $placeholders;
    }

    /**
     * delete a configuration.
     */
    public function delete(): void
    {
        $this->deleteData($this->model->getName());
    }

    /**
     * @param array $data
     *
     * @return void
     */
    public function setVariables($data)
    {
        $this->model->setConfiguration($data);
        $this->model->setName($data['general']['name'] ?? '');
        $this->model->setType($data['general']['type'] ?? '');
        $this->model->setPath($data['general']['path'] ?? '');
        $this->model->setModificationDate($data['general']['modificationDate'] ?? null);
        $this->model->setCreationDate($data['general']['createDate'] ?? null);
        $this->model->setGroup($data['general']['group'] ?? '');
    }

    /**
     * @internal
     *
     * gets a configuration by name.
     *
     * @param string $name
     *
     */
    public function loadByName($name)
    {
        $data = $this->getDataByName($name);

        if (!$data) {
            $data = $this->getDataByName('list');
            $data = $data[$name] ?? null;
        }
        if ($data) {
            $this->setVariables($data);
        } else {
            throw new Model\Exception\NotFoundException('Configuration with name: ' . $name . ' does not exist');
        }
    }

    /**
     * @deprecated Will be removed in Pimcore 11
     *
     * get a configuration by name.
     *
     * TODO: remove this static function and rename "loadByName" to "getByName"
     *
     * @param string $name
     *
     */
    public static function getByName($name)
    {
        try {
            $config = new Configuration(null, null);
            $config->getDao()->loadByName($name);

            return $config;
        } catch (\Pimcore\Model\Exception\NotFoundException $e) {
            return null;
        }
    }

    /**
     *
     * @return int
     *
     *@deprecated will be removed with pimcore 11
     *
     * get latest modification date of configuration file.
     *
     */
    public static function getConfigModificationDate()
    {
        return 0;
    }

    /**
     * get the whole configuration file content.
     *
     * @return array
     */
    private function &getConfig()
    {
        if (self::$_config) {
            return self::$_config;
        }
        $config = [];

        $list = $this->loadIdList();
        foreach ($list as $name) {
            $data = $this->getDataByName($name);
            if ($this->dataSource !== Config\LocationAwareConfigRepository::LOCATION_SETTINGS_STORE
                && $this->dataSource !== Config\LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG) {
                if ($name === 'folders') {
                    unset($data[$name]);
                } else {
                    foreach ($data as $key => $legacyItem) {
                        $config[$key] = $legacyItem;
                    }
                }
            } else {
                $config[$name] = $data;
            }
        }

        self::$_config = $config;

        return self::$_config;
    }

    /**
     * get the list of configurations.
     *
     */
    public function loadList(): array
    {
        $list = [];

        $configs = &$this->getConfig();
        foreach ($configs as $item) {
            $name = $item['general']['name'];
            $configuration = Configuration::getByName($name);
            $list[$name] = $configuration;
        }

        return $list;
    }

    /**
     * @deprecated Will be removed in Pimcore 11
     *
     * get the list of configurations.
     *
     * TODO: remove this static function and rename "loadList" to "getList"
     *
     *
     */
    public static function getList(): array
    {
        $configuration = new Configuration(null, null);

        return $configuration->getDao()->loadList();
    }

    /**
     * @param mixed $data
     *
     * @return array[][][]
     */
    protected function prepareDataStructureForYaml(string $id, $data): mixed
    {
        return [
            'pimcore_data_hub' => [
                'configurations' => [
                    $id => $data,
                ],
            ],
        ];
    }
}
