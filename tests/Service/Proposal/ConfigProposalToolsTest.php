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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service\Proposal;

use function array_column;
use function array_map;
use Codeception\Test\Unit;
use function in_array;
use function json_decode;
use function mb_strlen;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\Mcp\ConfigProposalTools;
use Pimcore\Bundle\DataHubBundle\Proposal\StoredConfigurationsInterface;
use Pimcore\Bundle\DataHubBundle\Service\AdapterAvailabilityServiceInterface;
use Pimcore\Bundle\DataHubBundle\Utils\Constants\PermissionConstants;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalResolverInterface;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalResolverRegistry;
use Pimcore\Bundle\PimcoreAgentBundle\Proposal\ProposalWidgetEmitter;
use Pimcore\Bundle\PimcoreAgentBundle\Repository\AgentSessionRepository;
use Pimcore\Bundle\PimcoreAgentBundle\Security\BoundSessionReferenceResolver;
use Pimcore\Bundle\PimcoreAgentBundle\Service\AgentSessionServiceInterface;
use Pimcore\Bundle\PimcoreAgentBundle\Service\TaskContextResolverInterface;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Exception\InvalidMcpToolArgumentException;
use Pimcore\Bundle\StudioBackendBundle\Mcp\Tool\McpToolErrorHandlerInterface;
use Pimcore\Bundle\StudioBackendBundle\Security\Service\SecurityServiceInterface;
use Pimcore\Model\User;
use RuntimeException;
use function str_repeat;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The agent bundle is an optional peer, so these skip rather than fail where it is not installed.
 */
class ConfigProposalToolsTest extends Unit
{
    private const string TOOL = 'webhook_config_propose';

    private const string ORDER_HOOKS = 'Order hooks';

    private const string TOO_LONG = 'name is too long';

    private const string UNCHANGED = 'This leaves the webhook configuration "orders" exactly as it is';

    private const string NOT_AN_OBJECT = 'The configuration must be an object, or a JSON or YAML object string.';

    private const string SHOP = '/shop';

    private const string NEWS = '/news';

    private InMemoryStoredConfigurations $stored;

    /** @var list<array{string, string, array<string, mixed>, int}> */
    private array $recorded = [];

    private ?string $sessionId = 'session-1';

    private bool $adapterEnabled = true;

    protected function setUp(): void
    {
        if (!class_exists(ProposalWidgetEmitter::class) || !class_exists(CallToolResult::class)) {
            $this->markTestSkipped('The agent bundle or the MCP SDK is not installed.');
        }

        $this->stored = new InMemoryStoredConfigurations();
    }

    public function testWithoutTheDataHubConfigPermissionEveryToolIsDenied(): void
    {
        $tools = $this->tools($this->user([]));
        $policy = new RecordingConfigPolicy();

        foreach ([
            $tools->list($policy, self::TOOL),
            $tools->get($policy, self::TOOL, 'orders'),
            $tools->propose($policy, self::TOOL, 'orders', ['general' => ['active' => true]], null),
        ] as $result) {
            $this->assertSame(
                ['error' => 'Missing permission plugin_datahub_config', 'code' => 'permission_denied'],
                $this->payload($result, true),
            );
        }
        $this->assertSame([], $this->recorded);
    }

    public function testAFailingUserLookupIsADenial(): void
    {
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willThrowException(new RuntimeException('no token'));

        $result = $this->tools(null, $security)->list(new RecordingConfigPolicy(), self::TOOL);

        $this->assertSame('permission_denied', $this->payload($result, true)['code']);
    }

    public function testTheListShowsOnlyThisAdaptersConfigurationsTheUserMayRead(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['group' => 'shop', 'description' => self::ORDER_HOOKS, 'active' => 1],
            'eventsSchema' => ['events' => ['pimcore.dataobject.postUpdate']],
        ]));
        $this->stored->put($this->configuration('hidden', ['general' => []], allowed: []));
        $this->stored->put($this->configuration('products', ['general' => []], 'graphql'));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->list(new RecordingConfigPolicy(), self::TOOL);

        $this->assertSame(['configurations' => [[
            'name' => 'orders',
            'group' => 'shop',
            'description' => self::ORDER_HOOKS,
            'active' => true,
            'events' => ['pimcore.dataobject.postUpdate'],
        ]]], $this->payload($result));
    }

    public function testTheListLeavesWithheldPathsOut(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['group' => 'shop', 'description' => 'internal note', 'active' => true],
            'security' => ['method' => 'header'],
            'eventsSchema' => ['events' => ['pimcore.dataobject.postUpdate']],
        ]));
        $policy = new RecordingConfigPolicy(withheld: ['security', 'general.description']);

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->list($policy, self::TOOL);

        $this->assertSame('', $this->payload($result)['configurations'][0]['description']);
        $this->assertSame([[
            'general' => ['group' => 'shop', 'active' => true],
            'eventsSchema' => ['events' => ['pimcore.dataobject.postUpdate']],
        ]], $policy->summarized);
    }

    public function testAFailureWhileListingIsHandled(): void
    {
        $stored = $this->createStub(StoredConfigurationsInterface::class);
        $stored->method('all')->willThrowException(new RuntimeException('database gone'));
        $errors = $this->createMock(McpToolErrorHandlerInterface::class);
        $errors->expects($this->once())->method('handle')->willReturn('Something went wrong (ref 1).');

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]), null, $errors, $stored)
            ->list(new RecordingConfigPolicy(), self::TOOL);

        $this->assertSame(
            ['error' => 'Something went wrong (ref 1).', 'code' => 'internal_error'],
            $this->payload($result, true),
        );
    }

    public function testAFailureWhileReadingIsHandled(): void
    {
        $stored = $this->createStub(StoredConfigurationsInterface::class);
        $stored->method('find')->willThrowException(new RuntimeException('database gone'));
        $errors = $this->createMock(McpToolErrorHandlerInterface::class);
        $errors->expects($this->once())->method('handle')
            ->with($this->isInstanceOf(RuntimeException::class), self::TOOL, ['name' => 'orders'])
            ->willReturn('Something went wrong (ref 2).');

        $result = $this->tools($this->admin(), null, $errors, $stored)
            ->get(new RecordingConfigPolicy(), self::TOOL, 'orders');

        $this->assertSame('internal_error', $this->payload($result, true)['code']);
    }

    public function testAnArgumentErrorWhileProposingIsReportedAsSuch(): void
    {
        $stored = $this->createStub(StoredConfigurationsInterface::class);
        $stored->method('find')->willThrowException(new InvalidMcpToolArgumentException(self::TOO_LONG));
        $errors = $this->createStub(McpToolErrorHandlerInterface::class);
        $errors->method('handle')->willReturn(self::TOO_LONG);

        $result = $this->tools($this->admin(), null, $errors, $stored)
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['general' => []], null);

        $this->assertSame(
            ['error' => self::TOO_LONG, 'code' => 'invalid_request'],
            $this->payload($result, true),
        );
    }

    public function testGetLeavesWithheldPathsAndBookkeepingOut(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'apiKey' => 'secret', 'modificationDate' => 3, 'writeable' => true],
            'security' => ['method' => 'header'],
            'eventsSchema' => ['events' => []],
        ]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->get(new RecordingConfigPolicy(), self::TOOL, 'orders');

        $this->assertSame([
            'name' => 'orders',
            'configuration' => ['general' => ['active' => true], 'eventsSchema' => ['events' => []]],
            'withheld' => ['security', 'general.apiKey'],
        ], $this->payload($result));
    }

    public function testAnotherAdaptersOrAnUnreadableConfigurationIsNotFound(): void
    {
        $this->stored->put($this->configuration('products', ['general' => []], 'graphql'));
        $this->stored->put($this->configuration('hidden', ['general' => []], allowed: []));
        $tools = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]));

        foreach (['products', 'hidden', 'missing'] as $name) {
            $this->assertSame(
                'not_found',
                $this->payload($tools->get(new RecordingConfigPolicy(), self::TOOL, $name), true)['code'],
            );
        }
    }

    public function testAChangeIsRecordedAsTheStoredDocumentWithTheProposalFoldedIn(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'description' => 'old', 'apiKey' => 'secret', 'modificationDate' => 3],
            'eventsSchema' => ['events' => ['a']],
        ]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            [
                'general' => ['description' => 'new', 'name' => 'renamed', 'createDate' => 1],
                'eventsSchema' => ['events' => ['b']],
            ],
            'Subscribe to b',
        );

        $payload = $this->payload($result);
        $this->assertSame('orders', $payload['name']);
        $this->assertSame('Subscribe to b', $payload['widget']['summary']);
        $this->assertSame('config-widget', $payload['widget']['widgetType']);
        $this->assertSame([$payload['proposalId']], $payload['widget']['proposalIds']);

        $this->assertCount(1, $this->recorded);
        [$sessionId, $proposalId, $data, $userId] = $this->recorded[0];
        $this->assertSame('session-1', $sessionId);
        $this->assertSame($payload['proposalId'], $proposalId);
        $this->assertSame(7, $userId);
        $this->assertSame([
            'proposalType' => 'subject-update',
            'subjectType' => 'data-hub-webhook-config',
            'subjectRef' => 'orders',
            'subjectState' => [
                'general' => ['active' => true, 'description' => 'new', 'name' => 'orders', 'type' => 'webhooks'],
                'eventsSchema' => ['events' => ['b']],
            ],
            'label' => 'Proposed changes to the orders webhook configuration',
            'isNew' => false,
        ], $data);
    }

    public function testANewConfigurationIsProposedSwitchedOff(): void
    {
        $result = $this->tools($this->user([
            PermissionConstants::PLUGIN_DATA_HUB_CONFIG,
            PermissionConstants::PLUGIN_DATA_HUB_ADAPTER_PREFIX . 'webhooks',
        ]))->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', '{"general":{"description":"d"}}', null);

        $this->assertFalse($result->isError);
        $data = $this->recorded[0][2];
        $this->assertTrue($data['isNew']);
        $this->assertSame('A new orders webhook configuration', $data['label']);
        $this->assertSame(
            ['description' => 'd', 'name' => 'orders', 'type' => 'webhooks', 'active' => false, 'path' => ''],
            $data['subjectState']['general'],
        );
        $this->assertTrue($data['subjectState'][ConfigDocument::CREATE_MARKER]);
    }

    public function testAnAgentCannotMarkItsOwnProposalAsACreate(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['description' => 'new'], ConfigDocument::CREATE_MARKER => false],
            null,
        );

        $this->assertTrue($result->isError);
        $this->assertSame([], $this->recorded);
    }

    public function testANewConfigurationKeepsAnActiveFlagAndPathItWasProposedWith(): void
    {
        $yaml = "general:\n  active: true\n  path: shop\n";
        $this->tools($this->admin())->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $yaml, null);

        $general = $this->recorded[0][2]['subjectState']['general'];
        $this->assertTrue($general['active']);
        $this->assertSame('shop', $general['path']);
    }

    public function testProposingWritesNothingUntilTheProposalIsApproved(): void
    {
        $existing = $this->createMock(Configuration::class);
        $existing->method('getName')->willReturn('orders');
        $existing->method('getType')->willReturn('webhooks');
        $existing->method('getConfiguration')->willReturn(['general' => ['active' => true, 'description' => 'old']]);
        $existing->method('isAllowed')->willReturn(true);
        $existing->expects($this->never())->method('save');
        $existing->expects($this->never())->method('delete');
        $this->stored->put($existing);
        $policy = new RecordingConfigPolicy();
        $tools = $this->tools($this->admin());

        $tools->propose($policy, self::TOOL, 'orders', ['general' => ['description' => 'new']], null);
        $tools->propose($policy, self::TOOL, 'invoices', ['general' => ['description' => 'd']], null);

        $this->assertCount(2, $this->recorded);
        $this->assertSame([], $policy->saved);
        $this->assertNull($this->stored->find('invoices'));
        $this->assertSame(
            ['orders'],
            array_map(
                static fn (Configuration $configuration): ?string => $configuration->getName(),
                $this->stored->all(),
            ),
        );
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function refusedDocuments(): iterable
    {
        yield 'not an object' => ['just text', self::NOT_AN_OBJECT];
        yield 'broken YAML' => [
            "general: [\n",
            self::NOT_AN_OBJECT,
        ];
        yield 'a JSON list' => ['[{}]', self::NOT_AN_OBJECT];
        yield 'a YAML list' => [
            "- general: {}\n",
            self::NOT_AN_OBJECT,
        ];
        yield 'a list' => [[['general' => []]], self::NOT_AN_OBJECT];
        yield 'unknown section' => [
            ['general' => [], 'schema' => []],
            'schema is not part of a webhook configuration. Read the current document with webhook_config_get',
        ];
        yield 'withheld section' => [
            ['security' => ['method' => 'none']],
            'security cannot be proposed. Credentials are set by a person.',
        ];
        yield 'withheld key' => [['general' => ['apiKey' => 'k']], 'general.apiKey cannot be proposed.'];
    }

    /**
     * @param mixed $document
     *
     * @dataProvider refusedDocuments
     */
    public function testADocumentThatIsNotAWebhookConfigurationIsRefused(array|string $document, string $refusal): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $document, null);

        $this->assertStringStartsWith($refusal, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function unreadableStrings(): iterable
    {
        yield 'malformed JSON' => [
            '{"general": {"description": "d\\q"}',
            ['JSON: Syntax error', 'YAML: '],
        ];
        yield 'broken YAML' => ["general: [\n", ['YAML: Malformed inline YAML string at line 2']];
        yield 'a scalar' => ['just text', ['It parsed to a scalar (string), not to an object.']];
        yield 'an empty document' => ['~', ['It parsed to an empty document, not to an object.']];
    }

    /**
     * @param list<string> $reasons
     *
     * @dataProvider unreadableStrings
     */
    public function testAnUnreadableStringIsRefusedWithTheParsersReason(string $document, array $reasons): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $document, null);

        $error = $this->payload($result, true)['error'];
        foreach ($reasons as $reason) {
            $this->assertStringContainsString($reason, $error);
        }
        $this->assertSame([], $this->recorded);
    }

    public function testTheReasonQuotesALongDocumentOnlyInPart(): void
    {
        $document = '{"general": {"description": "' . str_repeat('x', 5000) . '"';

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $document, null);

        $this->assertLessThan(600, mb_strlen($this->payload($result, true)['error']));
    }

    public function testAJsonStringAndAnArrayAreBothRecorded(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));
        $tools = $this->tools($this->admin());

        $fromString = $tools->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            '{"general": {"description": "from a string"}}',
            null,
        );
        $fromArray = $tools->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['description' => 'from an array']],
            null,
        );

        $this->assertFalse($fromString->isError);
        $this->assertFalse($fromArray->isError);
        $this->assertSame(
            ['from a string', 'from an array'],
            array_map(
                static fn (array $call): string => $call[2]['subjectState']['general']['description'],
                $this->recorded,
            ),
        );
    }

    public function testTheAdaptersOwnProblemsAreAllReported(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RecordingConfigPolicy(['Unknown event "x".', 'Unknown class "y".']),
            self::TOOL,
            'orders',
            ['general' => ['active' => false]],
            null,
        );

        $this->assertSame("Unknown event \"x\".\nUnknown class \"y\".", $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testAnActiveFlagThatIsNotABooleanIsRefused(): void
    {
        // the runtime would serve "false" as active while the review showed it inactive
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(['Unknown event "x".']),
            self::TOOL,
            'orders',
            ['general' => ['active' => 'false']],
            null,
        );

        $this->assertSame(
            "general.active must be true or false.\nUnknown event \"x\".",
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);

        $created = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'new-orders',
            '{"general":{"active":"on"}}',
            null,
        );
        $this->assertSame('general.active must be true or false.', $this->payload($created, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testAnActiveFlagStoredAsItIsCanStay(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => '1', 'description' => 'old']]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['description' => 'new']],
            null,
        );

        $this->assertFalse($result->isError);
        $this->assertSame('1', $this->recorded[0][2]['subjectState']['general']['active']);
    }

    public function testAProposalThatChangesNothingIsRefused(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'modificationDate' => 3],
            'eventsSchema' => ['events' => ['a']],
        ]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['active' => true, 'modificationDate' => 9], 'eventsSchema' => ['events' => ['a']]],
            null,
        );

        $this->assertStringStartsWith(
            self::UNCHANGED,
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string}>
     */
    public static function emptySections(): iterable
    {
        yield 'an empty object' => ['{"general": {}, "eventsSchema": {"events": ["b"]}}'];
        yield 'null' => ['{"general": null, "eventsSchema": {"events": ["b"]}}'];
        yield 'an empty array' => [['general' => [], 'eventsSchema' => ['events' => ['b']]]];
    }

    /**
     * @param array<string, mixed>|string $document
     *
     * @dataProvider emptySections
     */
    public function testASectionSentEmptyKeepsItsStoredKeys(array|string $document): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'description' => self::ORDER_HOOKS, 'group' => 'shop'],
            'eventsSchema' => ['events' => ['a']],
        ]));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $document, null);

        $this->assertFalse($result->isError);
        $this->assertSame(
            [
                'active' => true,
                'description' => self::ORDER_HOOKS,
                'group' => 'shop',
                'name' => 'orders',
                'type' => 'webhooks',
            ],
            $this->recorded[0][2]['subjectState']['general'],
        );
    }

    public function testAProposalOfOnlyANullForAKeyNothingStoresChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true, 'description' => 'd']]));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', '{"general": {"unknownKey": null}}', null);

        $this->assertStringStartsWith(self::UNCHANGED, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testANullForAKeyNothingStoresIsLeftOutOfAProposalThatChangesSomethingElse(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true, 'description' => 'd']]));

        $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['unknownKey' => null, 'description' => 'e']],
            null,
        );

        $this->assertArrayNotHasKey('unknownKey', $this->recorded[0][2]['subjectState']['general']);
        $this->assertSame('e', $this->recorded[0][2]['subjectState']['general']['description']);
    }

    public function testAProposalOfOnlyANullDeeperDownForAKeyNothingStoresChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'description' => 'd'],
            'eventsSchema' => ['events' => ['car.update' => true]],
        ]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            '{"eventsSchema": {"events": {"car.update": true, "unknownKey": null}}}',
            null,
        );

        $this->assertStringStartsWith(self::UNCHANGED, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testAProposalOfOnlyANullInASectionNothingStoresChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true, 'description' => 'd']]));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', '{"workspaces": {"unknownKey": null}}', null);

        $this->assertStringStartsWith(self::UNCHANGED, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testANewConfigurationLeavesANullKeyOutAndIsStillChecked(): void
    {
        $policy = new RecordingConfigPolicy();
        $this->tools($this->admin())
            ->propose($policy, self::TOOL, 'fresh', ['general' => ['description' => 'd', 'unknownKey' => null]], null);

        $this->assertArrayNotHasKey('unknownKey', $policy->checked[0][0]['general']);
        $this->assertTrue($policy->checked[0][1]);
        $this->assertSame('d', $this->recorded[0][2]['subjectState']['general']['description']);
        $this->assertArrayNotHasKey('unknownKey', $this->recorded[0][2]['subjectState']['general']);

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(['general.description is required.']),
            self::TOOL,
            'other',
            ['general' => ['description' => null]],
            null,
        );

        $this->assertSame('general.description is required.', $this->payload($result, true)['error']);
        $this->assertCount(1, $this->recorded);
    }

    public function testAProposalOfOnlyAnEmptySectionChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true, 'description' => 'd']]));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', '{"general": {}}', null);

        $this->assertStringStartsWith(self::UNCHANGED, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function emptyDocuments(): iterable
    {
        yield 'an empty JSON list' => ['[]'];
        yield 'an empty array' => [[]];
    }

    /**
     * @param mixed $document
     *
     * @dataProvider emptyDocuments
     */
    public function testAnEmptyDocumentIsReadAsAnEmptyObject(array|string $document): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', $document, null);

        $this->assertStringStartsWith(self::UNCHANGED, $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testASectionSentAsAPlainValueIsRefusedByName(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => 'inactive', 'eventsSchema' => ['events' => ['b']], 'workspaces' => false],
            null,
        );

        $this->assertSame(
            'general, workspaces must be an object of the keys you change, e.g. {"general": {"description": '
            . '"..."}}. Omit a section to leave it as it is.',
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    public function testAListSentForAStoredMapIsRefusedByName(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true, 'description' => 'd', 'group' => 'shop'],
            'eventsSchema' => ['events' => ['a']],
        ]));

        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            '{"general": ["QA"]}',
            null,
        );

        $this->assertSame(
            'general must be an object of the keys you change, e.g. {"general": {"description": '
            . '"..."}}. Omit a section to leave it as it is.',
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    public function testAGeneralSentAsAListIsRefusedForANewConfiguration(): void
    {
        $result = $this->tools($this->admin())->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['QA'], 'eventsSchema' => ['events' => ['a']]],
            null,
        );

        $this->assertStringStartsWith('general must be an object', $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testASectionStoredAsAListMayStillBeReplacedByAList(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true],
            'eventsSchema' => ['a'],
        ]));

        $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['eventsSchema' => ['b']], null);

        $this->assertSame(['b'], $this->recorded[0][2]['subjectState']['eventsSchema']);
    }

    public function testAProposalIsRecordedAsThePolicyComparesIt(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true],
            'workspaces' => ['object' => [['cpath' => self::SHOP, 'read' => true, 'rowId' => 'r1']]],
        ]));

        $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RowIdNormalizingConfigPolicy(),
            self::TOOL,
            'orders',
            ['workspaces' => ['object' => [
                ['cpath' => self::SHOP, 'read' => true, 'rowId' => 'r1'],
                ['cpath' => self::NEWS, 'read' => true],
            ]]],
            null,
        );

        $this->assertSame(
            [['cpath' => self::SHOP, 'read' => true], ['cpath' => self::NEWS, 'read' => true]],
            $this->recorded[0][2]['subjectState']['workspaces']['object'],
        );
    }

    public function testAProposalThatOnlyChangesWhatThePolicyNormalizesChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true],
            'workspaces' => ['object' => [['cpath' => self::SHOP, 'read' => true, 'rowId' => 'r1']]],
        ]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RowIdNormalizingConfigPolicy(),
            self::TOOL,
            'orders',
            ['workspaces' => ['object' => [['cpath' => self::SHOP, 'read' => true, 'rowId' => 'other']]]],
            null,
        );

        $this->assertStringStartsWith(
            self::UNCHANGED,
            $this->payload($result, true)['error'],
        );
    }

    public function testAChangeOnlyALooseComparisonMissesIsRecorded(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true, 'description' => '01']]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['general' => ['description' => '1']],
            null,
        );

        $this->assertArrayHasKey('proposalId', $this->payload($result));
        $this->assertSame('1', $this->recorded[0][2]['subjectState']['general']['description']);
    }

    public function testAProposalThatOnlyReordersAMapChangesNothing(): void
    {
        $this->stored->put($this->configuration('orders', [
            'general' => ['active' => true],
            'eventsSchema' => ['options' => ['retries' => 3, 'timeout' => 10]],
        ]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))->propose(
            new RecordingConfigPolicy(),
            self::TOOL,
            'orders',
            ['eventsSchema' => ['options' => ['timeout' => 10, 'retries' => 3]]],
            null,
        );

        $this->assertStringStartsWith(
            self::UNCHANGED,
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    public function testWithoutAChatSessionNothingIsRecorded(): void
    {
        $this->sessionId = null;
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['general' => ['active' => false]], null);

        $this->assertSame('No chat session context.', $this->payload($result, true)['error']);
        $this->assertSame([], $this->recorded);
    }

    public function testInAConfiguredMcpServerTheProposalGoesToTheServersSession(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));
        $user = $this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]);
        $security = $this->createStub(SecurityServiceInterface::class);
        $security->method('getCurrentUser')->willReturn($user);

        $mcpSessions = $this->createStub(AgentSessionRepository::class);
        $mcpSessions->method('createMcpSessionIfMissing')->willReturn(true);
        $resolver = McpRequests::serverResolver('erp-sync', $security, $mcpSessions);

        $result = $this->tools($user, $security, sessionResolver: $resolver)
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['general' => ['active' => false]], null);

        $this->payload($result);
        $this->assertCount(1, $this->recorded);
        $this->assertSame(McpRequests::serverSessionId((int) $user->getId(), 'erp-sync'), $this->recorded[0][0]);
    }

    /**
     * A Studio-managed MCP server's client has no agent chat session: reading must not touch it.
     */
    public function testListAndGetAnswerWithoutAChatSession(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));
        $sessions = $this->createMock(AgentSessionServiceInterface::class);
        $sessions->expects($this->never())->method($this->anything());
        $tools = $this->tools(
            $this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]),
            sessions: $sessions,
            requests: new RequestStack(),
        );

        $list = $tools->list(new RecordingConfigPolicy(), self::TOOL);
        $get = $tools->get(new RecordingConfigPolicy(), self::TOOL, 'orders');

        $this->assertSame(['orders'], array_column($this->payload($list)['configurations'], 'name'));
        $this->assertSame(['general' => ['active' => true]], $this->payload($get)['configuration']);
    }

    public function testAConfigurationTheUserMayNotReadCannotBeProposedOnto(): void
    {
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]], allowed: []));

        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['general' => ['active' => false]], null);

        $this->assertSame('No webhook configuration named "orders".', $this->payload($result, true)['error']);
    }

    public function testANewConfigurationNeedsAValidName(): void
    {
        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, '-orders', ['general' => []], null);

        $this->assertStringStartsWith('"-orders" cannot name a configuration', $this->payload($result, true)['error']);
    }

    public function testANewConfigurationNameCannotExceedTheWorkspaceColumn(): void
    {
        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, str_repeat('a', 81), ['general' => []], null);

        $this->assertStringContainsString('at most 80 characters', $this->payload($result, true)['error']);
    }

    public function testANameAnotherAdapterUsesCannotBeProposed(): void
    {
        $this->stored->put($this->configuration('products', ['general' => ['active' => true]], 'graphql'));

        $result = $this->tools($this->admin())
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'products', ['general' => ['active' => false]], null);

        $this->assertSame(
            'The name "products" is taken by another Data Hub configuration: choose another name.',
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    public function testANewConfigurationNeedsTheCreatePermission(): void
    {
        $result = $this->tools($this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG]))
            ->propose(new RecordingConfigPolicy(), self::TOOL, 'orders', ['general' => []], null);

        $this->assertSame(
            'Missing permission to create a webhook configuration.',
            $this->payload($result, true)['error'],
        );
        $this->assertSame([], $this->recorded);
    }

    public function testADisabledAdaptersConfigurationsAreUnavailable(): void
    {
        $this->adapterEnabled = false;
        $this->stored->put($this->configuration('orders', ['general' => ['active' => true]]));
        $tools = $this->tools($this->admin());
        $policy = new RecordingConfigPolicy();

        foreach ([
            $tools->list($policy, self::TOOL),
            $tools->get($policy, self::TOOL, 'orders'),
            $tools->propose($policy, self::TOOL, 'orders', ['general' => ['active' => false]], null),
            $tools->propose($policy, self::TOOL, 'fresh', ['general' => []], null),
        ] as $result) {
            $this->assertSame(
                ['error' => 'The webhooks adapter is not enabled on this installation.', 'code' => 'not_found'],
                $this->payload($result, true),
            );
        }
        $this->assertSame([], $this->recorded);
    }

    private function tools(
        ?User $user,
        ?SecurityServiceInterface $security = null,
        ?McpToolErrorHandlerInterface $errors = null,
        ?StoredConfigurationsInterface $stored = null,
        ?AgentSessionServiceInterface $sessions = null,
        ?RequestStack $requests = null,
        ?BoundSessionReferenceResolver $sessionResolver = null,
    ): ConfigProposalTools {
        if ($security === null) {
            $security = $this->createStub(SecurityServiceInterface::class);
            $security->method('getCurrentUser')->willReturn($user);
        }

        if ($sessions === null) {
            $sessions = $this->createStub(AgentSessionServiceInterface::class);
            $sessions->method('setProposalData')->willReturnCallback(
                function (string $sessionId, string $proposalId, array $data, int $userId): void {
                    $this->recorded[] = [$sessionId, $proposalId, $data, $userId];
                }
            );
        }

        $resolver = $this->createStub(ProposalResolverInterface::class);
        $resolver->method('getType')->willReturn('subject-update');
        $resolver->method('getWidgetType')->willReturn('config-widget');

        $requests ??= McpRequests::stack($this->sessionId);

        $adapters = $this->createStub(AdapterAvailabilityServiceInterface::class);
        $adapters->method('isEnabled')->willReturnCallback(fn (string $type): bool => $this->adapterEnabled);

        return new ConfigProposalTools(
            $sessions,
            new ProposalWidgetEmitter(
                new ProposalResolverRegistry([$resolver]),
                $this->createStub(TaskContextResolverInterface::class),
            ),
            $sessionResolver ?? new BoundSessionReferenceResolver($requests),
            $security,
            $errors ?? $this->createStub(McpToolErrorHandlerInterface::class),
            $stored ?? $this->stored,
            $adapters,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(CallToolResult $result, bool $isError = false): array
    {
        $this->assertSame($isError, $result->isError);
        $content = $result->content[0];
        $this->assertInstanceOf(TextContent::class, $content);

        return json_decode($content->text, true);
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $allowed what the configuration's own permissions grant
     */
    private function configuration(
        string $name,
        array $document,
        string $type = 'webhooks',
        array $allowed = ['read'],
    ): Configuration {
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('getName')->willReturn($name);
        $configuration->method('getType')->willReturn($type);
        $configuration->method('getConfiguration')->willReturn($document);
        $configuration->method('isAllowed')->willReturnCallback(
            static fn (string $permission): bool => in_array($permission, $allowed, true)
        );

        return $configuration;
    }

    private function admin(): User
    {
        return $this->user([PermissionConstants::PLUGIN_DATA_HUB_CONFIG, PermissionConstants::PLUGIN_DATA_HUB_ADMIN]);
    }

    /**
     * @param list<string> $permissions
     */
    private function user(array $permissions): User
    {
        $user = new User();
        $user->setId(7);
        $user->setPermissions($permissions);

        return $user;
    }
}
