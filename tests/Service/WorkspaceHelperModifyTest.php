<?php

declare(strict_types=1);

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
        if ($c !== null) {
            $this->assertSame(['/scope/in'], $this->paths($c));
        } else {
            $this->assertNull($c);
        }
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
}
