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

namespace Pimcore\Bundle\DataHubBundle\Configuration;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Config;
use Pimcore\Model;
use Symfony\Component\Uid\Uuid as Uid;

/**
 * Class Dao
 *
 * @package Pimcore\Bundle\DataHubBundle\Configuration
 *
 * @property Configuration $model
 *
 * @internal
 */
final class Dao extends Model\Dao\PimcoreLocationAwareConfigDao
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

    private array $containerConfigurations = [];

    private ?array $storageConfig = null;

    private ?string $apiKeyPlaceholderSource = null;

    public function configure(): void
    {
        $config = \Pimcore::getContainer()->getParameter('pimcore_data_hub');

        $storageConfig = $config['config_location']['data_hub'];
        $this->containerConfigurations = $config['configurations'] ?? [];
        $this->storageConfig = $storageConfig;
        parent::configure([
            'containerConfig' => $config['configurations'] ?? [],
            'settingsStoreScope' => 'pimcore_data_hub',
            'storageConfig' => $storageConfig,
        ]);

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

        try {
            $data = $this->restoreApiKeyPlaceholders($this->model->getObjectVars());
            $this->saveData($this->model->getName(), $data);
        } finally {
            $this->apiKeyPlaceholderSource = null;
        }
    }

    /**
     * Name of the configuration whose on-disk API key placeholders the next save() keeps (e.g. a clone's source).
     *
     * @internal
     */
    public function setApiKeyPlaceholderSource(?string $name): void
    {
        $this->apiKeyPlaceholderSource = $name;
    }

    private function restoreApiKeyPlaceholders(array $data): array
    {
        $source = $this->apiKeyPlaceholderSource ?? $this->model->getName();
        $raw = ApiKeyPlaceholderHelper::readPlaceholders($source, $this->storageConfig);
        if ($raw === null) {
            return $data;
        }

        $value = $data['security']['apikey'] ?? null;
        $resolved = ApiKeyPlaceholderHelper::normalize(
            $this->containerConfigurations[$source]['security']['apikey'] ?? null
        );
        $keys = ApiKeyPlaceholderHelper::restore(ApiKeyPlaceholderHelper::normalize($value), $raw, $resolved);
        $data['security']['apikey'] = !is_array($value) && count($keys) === 1 ? $keys[0] : $keys;

        return $data;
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
    public function getByName($name)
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
    public function getList(): array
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
