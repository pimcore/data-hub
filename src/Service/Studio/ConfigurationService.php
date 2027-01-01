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

namespace Pimcore\Bundle\DataHubBundle\Service\Studio;

use InvalidArgumentException;
use JsonException;
use Pimcore\Bundle\DataHubBundle\ConfigEvents;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Configuration\ApiKeyPlaceholderHelper;
use Pimcore\Bundle\DataHubBundle\Event\AdminEvents;
use Pimcore\Bundle\DataHubBundle\Event\Config\SpecialEntitiesEvent;
use Pimcore\Bundle\DataHubBundle\Event\Studio\PreResponse\ConfigurationDetailEvent;
use Pimcore\Bundle\DataHubBundle\Event\Studio\PreResponse\ConfigurationEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDehydratorInterface;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDetailHydratorInterface;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationHydratorInterface;
use Pimcore\Bundle\DataHubBundle\Model\SpecialEntitySetting;
use Pimcore\Bundle\DataHubBundle\Schema\Configuration as HydratedConfiguration;
use Pimcore\Bundle\DataHubBundle\Schema\ConfigurationDetail;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ElementExistsException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ForbiddenException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotFoundException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\NotWriteableException;
use Pimcore\Bundle\StudioBackendBundle\Exception\Api\ValidationFailedException;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @internal */
final readonly class ConfigurationService implements ConfigurationServiceInterface
{
    private const array IMPORT_SECTIONS = ['general', 'workspaces', 'permissions', 'security', 'schema'];

    private const array REQUIRED_READ_UPDATE_PERMISSIONS = [
        PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ,
        PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_UPDATE,
    ];

    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private ConfigurationHydratorInterface $configurationHydrator,
        private ConfigurationDetailHydratorInterface $configurationDetailHydrator,
        private ConfigurationDehydratorInterface $configurationDehydrator,
        private Service $graphQlService,
        private SecurityServiceInterface $securityService,
        private AdapterAvailabilityServiceInterface $adapterAvailabilityService
    ) {
    }

    public function getConfigurations(): array
    {
        $hydratedConfigs = [];
        $configs = $this->resolveConfigurationList(Configuration::getList());

        foreach ($configs as $config) {
            if (
                !$config instanceof Configuration ||
                !$this->adapterAvailabilityService->isEnabled($config->getType()) ||
                !$config->isAllowed(PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ)
            ) {
                continue;
            }

            $group = $config->getGroup();
            $hydratedGroupItem = $group && isset($hydratedConfigs[$group]) ? $hydratedConfigs[$group] : null;

            $hydratedItem = $this->configurationHydrator->hydrate(
                $config,
                $group,
                $hydratedGroupItem?->getChildren() ?? []
            );

            $this->eventDispatcher->dispatch(
                new ConfigurationEvent($hydratedItem),
                ConfigurationEvent::EVENT_NAME
            );

            $this->addHydratedConfiguration(
                $hydratedConfigs,
                $hydratedItem,
                $group
            );
        }

        return array_values($hydratedConfigs);
    }

    public function getConfiguration(string $name): ConfigurationDetail
    {
        $configuration = $this->fetchConfiguration($name);
        $config = $this->normalizeConfigurationSchema($configuration->getConfiguration());
        $config = $this->processSpecialEntities($config);
        $config = ApiKeyPlaceholderHelper::mask($config, ApiKeyPlaceholderHelper::readPlaceholders($name));

        $configuration->setConfiguration($config);

        $supportedQueryDataTypes = $this->graphQlService->getSupportedDataObjectQueryDataTypes();
        $supportedMutationDataTypes = $this->graphQlService->getSupportedDataObjectMutationDataTypes();

        $hydratedDetail = $this->configurationDetailHydrator->hydrate(
            $configuration,
            $supportedQueryDataTypes,
            $supportedMutationDataTypes
        );

        $this->eventDispatcher->dispatch(
            new ConfigurationDetailEvent($hydratedDetail),
            ConfigurationDetailEvent::EVENT_NAME
        );

        return $hydratedDetail;
    }

    public function addConfiguration(string $name, string $type, string $path): string
    {
        $this->ensureConfigurationsAreWriteable(
            PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_CREATE,
            'Cannot create configuration as configurations are not writeable.'
        );

        $this->checkCreatePermission($type);

        $this->ensureNameFitsTheWorkspaceColumn($name);
        $this->ensureConfigDoesNotExist($name);

        $config = new Configuration($type, $path, $name);
        $config->save();

        return $name;
    }

    public function deleteConfiguration(string $name): void
    {
        $config = $this->fetchConfiguration($name);

        $this->ensureConfigurationIsWriteable(
            $config,
            PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_DELETE,
            'Cannot delete configuration "' . $name . '" as it is not writeable.'
        );

        $this->checkConfigPermission($config, PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_DELETE);

        WorkspaceHelper::deleteConfiguration($config);
        $config->delete();
    }

    public function cloneConfiguration(string $name, string $originalName): string
    {
        $this->ensureConfigurationsAreWriteable(
            PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_CREATE,
            'Cannot clone configuration as configurations are not writeable.'
        );

        $this->ensureNameFitsTheWorkspaceColumn($name);
        $this->ensureConfigDoesNotExist($name);
        $originalConfig = $this->fetchConfiguration($originalName);

        $this->checkConfigPermission($originalConfig, PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ);
        $this->checkCreatePermission($originalConfig->getType());

        $clonedConfig = new Configuration(
            $originalConfig->getType(),
            $originalConfig->getPath(),
            $name,
            $originalConfig->getConfiguration()
        );

        $clonedConfig->getDao()->setApiKeyPlaceholderSource($originalName);
        $clonedConfig->save();

        return $name;
    }

    public function importConfiguration(string $json): array
    {
        $this->ensureConfigurationsAreWriteable(
            PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_CREATE,
            'Cannot import configuration as configurations are not writeable.'
        );

        $importData = $this->decodeImportData($json);
        $this->validateUploadedConfigurationData($importData);

        $this->checkCreatePermission($importData['type']);

        $configuration = new Configuration(
            $importData['type'],
            $importData['path'],
            $importData['name']
        );
        $configuration->setModificationDate(time());
        $configurationData = is_array($importData['configuration'] ?? null) ? $importData['configuration'] : [];
        $configuration->setConfiguration($configurationData);
        $this->runApiKeyCheck(
            static fn () => ApiKeyPlaceholderHelper::assertNoPlaceholders($configurationData)
        );
        $configuration->save();

        return [
            'success' => true,
            'type' => $configuration->getType(),
            'name' => $configuration->getName(),
        ];
    }

    public function exportConfiguration(string $name): array
    {
        $configuration = $this->fetchConfiguration($name);

        $exportData = clone $configuration;
        $exportData->configuration = ApiKeyPlaceholderHelper::mask(
            $exportData->configuration ?? [],
            ApiKeyPlaceholderHelper::readPlaceholders($configuration->getName())
        );
        $data = json_decode(
            json_encode($exportData, JSON_THROW_ON_ERROR),
            false,
            512,
            JSON_THROW_ON_ERROR
        );

        unset(
            $data->configuration->general->modificationDate,
            $data->configuration->general->createDate,
        );

        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $filename = sprintf(
            'datahub_%s_%s_export.json',
            $configuration->getType(),
            $configuration->getName()
        );

        return [
            'json' => $json,
            'filename' => $filename,
        ];
    }

    public function updateConfiguration(string $name, array $configuration, int $clientModificationDate): int
    {
        $config = $this->fetchConfiguration($name);

        $this->ensureConfigurationIsWriteable(
            $config,
            PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_UPDATE,
            'Cannot update configuration "' . $name . '" as it is not writeable.'
        );

        $this->checkConfigPermission($config, self::REQUIRED_READ_UPDATE_PERMISSIONS);

        $currentConfiguration = $config->getConfiguration();
        $savedModificationDate = 0;

        if ($currentConfiguration && isset($currentConfiguration['general']['modificationDate'])) {
            $savedModificationDate = $currentConfiguration['general']['modificationDate'];
        }

        if ($clientModificationDate < $savedModificationDate) {
            throw new ValidationFailedException(
                'The configuration was modified during editing, please reload the configuration and make your changes again'
            );
        }

        $configuration = $this->configurationDehydrator->dehydrate($configuration);
        if (isset($configuration['security']['apikey'])) {
            $configuration['security']['apikey'] = $this->runApiKeyCheck(
                static fn () => ApiKeyPlaceholderHelper::mapPosted(
                    ApiKeyPlaceholderHelper::normalize($configuration['security']['apikey']),
                    ApiKeyPlaceholderHelper::readPlaceholders($name),
                    ApiKeyPlaceholderHelper::normalize($config->getSecurityConfig()['apikey'] ?? null)
                )
            );
        }
        $this->validateApiKeys($configuration);
        $configuration['general']['modificationDate'] = time();

        $config->setConfiguration($configuration);
        $config->save();

        return $configuration['general']['modificationDate'];
    }

    private function checkConfigPermission(
        Configuration $configuration,
        array|string $permission
    ): void {
        $permissions = is_array($permission) ? $permission : [$permission];

        foreach ($permissions as $perm) {
            if (!$configuration->isAllowed($perm)) {
                $this->denyPermission($perm);
            }
        }
    }

    /**
     * @throws ValidationFailedException
     */
    private function runApiKeyCheck(callable $check): mixed
    {
        try {
            return $check();
        } catch (InvalidArgumentException $e) {
            throw new ValidationFailedException(
                message: $e->getMessage(),
                previous: $e,
                errorKey: 'data-hub.api-key-validation-failed'
            );
        }
    }

    /**
     * @throws ValidationFailedException
     */
    private function validateApiKeys(array $configuration): void
    {
        $isActive = $configuration['general']['active'] ?? false;
        $securityMethod = $configuration['security']['method'] ?? null;

        if (!$isActive || $securityMethod !== 'datahub_apikey') {
            return;
        }

        $apiKeys = $configuration['security']['apikey'] ?? [];

        if (!is_array($apiKeys)) {
            $apiKeys = [];
        }

        if (count($apiKeys) === 0) {
            throw new ValidationFailedException(
                message: 'At least one API key must be provided when the endpoint is active.',
                errorKey: 'data-hub.api-key-validation-failed'
            );
        }

        foreach ($apiKeys as $apiKey) {
            $trimmedKey = trim($apiKey);
            if (mb_strlen($trimmedKey) < 16) {
                throw new ValidationFailedException(
                    message: 'API key does not satisfy the minimum length of 16 characters.',
                    errorKey: 'data-hub.api-key-validation-failed'
                );
            }
        }
    }

    /**
     * Ensures that a specific configuration instance is writeable
     *
     * @throws NotWriteableException
     */
    private function ensureConfigurationIsWriteable(
        Configuration $configuration,
        string $permission,
        string $message
    ): void {
        if ($configuration->isWriteable() === false) {
            throw new NotWriteableException($permission, $message);
        }
    }

    /**
     * Ensures that configurations in general are writeable (for create operations)
     *
     * @throws NotWriteableException
     */
    private function ensureConfigurationsAreWriteable(
        string $permission,
        string $message
    ): void {
        if ((new Configuration(null, null))->isWriteable() === false) {
            throw new NotWriteableException($permission, $message);
        }
    }

    private function fetchConfiguration(string $name): Configuration
    {
        $configuration = Configuration::getByName($name);

        if (!$configuration instanceof Configuration) {
            throw new NotFoundHttpException('Datahub configuration ' . $name . ' does not exist.');
        }

        $this->ensureAdapterIsEnabled($configuration->getType());

        $this->checkConfigPermission($configuration, PermissionConstants::PLUGIN_DATA_HUB_PERMISSION_READ);

        return $configuration;
    }

    /**
     * The workspace tables store the name in a column of Configuration::MAX_NAME_LENGTH characters and cut a longer
     * name off silently: the configuration then finds none of its workspaces, and one named like the cut-off name
     * finds them (and deletes them on its next save).
     *
     * @throws ValidationFailedException
     */
    private function ensureNameFitsTheWorkspaceColumn(string $name): void
    {
        if (mb_strlen($name, 'UTF-8') > Configuration::MAX_NAME_LENGTH) {
            throw new ValidationFailedException(
                message: 'The configuration name must not exceed ' . Configuration::MAX_NAME_LENGTH . ' characters.',
                errorKey: 'data-hub.config-name-too-long'
            );
        }
    }

    private function ensureConfigDoesNotExist(string $name): void
    {
        $configuration = Configuration::getByName($name);
        if ($configuration instanceof Configuration) {
            throw new ElementExistsException(
                message: 'Configuration with name "' . $name . '" already exists.',
                errorKey: 'data-hub.config-exists'
            );
        }
    }

    private function normalizeConfigurationSchema(array $config): array
    {
        $config['schema']['queryEntities'] = array_values($config['schema']['queryEntities'] ?? []);
        $config['schema']['mutationEntities'] = array_values($config['schema']['mutationEntities'] ?? []);
        $config['schema']['specialEntities'] = $config['schema']['specialEntities'] ?? [];

        return $config;
    }

    private function processSpecialEntities(array $config): array
    {
        $coreSettings = $this->buildCoreSpecialEntitySettings($config['schema']['specialEntities']);
        $specialSettingsEvent = new SpecialEntitiesEvent($coreSettings, $config);
        $this->eventDispatcher->dispatch($specialSettingsEvent, ConfigEvents::SPECIAL_ENTITIES);

        $config['schema']['specialEntities'] = $specialSettingsEvent->getSpecialSettings();

        return $config;
    }

    /**
     * @return SpecialEntitySetting[]
     */
    private function buildCoreSpecialEntitySettings(array $specialEntities): array
    {
        return [
            $this->createSpecialEntitySetting('document', true, true, true, true, $specialEntities),
            $this->createSpecialEntitySetting('document_folder', true, false, false, true, $specialEntities),
            $this->createSpecialEntitySetting('asset', true, true, true, true, $specialEntities),
            $this->createSpecialEntitySetting('asset_folder', true, true, true, true, $specialEntities),
            $this->createSpecialEntitySetting('asset_listing', true, true, true, true, $specialEntities),
            $this->createSpecialEntitySetting('object_folder', true, true, true, true, $specialEntities),
            $this->createTranslationSpecialEntitySetting('translation', $specialEntities),
            $this->createTranslationSpecialEntitySetting('translation_listing', $specialEntities),
        ];
    }

    private function createSpecialEntitySetting(
        string $name,
        bool $read,
        bool $create,
        bool $update,
        bool $delete,
        array $specialEntities
    ): SpecialEntitySetting {
        return new SpecialEntitySetting(
            $name,
            $read,
            $create,
            $update,
            $delete,
            $specialEntities[$name]['read'] ?? false,
            $specialEntities[$name]['create'] ?? false,
            $specialEntities[$name]['update'] ?? false,
            $specialEntities[$name]['delete'] ?? false
        );
    }

    private function createTranslationSpecialEntitySetting(
        string $name,
        array $specialEntities
    ): SpecialEntitySetting {
        return new SpecialEntitySetting(
            $name,
            true,
            false,
            false,
            false,
            $specialEntities['translation_listing']['read'] ?? false,
            $specialEntities['translation_listing']['create'] ?? false,
            $specialEntities['translation_listing']['update'] ?? false,
            $specialEntities['translation_listing']['delete'] ?? false
        );
    }

    private function resolveConfigurationList(array $configs): iterable
    {
        $event = new GenericEvent($this, ['list' => $configs]);
        $this->eventDispatcher->dispatch($event, AdminEvents::CONFIGURATION_LIST);

        return $event->getArgument('list');
    }

    private function addHydratedConfiguration(
        array &$hydratedConfigs,
        HydratedConfiguration $hydratedItem,
        ?string $group
    ): void {
        if ($group) {
            $hydratedConfigs[$group] = $hydratedItem;

            return;
        }

        $hydratedConfigs[] = $hydratedItem;
    }

    private function checkUserPermission(array|string $permission): void
    {
        $user = $this->securityService->getCurrentUser();
        $permissions = is_array($permission) ? $permission : [$permission];

        foreach ($permissions as $perm) {
            if (!$user->isAllowed($perm)) {
                $this->denyPermission($perm);
            }
        }
    }

    /**
     * Passes if the current user is granted at least one of the given permissions.
     */
    private function checkAnyUserPermission(array $permissions): void
    {
        $user = $this->securityService->getCurrentUser();

        foreach ($permissions as $perm) {
            if ($user->isAllowed($perm)) {
                return;
            }
        }

        $this->denyPermission(...$permissions);
    }

    /**
     * @throws ForbiddenException
     */
    private function denyPermission(string ...$permissions): never
    {
        throw new ForbiddenException('Permission denied: ' . implode(' / ', $permissions));
    }

    /**
     * A user may create/clone/import a configuration of the given adapter type when they have
     * access to the data hub config area and are either a data hub admin or hold the
     * adapter-specific permission for that type.
     */
    private function checkCreatePermission(string $type): void
    {
        $this->ensureAdapterIsEnabled($type);

        $this->checkUserPermission(PermissionConstants::PLUGIN_DATA_HUB_CONFIG);
        $this->checkAnyUserPermission([
            PermissionConstants::PLUGIN_DATA_HUB_ADMIN,
            PermissionConstants::PLUGIN_DATA_HUB_ADAPTER_PREFIX . $type,
        ]);
    }

    /**
     * A disabled adapter type is unavailable to everyone, admins included, so it is reported the
     * same way as a type whose bundle was never installed.
     *
     * @throws NotFoundException
     */
    private function ensureAdapterIsEnabled(string $type): void
    {
        if (!$this->adapterAvailabilityService->isEnabled($type)) {
            throw new NotFoundException('Datahub adapter', $type, 'type');
        }
    }

    /**
     * @throws ValidationFailedException
     */
    private function decodeImportData(string $json): array
    {
        try {
            $importData = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ValidationFailedException(
                message: 'Uploaded file is not a valid JSON configuration.',
                previous: $e,
                errorKey: 'data-hub.import-config-invalid'
            );
        }

        if (!is_array($importData)) {
            throw new ValidationFailedException(
                message: 'Uploaded file is not a valid JSON configuration.',
                errorKey: 'data-hub.import-config-invalid'
            );
        }

        return $importData;
    }

    private function validateUploadedConfigurationData(array $importData): void
    {
        $type = $importData['type'] ?? null;
        $name = $importData['name'] ?? null;

        if (!isset($type, $importData['path'], $name)) {
            throw new ValidationFailedException(
                message: 'Uploaded configuration data is invalid. Missing keys: type, path, name.',
                errorKey: 'data-hub.import-config-invalid'
            );
        }

        $this->validateImportFieldTypes($importData);

        $this->ensureNameFitsTheWorkspaceColumn($name);
        $this->ensureConfigDoesNotExist($name);

        if (!$this->adapterAvailabilityService->isEnabled($type)) {
            throw new ValidationFailedException(sprintf(
                'Cannot handle type "%s". The corresponding bundle is not installed, or the type is disabled.',
                $type
            ));
        }
    }

    /**
     * Checked before the values are used: wrongly typed fields would otherwise end in a TypeError (HTTP 500).
     * Only a configuration that is present, non-empty and not an array is rejected. A missing key, null, "", 0
     * and false keep importing as an empty configuration, because persist() rebuilds the defaults for them.
     * A scalar path (e.g. 5) was stored as its string form before this check existed, so only an array is rejected.
     */
    private function validateImportFieldTypes(array $importData): void
    {
        $configuration = $importData['configuration'] ?? null;

        if (
            !is_string($importData['type'])
            || !is_scalar($importData['path'])
            || !is_string($importData['name'])
            || !(is_array($configuration) || empty($configuration))
        ) {
            throw new ValidationFailedException(
                message: 'Uploaded configuration data is invalid. '
                    . 'Type and name must be strings, path must be a string or number, '
                    . 'configuration must be an object.',
                errorKey: 'data-hub.import-config-invalid'
            );
        }

        if (is_array($configuration)) {
            $this->validateImportSectionTypes($configuration);
        }
    }

    /**
     * persist() and the detail endpoint expect arrays inside the configuration; a wrongly typed section would
     * end in a TypeError (HTTP 500) there, or be stored and break the detail endpoint afterwards.
     * Only values that import today stay accepted, except where the stored result is unusable:
     * - general: persist() writes into it, so only an array, null and false work (false with a PHP deprecation).
     * - workspaces: passed to a function typed array, so only an array and null work.
     * - permissions: stored as is and read with a default, so every empty value stays accepted.
     * - security: stored as is, but the security check reads ['method'] from it, which throws on a string, so
     *   "" is rejected although it imports; the other empty values read as null and stay accepted.
     * - schema: the detail endpoint writes into it, so "", 0 and true are rejected although they import;
     *   false is read as an empty schema and stays accepted.
     */
    private function validateImportSectionTypes(array $configuration): void
    {
        foreach (self::IMPORT_SECTIONS as $section) {
            if (
                array_key_exists($section, $configuration)
                && !$this->isValidImportSection($section, $configuration[$section])
            ) {
                throw new ValidationFailedException(
                    message: sprintf(
                        'Uploaded configuration data is invalid. configuration.%s must be an object.',
                        $section
                    ),
                    errorKey: 'data-hub.import-config-invalid'
                );
            }
        }
    }

    private function isValidImportSection(string $section, mixed $value): bool
    {
        return match ($section) {
            'general', 'schema' => is_array($value) || $value === null || $value === false,
            'workspaces' => is_array($value) || $value === null,
            'security' => is_array($value) || (empty($value) && !is_string($value)),
            default => is_array($value) || empty($value),
        };
    }
}
