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
 * Keeps API keys declared as `%env(...)%` in a configuration's own YAML file out of responses and
 * out of the written file. Only placeholders read from that file are ever paired (by index) with the
 * values already resolved in the loaded configuration; placeholders from request data are refused.
 *
 * @internal
 */
final class ApiKeyPlaceholderHelper
{
    private const ERROR_FOREIGN_PLACEHOLDER =
        'API key validation failed: environment placeholders can only be set in the configuration file.';

    private const PLACEHOLDER_MARKER = '%env(';

    /**
     * Returns the raw API key list of the configuration's own YAML file, or null when it holds no placeholder.
     */
    public static function readPlaceholders(?string $name, ?array $storageConfig = null): ?array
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
        if (!is_file($file)) {
            return null;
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

        $raw = self::normalize($data['pimcore_data_hub']['configurations'][$name]['security']['apikey'] ?? null);
        foreach ($raw as $entry) {
            if (self::isPlaceholder($entry)) {
                return $raw;
            }
        }

        return null;
    }

    /**
     * Replaces env-backed resolved keys in a configuration array with their on-disk placeholders.
     */
    public static function mask(array $configuration, ?array $raw): array
    {
        if ($raw === null) {
            return $configuration;
        }

        $value = $configuration['security']['apikey'] ?? null;
        $resolved = self::normalize($value);
        if (count($resolved) !== count($raw)) {
            $configuration['security']['apikey'] = $raw;

            return $configuration;
        }

        foreach ($raw as $index => $entry) {
            if (self::isPlaceholder($entry)) {
                $resolved[$index] = $entry;
            }
        }
        $configuration['security']['apikey'] = is_array($value) ? $resolved : $resolved[0];

        return $configuration;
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
     * @throws InvalidArgumentException when an API key of the configuration contains a placeholder
     */
    public static function assertNoPlaceholders(array $configuration): void
    {
        foreach (self::normalize($configuration['security']['apikey'] ?? null) as $entry) {
            if (self::isPlaceholder($entry)) {
                throw new InvalidArgumentException(self::ERROR_FOREIGN_PLACEHOLDER);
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
