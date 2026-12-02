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

namespace Pimcore\Bundle\DataHubBundle\Tests\GraphQL;

use Codeception\Test\Unit;
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetTypeEvents;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\AssetTypeFieldsEvent;
use Pimcore\Bundle\DataHubBundle\GraphQL\AssetType\AssetType;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Cache\RuntimeCache;

/**
 * Listeners of the asset type fields event extend the GraphQL `asset` type; core fields stay as they are.
 */
class AssetTypeFieldsEventTest extends Unit
{
    use ServiceStubTrait;

    private mixed $backupContext = null;

    /**
     * @var list<callable>
     */
    private array $listeners = [];

    protected function _before(): void
    {
        $this->extractDataCalls = [];
        $this->backupContext = RuntimeCache::isRegistered(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            ? RuntimeCache::get(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY)
            : null;
        RuntimeCache::getInstance()->offsetUnset(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
    }

    protected function _after(): void
    {
        foreach ($this->listeners as $listener) {
            $this->dispatcher()->removeListener(AssetTypeEvents::FIELDS, $listener);
        }
        $this->listeners = [];

        if ($this->backupContext !== null) {
            RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, $this->backupContext);
        } else {
            RuntimeCache::getInstance()->offsetUnset(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        }
    }

    public function testTypeHasOnlyCoreFieldsWithoutListener(): void
    {
        $fields = $this->buildType()->getFields();

        $this->assertArrayHasKey('metadata', $fields);
        $this->assertArrayHasKey('fullpath', $fields);
        $this->assertArrayNotHasKey('extraField', $fields);
    }

    public function testListenerAddsAField(): void
    {
        $coreFieldNames = array_keys($this->buildType()->getFields());

        $this->listen(static function (AssetTypeFieldsEvent $event): void {
            $event->addField('extraField', [
                'type' => Type::string(),
                'args' => ['language' => ['type' => Type::string()]],
                'resolve' => static fn () => 'extra',
            ]);
        });

        $type = $this->buildType();
        $fields = $type->getFields();

        $this->assertArrayHasKey('extraField', $fields);
        $this->assertSame('String', (string) $fields['extraField']->getType());
        $this->assertSame('language', $fields['extraField']->args[0]->name);
        $this->assertSame(
            $coreFieldNames,
            array_values(array_diff(array_keys($fields), ['extraField'])),
            'core fields stay untouched'
        );
    }

    public function testListenerCannotReplaceACoreField(): void
    {
        $this->listen(function (AssetTypeFieldsEvent $event): void {
            $this->assertTrue($event->hasField('metadata'));
            $event->addField('metadata', Type::string());
        });

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already has a field "metadata"');

        $this->buildType()->getFields();
    }

    public function testEventCarriesTheConfigurationOfTheEndpoint(): void
    {
        $configuration = new Configuration('graphql', '/1', 'asset-type-fields-event-test');
        RuntimeCache::set(
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            ['clientname' => 'asset-type-fields-event-test', 'configuration' => $configuration]
        );

        $received = [];
        $this->listen(static function (AssetTypeFieldsEvent $event) use (&$received): void {
            $received[] = $event->getConfiguration();
        });

        $this->buildType()->getFields();

        $this->assertSame([$configuration], $received);
    }

    public function testConfigurationIsNullOutsideOfAnEndpointRequest(): void
    {
        $received = [false];
        $this->listen(static function (AssetTypeFieldsEvent $event) use (&$received): void {
            $received = [$event->getConfiguration()];
        });

        $this->buildType()->getFields();

        $this->assertSame([null], $received);
    }

    public function testFieldsAreResolvedWhenTheSchemaIsUsedNotWhenTheTypeIsBuilt(): void
    {
        $received = [];
        $this->listen(static function (AssetTypeFieldsEvent $event) use (&$received): void {
            $received[] = $event->getConfiguration();
        });

        // services need the type while the container boots, before an endpoint request sets its context
        $type = $this->buildType();
        $this->assertSame([], $received);

        $configuration = new Configuration('graphql', '/1', 'asset-type-fields-event-test');
        RuntimeCache::set(
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            ['clientname' => 'asset-type-fields-event-test', 'configuration' => $configuration]
        );
        $type->getFields();
        $type->getFields();

        $this->assertSame([$configuration], $received, 'dispatched once, with the endpoint that is known by then');
    }

    public function testEachEndpointGetsItsOwnFieldsFromTheSharedTypeInstance(): void
    {
        $this->listen(static function (AssetTypeFieldsEvent $event): void {
            if ($event->getConfiguration()?->getName() === 'endpoint-with-extra') {
                $event->addField('extraField', Type::string());
            }
        });

        // one instance serves the schemas of all endpoints, like the factory's registry does in a long-running process
        $type = $this->buildType();
        $withExtra = $this->configuration('endpoint-with-extra');
        $without = $this->configuration('endpoint-without-extra');

        $this->serve($withExtra);
        $this->assertArrayHasKey('extraField', $type->getFields());
        $this->assertTrue($type->hasField('extraField'));
        $this->assertSame('extraField', $type->getField('extraField')->getName());

        $this->serve($without);
        $this->assertArrayNotHasKey('extraField', $type->getFields(), 'the first endpoint does not decide');
        $this->assertFalse($type->hasField('extraField'));
        $this->assertNull($type->findField('extraField'));
        $this->assertNotContains('extraField', $type->getFieldNames());
        $this->assertContains('metadata', $type->getFieldNames());

        $this->serve($withExtra);
        $this->assertArrayHasKey('extraField', $type->getFields());
    }

    public function testFieldsOfAnEndpointAreResolvedOnceWhileItIsServed(): void
    {
        $calls = 0;
        $this->listen(static function () use (&$calls): void {
            ++$calls;
        });

        $type = $this->buildType();
        $this->serve($this->configuration('endpoint-a'));
        $type->getFields();
        $type->findField('metadata');
        $type->hasField('metadata');

        $this->assertSame(1, $calls);
    }

    private function configuration(string $name): Configuration
    {
        return new Configuration('graphql', '/1', $name);
    }

    private function serve(Configuration $configuration): void
    {
        RuntimeCache::set(
            PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY,
            ['clientname' => $configuration->getName(), 'configuration' => $configuration]
        );
    }

    private function buildType(): AssetType
    {
        // built directly: the factory keeps one instance per process, which would hide listeners added later
        return new AssetType($this->createServiceStub());
    }

    private function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
        $this->dispatcher()->addListener(AssetTypeEvents::FIELDS, $listener);
    }

    private function dispatcher(): \Symfony\Component\EventDispatcher\EventDispatcherInterface
    {
        return \Pimcore::getContainer()->get('event_dispatcher');
    }
}
