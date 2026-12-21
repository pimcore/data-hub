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

namespace Pimcore\Bundle\DataHubBundle\Configuration;

use Exception;
use Pimcore;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps API keys declared as `%env(...)%` placeholders in the on-disk YAML out of responses and out of
 * the written configuration file.
 *
 * Configurations are loaded from the resolved container parameter, so env-backed API keys only exist
 * in memory as their resolved secret. This helper reads the raw placeholders from the YAML file and
 * maps resolved values back to them (masking on read, restoring on write) and vice versa (posted
 * placeholders to resolved values, so that validation works with the real key).
 *
 * @internal
 */
final class ApiKeyEnvPlaceholderHelper
{
    private const ENV_PLACEHOLDER_PATTERN = '/^%env\(([^()%\s]+)\)%$/';

    /**
     * Replaces every API key entry that equals the resolved value of an on-disk env placeholder
     * with that placeholder. Entries that already are the placeholder and literal keys stay unchanged.
     */
    public static function replaceResolvedWithPlaceholders(string $name, array $configuration): array
    {
        if (!isset($configuration['security']['apikey'])) {
            return $configuration;
        }

        $placeholders = self::getPlaceholderMap($name);
        if ($placeholders === []) {
            return $configuration;
        }

        $configuration['security']['apikey'] = self::mapEntries(
            $configuration['security']['apikey'],
            static function (mixed $entry) use ($placeholders): mixed {
                if (!is_string($entry)) {
                    return $entry;
                }
                foreach ($placeholders as $placeholder => $resolvedValues) {
                    if (in_array($entry, $resolvedValues, true) || in_array(trim($entry), $resolvedValues, true)) {
                        return $placeholder;
                    }
                }

                return $entry;
            }
        );

        return $configuration;
    }

    /**
     * Replaces every API key entry that equals an on-disk env placeholder with its resolved value.
     * Placeholders that cannot be resolved are left unchanged.
     */
    public static function replacePlaceholdersWithResolved(string $name, array $configuration): array
    {
        if (!isset($configuration['security']['apikey'])) {
            return $configuration;
        }

        $placeholders = self::getPlaceholderMap($name);
        if ($placeholders === []) {
            return $configuration;
        }

        $configuration['security']['apikey'] = self::mapEntries(
            $configuration['security']['apikey'],
            static function (mixed $entry) use ($placeholders): mixed {
                if (!is_string($entry)) {
                    return $entry;
                }
                $resolvedValues = $placeholders[trim($entry)] ?? [];

                return $resolvedValues[0] ?? $entry;
            }
        );

        return $configuration;
    }

    /**
     * Returns the on-disk placeholder for a single env-backed API key, or the key itself if it is a literal.
     */
    public static function maskApiKey(string $name, string $apiKey): string
    {
        $masked = self::replaceResolvedWithPlaceholders($name, ['security' => ['apikey' => $apiKey]]);

        return (string) $masked['security']['apikey'];
    }

    /**
     * Masks env-backed API keys in a configuration export decoded into stdClass objects.
     */
    public static function maskExportData(string $name, mixed $data): void
    {
        if (!is_object($data) || !isset($data->configuration->security->apikey)) {
            return;
        }

        $masked = self::replaceResolvedWithPlaceholders(
            $name,
            ['security' => ['apikey' => $data->configuration->security->apikey]]
        );
        $data->configuration->security->apikey = $masked['security']['apikey'];
    }

    /**
     * @return array<string, string[]> on-disk placeholder => known resolved values
     */
    private static function getPlaceholderMap(string $name): array
    {
        $rawKeys = self::loadRawApiKeys($name);
        if ($rawKeys === []) {
            return [];
        }

        $containerKeys = self::loadContainerApiKeys($name);
        $pairByIndex = count($containerKeys) === count($rawKeys);

        $map = [];
        foreach ($rawKeys as $index => $rawKey) {
            if (!is_string($rawKey) || preg_match(self::ENV_PLACEHOLDER_PATTERN, $rawKey, $match) !== 1) {
                continue;
            }

            $resolvedValues = [];
            $envValue = self::readEnv($match[1]);
            if ($envValue !== null) {
                $resolvedValues[] = $envValue;
            }
            $containerValue = $pairByIndex ? ($containerKeys[$index] ?? null) : null;
            if (is_string($containerValue) && $containerValue !== '' && $containerValue !== $rawKey) {
                $resolvedValues[] = $containerValue;
            }

            $map[$rawKey] = array_values(array_unique(array_merge($map[$rawKey] ?? [], $resolvedValues)));
        }

        return $map;
    }

    /**
     * @return list<mixed>
     */
    private static function loadRawApiKeys(string $name): array
    {
        if ($name === '' || preg_match('/[\/\\\\]|\.\./', $name) === 1) {
            return [];
        }

        foreach (self::getYamlDirectories() as $directory) {
            $file = $directory . '/' . $name . '.yaml';
            if (!is_file($file)) {
                continue;
            }

            try {
                $content = Yaml::parseFile($file);
            } catch (Exception) {
                continue;
            }

            $apiKeys = $content['pimcore_data_hub']['configurations'][$name]['security']['apikey'] ?? null;
            if ($apiKeys !== null) {
                return array_values(is_array($apiKeys) ? $apiKeys : [$apiKeys]);
            }
        }

        return [];
    }

    /**
     * @return list<mixed>
     */
    private static function loadContainerApiKeys(string $name): array
    {
        try {
            $config = Pimcore::getContainer()?->getParameter('pimcore_data_hub');
        } catch (Exception) {
            return [];
        }

        $apiKeys = is_array($config) ? ($config['configurations'][$name]['security']['apikey'] ?? null) : null;
        if ($apiKeys === null) {
            return [];
        }

        return array_values(is_array($apiKeys) ? $apiKeys : [$apiKeys]);
    }

    /**
     * @return string[]
     */
    private static function getYamlDirectories(): array
    {
        try {
            $config = Pimcore::getContainer()?->getParameter('pimcore_data_hub');
        } catch (Exception) {
            return [];
        }

        $storage = is_array($config) ? ($config['config_location']['data_hub'] ?? []) : [];
        $directories = [];
        foreach (['write_target', 'read_target'] as $target) {
            $directory = $storage[$target]['options']['directory'] ?? null;
            if (is_string($directory) && $directory !== '') {
                $directories[] = rtrim($directory, '/\\');
            }
        }

        return array_values(array_unique($directories));
    }

    private static function readEnv(string $expression): ?string
    {
        $parts = explode(':', $expression);
        $envName = end($parts);

        $value = $_ENV[$envName] ?? null;
        if ($value === null && !str_starts_with($envName, 'HTTP_')) {
            $value = $_SERVER[$envName] ?? null;
        }
        if ($value === null) {
            $value = getenv($envName);
        }

        if (!is_scalar($value) || (string) $value === '') {
            return null;
        }

        return (string) $value;
    }

    private static function mapEntries(mixed $apiKeys, callable $callback): mixed
    {
        if (is_array($apiKeys)) {
            return array_map($callback, $apiKeys);
        }

        return $callback($apiKeys);
    }
}
