<?php

declare(strict_types=1);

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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL\Resolver;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Symfony\Component\EventDispatcher\EventDispatcher;

class TranslationGetterTest extends Unit
{
    public function testSqlSyntaxInDomainIsRejected(): void
    {
        $resolver = new QueryType(new EventDispatcher());

        $this->expectException(ClientSafeException::class);
        $resolver->resolveTranslationGetter(null, [
            'key' => 'admin',
            'domain' => 'messages AS t WHERE 1=0 UNION SELECT 1',
        ]);
    }

    public function testStackedStatementInDomainIsRejected(): void
    {
        $resolver = new QueryType(new EventDispatcher());

        $this->expectException(ClientSafeException::class);
        $resolver->resolveTranslationGetter(null, [
            'key' => 'admin',
            'languages' => 'en',
            'domain' => 'messages; DELETE FROM cache_items; SELECT * FROM translations_messages',
        ]);
    }

    public function testUnregisteredDomainIsRejectedWithoutEcho(): void
    {
        $resolver = new QueryType(new EventDispatcher());

        try {
            $resolver->resolveTranslationGetter(null, ['key' => 'admin', 'domain' => 'doesnotexist']);
            $this->fail('Expected ClientSafeException');
        } catch (ClientSafeException $e) {
            $this->assertStringNotContainsString('doesnotexist', $e->getMessage());
        }
    }

    public function testEmptyStringDomainIsRejected(): void
    {
        $resolver = new QueryType(new EventDispatcher());

        $this->expectException(ClientSafeException::class);
        $resolver->resolveTranslationGetter(null, ['key' => 'admin', 'domain' => '']);
    }

    public function testNullDomainFallsBackToDefault(): void
    {
        $resolver = new QueryType(new EventDispatcher());
        $key = 'datahub-nonexistent-key-' . uniqid();

        $this->assertSame([], $resolver->resolveTranslationGetter(null, ['key' => $key, 'domain' => null]));
    }

    public function testDefaultAndMessagesDomainStillWork(): void
    {
        $resolver = new QueryType(new EventDispatcher());
        $key = 'datahub-nonexistent-key-' . uniqid();

        $this->assertSame([], $resolver->resolveTranslationGetter(null, ['key' => $key]));
        $this->assertSame([], $resolver->resolveTranslationGetter(null, ['key' => $key, 'domain' => 'messages']));
    }
}
