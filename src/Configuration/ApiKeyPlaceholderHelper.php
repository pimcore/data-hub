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
use InvalidArgumentException;
use Pimcore;
use Pimcore\Config\LocationAwareConfigRepository;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps secrets declared as `%env(...)%` in a configuration's own YAML file out of responses and
 * out of the written file. Only placeholders read from that file are ever paired (by index) with the
 * values already resolved in the loaded configuration; placeholders from request data are refused.
 *
 * The protected secrets are the API keys of the configuration (`security.apikey`) and the ones other
 * adapters keep in the same configuration array (`PROTECTED_PATHS`). A path holds either a list or a single value.
 *
 * @internal
 */
final class ApiKeyPlaceholderHelper
{
    private const ERROR_FOREIGN_PLACEHOLDER =
        'API key validation failed: environment placeholders can only be set in the configuration file.';

    private const PLACEHOLDER_MARKER = '%env(';

    public const API_KEY_PATH = 'security.apikey';

    /**
     * Dot-separated paths inside a configuration whose values are secrets and may be env placeholders.
     */
    public const PROTECTED_PATHS = [
        self::API_KEY_PATH,
        'deliverySettings.apikey',
        'schema.assets.deliveryUrlSigningKey',
    ];

    /**
     * Returns the raw list of one protected path of the configuration's own YAML file, or null when it holds
     * no placeholder.
     */
    public static function readPlaceholders(
        ?string $name,
        ?array $storageConfig = null,
        string $path = self::API_KEY_PATH
    ): ?array {
        return self::readAllPlaceholders($name, $storageConfig, [$path])[$path] ?? null;
    }

    /**
     * Returns the raw list of every given path (all protected ones by default) that holds a placeholder in the
     * configuration's own YAML file, indexed by path. A path without a placeholder is left out.
     *
     * @param string[] $paths
     *
     * @return array<string, array>
     */
    public static function readAllPlaceholders(
        ?string $name,
        ?array $storageConfig = null,
        array $paths = self::PROTECTED_PATHS
    ): array {
        $file = self::locateFile($name, $storageConfig);
        if ($file === null) {
            return [];
        }

        // fail closed: an existing file that cannot be read must not disable the placeholder protection
        try {
            $data = Yaml::parseFile($file);
        } catch (Exception $e) {
            throw new ApiKeyConfigurationReadException('The API key configuration file could not be read.', 0, $e);
        }
        if (!is_array($data)) {
            throw new ApiKeyConfigurationReadException('The API key configuration file could not be read.');
        }

        $configuration = $data['pimcore_data_hub']['configurations'][$name] ?? [];
        $placeholders = [];
        foreach ($paths as $path) {
            $raw = self::normalize(self::getValue(is_array($configuration) ? $configuration : [], $path));
            foreach ($raw as $entry) {
                if (self::isPlaceholder($entry)) {
                    $placeholders[$path] = $raw;

                    break;
                }
            }
        }

        return $placeholders;
    }

    /**
     * Reads a value at a dot-separated path, null when any step is missing.
     */
    public static function getValue(array $configuration, string $path): mixed
    {
        $value = $configuration;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Writes a value at a dot-separated path and returns the configuration.
     */
    public static function setValue(array $configuration, string $path, mixed $value): array
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $target = &$configuration;
        foreach ($segments as $segment) {
            if (!isset($target[$segment]) || !is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target[$last] = $value;

        return $configuration;
    }

    private static function locateFile(?string $name, ?array $storageConfig): ?string
    {
        if ($name === null || $name === '' || preg_match('/[\/\\\\]|\.\./', $name) === 1) {
            return null;
        }

        $storageConfig ??= Pimcore::getContainer()->getParameter('pimcore_data_hub')['config_location']['data_hub'];
        $writeTarget = $storageConfig['write_target'] ?? [];
        if (($writeTarget['type'] ?? null) !== LocationAwareConfigRepository::LOCATION_SYMFONY_CONFIG) {
            return null;
        }

        $file = rtrim((string) ($writeTarget['options']['directory'] ?? ''), '/\\') . '/' . $name . '.yaml';

        return is_file($file) ? $file : null;
    }

    /**
     * Replaces env-backed resolved values of one path in a configuration array with their on-disk placeholders.
     */
    public static function mask(array $configuration, ?array $raw, string $path = self::API_KEY_PATH): array
    {
        if ($raw === null) {
            return $configuration;
        }

        $value = self::getValue($configuration, $path);
        $resolved = self::normalize($value);
        if (count($resolved) !== count($raw)) {
            return self::setValue($configuration, $path, $raw);
        }

        foreach ($raw as $index => $entry) {
            if (self::isPlaceholder($entry)) {
                $resolved[$index] = $entry;
            }
        }

        return self::setValue($configuration, $path, is_array($value) ? $resolved : $resolved[0]);
    }

    /**
     * Masks every path of a `readAllPlaceholders()` result in a configuration array.
     *
     * @param array<string, array> $placeholders
     */
    public static function maskAll(array $configuration, array $placeholders): array
    {
        foreach ($placeholders as $path => $raw) {
            $configuration = self::mask($configuration, $raw, (string) $path);
        }

        return $configuration;
    }

    /**
     * Maps the posted values of every protected path with `mapPosted()`, against the placeholders of the
     * configuration's own file and the values the stored configuration resolves to.
     *
     * @param array<string, array> $placeholders result of `readAllPlaceholders()`
     *
     * @throws InvalidArgumentException when a posted value holds a placeholder the file does not declare
     */
    public static function mapPostedAll(array $posted, array $placeholders, array $resolvedConfiguration): array
    {
        foreach (self::PROTECTED_PATHS as $path) {
            $value = self::getValue($posted, $path);
            if ($value === null) {
                continue;
            }

            $mapped = self::mapPosted(
                self::normalize($value),
                $placeholders[$path] ?? null,
                self::normalize(self::getValue($resolvedConfiguration, $path))
            );
            $posted = self::setValue($posted, $path, self::sameShape($value, $mapped));
        }

        return $posted;
    }

    /**
     * Puts the on-disk placeholders of every path of a `readAllPlaceholders()` result back before writing.
     *
     * @param array<string, array> $placeholders
     *
     * @throws InvalidArgumentException when a path's lists do not pair and its values differ from the resolved ones
     */
    public static function restoreAll(array $data, array $placeholders, array $resolvedConfiguration): array
    {
        foreach ($placeholders as $path => $raw) {
            $value = self::getValue($data, (string) $path);
            $keys = self::restore(
                self::normalize($value),
                $raw,
                self::normalize(self::getValue($resolvedConfiguration, (string) $path))
            );
            if ($value === null && $keys === []) {
                continue;
            }
            $data = self::setValue($data, (string) $path, self::sameShape($value, $keys));
        }

        return $data;
    }

    /**
     * A single value stays a single value (an empty one stays as it was), a list stays a list.
     */
    private static function sameShape(mixed $original, array $list): mixed
    {
        if (is_array($original)) {
            return $list;
        }

        if ($list === []) {
            return $original;
        }

        return count($list) === 1 ? $list[0] : $list;
    }

    /**
     * Maps posted keys equal to one of the configuration's own placeholders to the resolved value.
     *
     * @throws InvalidArgumentException when a posted key holds any other placeholder
     */
    public static function mapPosted(array $posted, ?array $raw, array $resolved): array
    {
        $posted = array_values($posted);
        $resolved = array_values($resolved);

        if ($raw !== null && count($raw) !== count($resolved)) {
            if ($posted !== $raw) {
                throw new InvalidArgumentException(self::ERROR_FOREIGN_PLACEHOLDER);
            }

            return $resolved;
        }

        foreach ($posted as $index => $entry) {
            if (!self::isPlaceholder($entry)) {
                continue;
            }

            $rawIndex = $raw === null ? false : array_search($entry, $raw, true);
            if ($rawIndex === false || !array_key_exists($rawIndex, $resolved)) {
                throw new InvalidArgumentException(self::ERROR_FOREIGN_PLACEHOLDER);
            }
            $posted[$index] = $resolved[$rawIndex];
        }

        return $posted;
    }

    /**
     * Puts the on-disk placeholders back in place of their resolved values before writing.
     *
     * @throws InvalidArgumentException when the lists do not pair and the keys differ from the resolved list
     */
    public static function restore(array $keys, ?array $raw, array $resolved): array
    {
        $keys = array_values($keys);
        $resolved = array_values($resolved);

        if ($raw === null) {
            return $keys;
        }

        // unpaired lists: never write anything but the unchanged on-disk list
        if (count($raw) !== count($resolved)) {
            if ($keys !== $resolved) {
                throw new InvalidArgumentException(self::ERROR_FOREIGN_PLACEHOLDER);
            }

            return $raw;
        }

        return self::restorePaired($keys, $raw, $resolved);
    }

    private static function restorePaired(array $keys, array $raw, array $resolved): array
    {
        $restored = [];
        foreach ($raw as $index => $entry) {
            if (self::isPlaceholder($entry) && isset($keys[$index])
                && ($keys[$index] === $resolved[$index] || $keys[$index] === $entry)) {
                $keys[$index] = $entry;
                $restored[$index] = true;
            }
        }

        // a moved env-backed key must never be written resolved
        foreach ($keys as $index => $key) {
            if (isset($restored[$index])) {
                continue;
            }
            foreach ($raw as $rawIndex => $entry) {
                if (self::isPlaceholder($entry) && $key === $resolved[$rawIndex]) {
                    $keys[$index] = $entry;

                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * @throws InvalidArgumentException when a protected value of the configuration contains a placeholder
     */
    public static function assertNoPlaceholders(array $configuration): void
    {
        foreach (self::PROTECTED_PATHS as $path) {
            foreach (self::normalize(self::getValue($configuration, $path)) as $entry) {
                if (self::isPlaceholder($entry)) {
                    throw new InvalidArgumentException(self::ERROR_FOREIGN_PLACEHOLDER);
                }
            }
        }
    }

    public static function normalize(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return array_values(is_array($value) ? $value : [$value]);
    }

    private static function isPlaceholder(mixed $value): bool
    {
        return is_string($value) && str_contains($value, self::PLACEHOLDER_MARKER);
    }
}
