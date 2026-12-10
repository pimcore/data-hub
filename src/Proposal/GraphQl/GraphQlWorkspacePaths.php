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

namespace Pimcore\Bundle\DataHubBundle\Proposal\GraphQl;

use function array_is_list;
use function ctype_digit;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use Pimcore\Model\Element\Service as ElementService;
use function sprintf;
use function strtolower;

/**
 * The save keeps a workspace only when its path resolves to an element and reads its path
 * without a guard, so a reviewed workspace on a missing path would vanish on approval. It hands
 * the flags to typed setters after the stored workspaces are deleted, so a flag of another type
 * fails the save half-way or is read as a different permission than the one reviewed.
 *
 * @internal
 */
final readonly class GraphQlWorkspacePaths
{
    private const array WORKSPACE_TYPES = ['document', 'asset', 'object'];

    private const array FLAGS = ['read', 'create', 'update', 'delete'];

    /**
     * @param array<string, mixed> $document
     *
     * @return list<string>
     */
    public function unresolved(array $document): array
    {
        $workspaces = $document['workspaces'] ?? [];
        if (!is_array($workspaces)) {
            return [
                'workspaces needs the workspace types keyed by type, e.g. {"object": [{"cpath": "/", "read": true}]}.',
            ];
        }

        $problems = [];
        foreach ($workspaces as $type => $entries) {
            if (!in_array($type, self::WORKSPACE_TYPES, true)) {
                $problems[] = sprintf(
                    'workspaces.%s is not a workspace type; use %s.',
                    $type,
                    implode(', ', self::WORKSPACE_TYPES),
                );

                continue;
            }

            // the editor maps over each type's entries, so anything but a list breaks the review
            if (!is_array($entries) || !array_is_list($entries)) {
                $problems[] = sprintf(
                    'workspaces.%s needs a list of entries, e.g. [{"cpath": "/", "read": true}].',
                    $type,
                );

                continue;
            }

            foreach ($entries as $index => $entry) {
                $problem = $this->unresolvedEntry((string) $type, $index, $entry);
                if ($problem !== null) {
                    $problems[] = $problem;
                }
            }
        }

        return $problems;
    }

    private function unresolvedEntry(string $type, int|string $index, mixed $entry): ?string
    {
        $path = is_array($entry) ? ($entry['cpath'] ?? null) : null;
        if (!is_string($path) || $path === '') {
            return sprintf(
                'workspaces.%s entry %s needs "cpath", the full path of the %s it grants.',
                $type,
                $index,
                $type,
            );
        }

        $mistyped = $this->mistypedKeys($entry);
        if ($mistyped !== []) {
            return sprintf(
                'workspaces.%s %s: %s. Send the flags as booleans, e.g. {"cpath": "%s", "read": true, '
                . '"create": false, "update": false, "delete": false}.',
                $type,
                $path,
                implode('; ', $mistyped),
                $path,
            );
        }

        if (ElementService::getElementByPath($type, $path) === null) {
            return sprintf(
                'workspaces.%s %s: no %s exists at this path, and a workspace on a missing '
                . 'path is dropped when the configuration is saved.',
                $type,
                $path,
                $type,
            );
        }

        return null;
    }

    /**
     * Keys are matched in any case: the save calls set<Key>() and PHP method names ignore case.
     *
     * @param array<array-key, mixed> $entry
     *
     * @return list<string>
     */
    private function mistypedKeys(array $entry): array
    {
        $mistyped = [];
        foreach ($entry as $key => $value) {
            $flag = strtolower((string) $key);
            if (in_array($flag, self::FLAGS, true) && !self::isFlag($value)) {
                $mistyped[] = sprintf('%s must be true or false', $key);
            } elseif ($flag === 'cid' && !self::isId($value)) {
                $mistyped[] = sprintf('%s must be the element id as an integer, or be left out', $key);
            }
        }

        return $mistyped;
    }

    /** what the bool setter reads as the flag shown: older saves store 0/1 */
    private static function isFlag(mixed $value): bool
    {
        return is_bool($value) || in_array($value, [0, 1, '0', '1'], true);
    }

    /** what the int setter reads as the same id: older saves store it as a digit string */
    private static function isId(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && ctype_digit($value));
    }
}
