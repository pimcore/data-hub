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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;

class WorkspaceHelperModifyTest extends Unit
{
    private function config(string $type, array $paths): Configuration
    {
        $spaces = [];
        foreach ($paths as $p) {
            $spaces[] = ['cpath' => $p, 'read' => true];
        }

        return new Configuration($type, '', 'ws-test-' . $type, ['workspaces' => ['object' => $spaces]]);
    }

    private function paths(?Configuration $c): array
    {
        $this->assertNotNull($c);

        return array_column($c->getConfiguration()['workspaces']['object'], 'cpath');
    }

    public function testWebhookDeleteKeepsLastEntry(): void
    {
        $c = WorkspaceHelper::modifyWorkspaceRowByType(
            $this->config('webhook', ['/scope/in']),
            WorkspaceHelper::MODIFY_SPACE_OBJECT,
            WorkspaceHelper::MODIFY_TYPE_DELETE,
            '/scope/in',
            null
        );
        $this->assertInstanceOf(Configuration::class, $c);
        $this->assertSame(['/scope/in'], $this->paths($c));
    }

    public function testGraphqlDeleteRemovesEntry(): void
    {
        $c = WorkspaceHelper::modifyWorkspaceRowByType(
            $this->config('graphql', ['/scope/in']),
            WorkspaceHelper::MODIFY_SPACE_OBJECT,
            WorkspaceHelper::MODIFY_TYPE_DELETE,
            '/scope/in',
            null
        );
        $this->assertSame([], $this->paths($c));
    }

    public function testDeleteUsesFolderBoundary(): void
    {
        $c = WorkspaceHelper::modifyWorkspaceRowByType(
            $this->config('graphql', ['/a', '/a/b', '/ab', '/x/a/b']),
            WorkspaceHelper::MODIFY_SPACE_OBJECT,
            WorkspaceHelper::MODIFY_TYPE_DELETE,
            '/a',
            null
        );
        $this->assertSame(['/ab', '/x/a/b'], $this->paths($c));
    }

    public function testReplaceOnlyLeadingPrefix(): void
    {
        $c = WorkspaceHelper::modifyWorkspaceRowByType(
            $this->config('graphql', ['/a/b', '/x/a/b', '/a/a/b']),
            WorkspaceHelper::MODIFY_SPACE_OBJECT,
            WorkspaceHelper::MODIFY_TYPE_REPLACE,
            '/a',
            '/c'
        );
        $this->assertSame(['/c/b', '/x/a/b', '/c/a/b'], $this->paths($c));
    }

    public function testDeleteConsecutiveSubEntries(): void
    {
        $c = WorkspaceHelper::modifyWorkspaceRowByType(
            $this->config('graphql', ['/a/1', '/a/2', '/a/3', '/keep']),
            WorkspaceHelper::MODIFY_SPACE_OBJECT,
            WorkspaceHelper::MODIFY_TYPE_DELETE,
            '/a',
            null
        );
        $this->assertSame(['/keep'], $this->paths($c));
    }

    public function testCleanupKeepsUnresolvedEntriesForNonGraphql(): void
    {
        $ws = ['object' => [['cpath' => '/does/not/exist-ws-test', 'read' => true]]];

        foreach (['webhook', 'fileExport'] as $type) {
            $this->assertSame($ws, WorkspaceHelper::cleanupWorkspaces($ws, $unresolved, $type));
        }
    }

    public function testCleanupRemovesUnresolvedEntriesForGraphql(): void
    {
        $ws = ['object' => [['cpath' => '/does/not/exist-ws-test', 'read' => true]]];

        $this->assertSame(['object' => []], WorkspaceHelper::cleanupWorkspaces($ws, $unresolved, 'graphql'));
        $this->assertSame(['object' => []], WorkspaceHelper::cleanupWorkspaces($ws, $unresolved, null));
    }
}
