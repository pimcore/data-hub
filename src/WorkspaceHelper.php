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

namespace Pimcore\Bundle\DataHubBundle;

use Pimcore\Bundle\DataHubBundle\Configuration\Workspace\Dao;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\PermissionEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\PermissionEvents;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\NotAllowedException;
use Pimcore\Cache;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Db;
use Pimcore\Db\Helper as DbHelper;
use Pimcore\Model\DataObject\OwnerAwareFieldInterface;
use Pimcore\Model\Element\ElementInterface;
use Pimcore\Model\Element\Service;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class WorkspaceHelper
{
    const MODIFY_SPACE_OBJECT = 'object';

    const MODIFY_SPACE_ASSET = 'asset';

    const MODIFY_SPACE_DOCUMENT = 'document';

    const MODIFY_TYPE_REPLACE = 'replace';

    const MODIFY_TYPE_DELETE = 'delete';

    private const PERMISSION_DELETE = 'delete';

    /**
     * @param array<string, mixed> $workspaces
     * @param array<int, array{type: string, path: string}>|null $unresolved filled with the type and the path of each
     *                                            configured path that no element has (such a workspace is dropped)
     *
     * @param-out array<int, array{type: string, path: string}> $unresolved
     *
     * @return array<string, mixed>
     */
    public static function cleanupWorkspaces(array $workspaces, ?array &$unresolved = null): array
    {
        $unresolved = [];

        foreach ($workspaces as $type => &$spaces) {
            if (!is_array($spaces)) {
                continue;
            }

            foreach ($spaces as $spaceIndex => $space) {
                $element = Service::getElementByPath($type, $space['cpath']);
                if ($element instanceof ElementInterface) {
                    continue;
                }

                $unresolved[] = ['type' => (string) $type, 'path' => (string) $space['cpath']];
                unset($spaces[$spaceIndex]);
            }

            $spaces = array_values($spaces); // reset array keys
        }

        return $workspaces;
    }

    /**
     * @param string        $spaceType
     * @param string        $modificationType
     * @param string        $searchValue
     * @param string|null   $replaceValue
     *
     * @return Configuration|void
     */
    public static function modifyWorkspaceRowByType(Configuration $configurationEntity, $spaceType, $modificationType, $searchValue, $replaceValue)
    {
        $changed = false;

        $configuration = $configurationEntity->getConfiguration();
        if (!isset($configuration['workspaces']) || !is_array($configuration['workspaces'])) {
            return;
        }

        $workspaces = $configuration['workspaces'];
        if (!isset($workspaces[$spaceType])) {
            return;
        }

        $spaces = $workspaces[$spaceType];
        if (!is_array($spaces)) {
            return;
        }

        foreach ($spaces as $spaceIndex => &$space) {
            if (!isset($space['cpath'])) {
                continue;
            }

            $cPath = $space['cpath'];
            $cTrailingPath = sprintf('%s/', $space['cpath']);
            $cTrailingSearchValue = sprintf('%s/', $searchValue);
            $cTrailingReplaceValue = sprintf('%s/', $replaceValue);

            if ($cPath === $searchValue) {

                // it's the element itself
                $changed = true;

                if ($modificationType === self::MODIFY_TYPE_REPLACE) {
                    $space['cpath'] = $replaceValue;
                } elseif ($modificationType === self::MODIFY_TYPE_DELETE) {
                    unset($spaces[$spaceIndex]);
                    $spaces = array_values($spaces); // reset array keys
                }
            } elseif (str_starts_with($cTrailingPath, $cTrailingSearchValue)) {

                // it's a sub element
                $changed = true;

                if ($modificationType === self::MODIFY_TYPE_REPLACE) {
                    // only the leading path of the element changed, repeated segments further down stay as they are
                    $space['cpath'] = $cTrailingReplaceValue . substr($space['cpath'], strlen($cTrailingSearchValue));
                } elseif ($modificationType === self::MODIFY_TYPE_DELETE) {
                    unset($spaces[$spaceIndex]);
                    $spaces = array_values($spaces); // reset array keys
                }
            }
        }

        if ($changed === false) {
            return;
        }

        $workspaces[$spaceType] = $spaces;
        $configuration['workspaces'] = $workspaces;

        $configurationEntity->setConfiguration($configuration);

        return $configurationEntity;
    }

    /**
     * Lets the workspace rows of all configurations follow an element whose path changed (or was deleted), straight
     * in the database. They must not depend on the stored configuration: where that is not written (or not read
     * back), it still holds the old paths.
     *
     * @internal
     *
     * @param string      $spaceType one of the MODIFY_SPACE_* constants
     * @param string|null $newPath   the new path of the element, null when it was deleted
     * @param Configuration[] $configurations the configurations whose permission caches are dropped afterwards
     *
     * @throws \Exception
     */
    public static function updateWorkspaceRows(
        string $spaceType,
        int $elementId,
        string $oldPath,
        ?string $newPath,
        array $configurations
    ): void {
        $table = match ($spaceType) {
            self::MODIFY_SPACE_OBJECT => Dao::TABLE_NAME_DATAOBJECT,
            self::MODIFY_SPACE_ASSET => Dao::TABLE_NAME_ASSET,
            self::MODIFY_SPACE_DOCUMENT => Dao::TABLE_NAME_DOCUMENT,
            default => throw new \InvalidArgumentException('Unknown workspace type ' . $spaceType),
        };

        $db = Db::get();
        $oldFolder = rtrim($oldPath, '/') . '/';
        $below = DbHelper::escapeLike($oldFolder) . '%';

        // cpath is case and accent insensitive, element paths are not: the folder is matched byte-exact (LIKE)
        if ($newPath === null) {
            $affected = (int) $db->executeStatement(
                'DELETE FROM ' . $table . ' WHERE cid = :cid OR cpath LIKE BINARY :below',
                ['cid' => $elementId, 'below' => $below]
            );
        } else {
            $affected = (int) $db->executeStatement(
                'UPDATE ' . $table . ' SET cpath = :newPath WHERE cid = :cid',
                ['newPath' => $newPath, 'cid' => $elementId]
            );
            // only the leading folder changes, repeated segments further down stay as they are
            $affected += (int) $db->executeStatement(
                'UPDATE ' . $table . ' SET cpath = CONCAT(:newFolder, SUBSTRING(cpath, :offset))'
                . ' WHERE cpath LIKE BINARY :below',
                [
                    'newFolder' => rtrim($newPath, '/') . '/',
                    'offset' => mb_strlen($oldFolder, 'UTF-8') + 1,
                    'below' => $below,
                ]
            );
        }

        if ($affected === 0) {
            return;
        }

        foreach ($configurations as $configuration) {
            self::clearLookupTables($configuration);
        }
    }

    /**
     * @param array         $workspaces
     *
     * @throws \Exception
     */
    public static function saveWorkspaces(Configuration $config, $workspaces)
    {
        $db = Db::get();
        $db->delete(Dao::TABLE_NAME_DOCUMENT, ['configuration' => $config->getName()]);
        $db->delete(Dao::TABLE_NAME_ASSET, ['configuration' => $config->getName()]);
        $db->delete(Dao::TABLE_NAME_DATAOBJECT, ['configuration' => $config->getName()]);

        if (is_array($workspaces)) {
            foreach ($workspaces as $type => $spaces) {
                foreach ($spaces as $space) {
                    $element = \Pimcore\Model\Element\Service::getElementByPath($type, $space['cpath']);
                    if ($element) {
                        $className = '\\Pimcore\\Bundle\\DataHubBundle\\Configuration\\Workspace\\' . \Pimcore\Model\Element\Service::getBaseClassNameForElement($type);
                        /** @var Configuration\Workspace\AbstractWorkspace $workspace */
                        $workspace = new $className();
                        $workspace->setValues($space);

                        $workspace->setConfiguration($config->getName());
                        $workspace->setCid($element->getId());
                        $workspace->setCpath($element->getRealFullPath());
                        $workspace->save();
                    }
                }
            }
        }
        self::clearLookupTables($config);
    }

    /**
     *
     * @return array
     *
     * @throws \Exception
     */
    public static function loadWorkspaces(Configuration $configuration)
    {
        $workspaces = [];
        $types = ['document', 'asset', 'object'];
        $db = Db::get();

        foreach ($types as $type) {
            $workspaces[$type] = [];

            $className = '\\Pimcore\\Bundle\\DataHubBundle\\Configuration\\Workspace\\' . \Pimcore\Model\Element\Service::getBaseClassNameForElement($type);
            $result = $db->fetchAllAssociative('SELECT * FROM plugin_datahub_workspaces_' . $type . ' WHERE configuration = ?', [$configuration->getName()]);
            foreach ($result as $row) {
                $workspace = new $className();
                $workspace->setValues($row);
                $workspaces[$type][] = $workspace;
            }
        }

        return $workspaces;
    }

    /**
     *
     * @throws \Exception
     */
    public static function deleteConfiguration(Configuration $config)
    {
        $db = Db::get();

        $db->delete(Dao::TABLE_NAME_DOCUMENT, ['configuration' => $config->getName()]);
        $db->delete(Dao::TABLE_NAME_ASSET, ['configuration' => $config->getName()]);
        $db->delete(Dao::TABLE_NAME_DATAOBJECT, ['configuration' => $config->getName()]);

        self::clearLookupTables($config);
    }

    /**
     * @param ElementInterface|OwnerAwareFieldInterface $element
     * @param string $type
     *
     * @return bool
     *
     * @throws NotAllowedException
     */
    public static function checkPermission($element, $type)
    {
        $context = RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        /** @var Configuration $configuration */
        $configuration = $context['configuration'];

        if ($configuration->skipPermisssionCheck()) {
            return true;
        }

        $event = new PermissionEvent($element, $type);
        /** @var EventDispatcher $eventDispatcher */
        $eventDispatcher = \Pimcore::getContainer()->get('event_dispatcher');
        $eventDispatcher->dispatch($event, PermissionEvents::PRE_CHECK);
        if (!$event->isGranted() && PimcoreDataHubBundle::getNotAllowedPolicy() === PimcoreDataHubBundle::NOT_ALLOWED_POLICY_EXCEPTION) {
            throw new ClientSafeException('access for '.  $element->getFullPath() . ' denied');
        }

        $isAllowed = self::isAllowed($element, $configuration, $type);
        if (!$isAllowed && PimcoreDataHubBundle::getNotAllowedPolicy() === PimcoreDataHubBundle::NOT_ALLOWED_POLICY_EXCEPTION) {
            throw self::accessDenied($element, $type);
        }

        return $isAllowed;
    }

    /**
     * Deleting an element removes everything below it: besides the 'delete' permission on the element itself,
     * every workspace below it has to grant 'delete' as well.
     *
     * @internal
     *
     * @throws NotAllowedException
     * @throws \Exception
     */
    public static function checkDeletePermission(ElementInterface $element): bool
    {
        if (!self::checkPermission($element, self::PERMISSION_DELETE)) {
            return false;
        }

        /** @var Configuration $configuration */
        $configuration = RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)['configuration'];

        $isAllowed = $configuration->skipPermisssionCheck() || !self::isDeleteWithheldBelow($element, $configuration);
        $throws = PimcoreDataHubBundle::getNotAllowedPolicy() === PimcoreDataHubBundle::NOT_ALLOWED_POLICY_EXCEPTION;
        if (!$isAllowed && $throws) {
            throw self::accessDenied($element, self::PERMISSION_DELETE);
        }

        return $isAllowed;
    }

    private static function isDeleteWithheldBelow(ElementInterface $element, Configuration $configuration): bool
    {
        $path = rtrim($element->getRealFullPath(), '/') . '/';

        foreach (self::fetchLookupTable(Service::getElementType($element), $configuration) as $row) {
            if (str_starts_with($row['cpath'], $path) && $row[self::PERMISSION_DELETE] != 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ElementInterface|OwnerAwareFieldInterface $element
     */
    private static function accessDenied($element, string $type): ClientSafeException
    {
        $subject = Service::getElementType($element) . ' ' . $element->getFullPath();

        return new ClientSafeException($type . ' access for ' . $subject . ' denied');
    }

    /**
     * @internal
     *
     * @param ElementInterface|OwnerAwareFieldInterface|null $element
     *
     * @return bool
     */
    public static function isAllowed($element, Configuration $configuration, string $type)
    {
        if (!$element) {
            return false;
        }

        $elementType = Service::getElementType($element);
        // collect properties via parent - ids
        $parentIds = [1];

        $parent = $element->getParent();
        if ($parent) {
            while ($parent) {
                $parentIds[] = $parent->getId();
                $parent = $parent->getParent();
            }
        }
        if ($element->getId()) {
            $parentIds[] = $element->getId();
        }

        $lookupTable = self::fetchLookupTable($elementType, $configuration);
        $workspace = self::findMostSpecificWorkspace($lookupTable, $parentIds);
        if ($workspace !== null && $workspace[$type] === 1) {
            return true;
        }

        // the parent folders of a readable workspace are readable
        if ($type === 'read') {
            $path = rtrim($element->getRealFullPath(), '/') . '/';

            foreach ($lookupTable as $row) {
                if (str_starts_with($row['cpath'], $path) && $row[$type] == 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Of the workspaces on the given element ids the one with the longest path, it alone decides each right.
     *
     * @param array<int, array<string, mixed>> $lookupTable
     * @param int[] $elementIds
     */
    private static function findMostSpecificWorkspace(array $lookupTable, array $elementIds): ?array
    {
        $workspaces = array_intersect_key($lookupTable, array_flip($elementIds));
        usort($workspaces, static fn (array $a, array $b): int => strlen($b['cpath']) <=> strlen($a['cpath']));

        return $workspaces[0] ?? null;
    }

    private static function fetchLookupTable(string $elementType, Configuration $configuration): array
    {
        $cacheKey = self::getLookupCacheKey($elementType, $configuration);
        if (RuntimeCache::isRegistered($cacheKey)) {
            return RuntimeCache::load($cacheKey);
        }

        $cache = Cache::load($cacheKey);
        if ($cache !== false) {
            RuntimeCache::save($cache, $cacheKey);

            return $cache;
        }

        $db = Db::get();
        $sql = 'SELECT cid, cpath, `create`, `read`, `update`, `delete` FROM plugin_datahub_workspaces_' . $elementType . ' WHERE configuration = ?';
        $rows = $db->fetchAllAssociative($sql, [$configuration->getName()]);

        $lookupTable = [];
        foreach ($rows as $row) {
            $lookupTable[$row['cid']] = $row;
        }

        RuntimeCache::save($lookupTable, $cacheKey);
        Cache::save($lookupTable, $cacheKey, self::getCacheTags($configuration));

        return $lookupTable;
    }

    private static function getLookupCacheKey(string $elementType, Configuration $configuration): string
    {
        return 'datahub_workspace_permissions_' . $configuration->getName() . '_' . $elementType;
    }

    /**
     * Drops the cached workspace rows, including the ones already read by the current process.
     */
    private static function clearLookupTables(Configuration $configuration): void
    {
        foreach ([self::MODIFY_SPACE_ASSET, self::MODIFY_SPACE_DOCUMENT, self::MODIFY_SPACE_OBJECT] as $elementType) {
            $cacheKey = self::getLookupCacheKey($elementType, $configuration);
            if (RuntimeCache::isRegistered($cacheKey)) {
                RuntimeCache::getInstance()->offsetUnset($cacheKey);
            }
        }

        Cache::clearTags(self::getCacheTags($configuration));
    }

    private static function getCacheTags(Configuration $configuration): array
    {
        return ['datahub_workspace_permissions_'. $configuration->getName()];
    }
}
