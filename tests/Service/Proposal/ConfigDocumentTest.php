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

use Codeception\Test\Unit;
use InvalidArgumentException;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigDocument;
use Pimcore\Bundle\DataHubBundle\Proposal\ConfigProposalPolicyInterface;
use Pimcore\Bundle\DataHubBundle\Proposal\PerEntityMergeInterface;
use function sprintf;

class ConfigDocumentTest extends Unit
{
    private const string DAILY_FEED = 'Daily feed';

    private const ACTIVE_PROBLEM = 'general.active must be true or false.';

    public function testReadableDropsBookkeepingAndWithheldPaths(): void
    {
        $readable = ConfigDocument::readable([
            'general' => ['name' => 'feed', 'modificationDate' => 1, 'writeable' => true],
            'permissions' => ['user' => []],
            'delivery' => ['filetype' => 'csv', 'transmitter_sftp' => ['password' => 'secret']],
        ], $this->policy());

        $this->assertSame(['general' => ['name' => 'feed'], 'delivery' => ['filetype' => 'csv']], $readable);
    }

    public function testOnlyWholeSectionsAreLeftToChangeControl(): void
    {
        $this->assertSame(['permissions'], ConfigDocument::withheldSections($this->policy()));
    }

    public function testAWithheldSectionIsRefusedRatherThanUnknown(): void
    {
        $proposed = ['permissions' => [], 'typo' => []];

        $this->assertSame(['typo'], ConfigDocument::unknownSections($proposed, $this->policy()));
        $this->assertSame(['permissions'], ConfigDocument::refusedPaths($proposed, $this->policy()));
    }

    public function testAWithheldKeyInsideAProposableSectionIsRefused(): void
    {
        $refused = ConfigDocument::refusedPaths(
            ['delivery' => ['filetype' => 'xml', 'transmitter_sftp' => ['host' => 'x']]],
            $this->policy(),
        );

        $this->assertSame(['delivery.transmitter_sftp'], $refused);
    }

    public function testFoldReplacesListsAndMergesMaps(): void
    {
        $state = ConfigDocument::fold(
            ['general' => ['name' => 'feed', 'group' => 'a'], 'workspaces' => ['object' => [['cpath' => '/a']]]],
            ['general' => ['group' => 'b'], 'workspaces' => ['object' => []]],
        );

        $this->assertSame(['name' => 'feed', 'group' => 'b'], $state['general']);
        $this->assertSame(['object' => []], $state['workspaces']);
    }

    public function testASectionSentEmptyOrAsNullKeepsWhatIsStored(): void
    {
        $stored = [
            'general' => ['name' => 'feed', 'description' => self::DAILY_FEED, 'group' => 'a', 'active' => true],
            'workspaces' => ['object' => [['cpath' => '/a']]],
        ];

        $this->assertSame($stored, ConfigDocument::fold($stored, ['general' => [], 'workspaces' => null]));
        $this->assertSame($stored, ConfigDocument::fold($stored, ['general' => null, 'workspaces' => []]));
    }

    public function testANullForAKeyNothingStoresAddsNoKey(): void
    {
        $stored = ['general' => ['name' => 'feed', 'description' => self::DAILY_FEED]];

        $this->assertSame($stored, ConfigDocument::fold($stored, ['general' => ['unknownKey' => null]]));
    }

    public function testANullForAStoredKeyStillClearsIt(): void
    {
        $state = ConfigDocument::fold(
            ['general' => ['name' => 'feed', 'description' => self::DAILY_FEED]],
            ['general' => ['description' => null]],
        );

        $this->assertSame(['name' => 'feed', 'description' => null], $state['general']);
    }

    public function testANullDeeperDownForAKeyNothingStoresAddsNoKey(): void
    {
        $stored = ['general' => ['name' => 'feed', 'mapping' => ['a' => 1, 'nested' => ['b' => 2]]]];

        $proposed = ['general' => ['mapping' => ['a' => 1, 'x' => null, 'nested' => ['b' => 2, 'y' => null]]]];

        $this->assertSame($stored, ConfigDocument::fold($stored, $proposed));
    }

    public function testOnlyNullsNothingStoresAddNeitherAMapNorASection(): void
    {
        $stored = ['general' => ['name' => 'feed']];

        $proposed = [
            'general' => ['mapping' => ['x' => null]],
            'eventsSchema' => ['events' => null, 'filter' => ['y' => null]],
        ];

        $this->assertSame($stored, ConfigDocument::fold($stored, $proposed));
    }

    public function testAMapReplacedWholeIsStillEmptiedByOnlyNullsItLacks(): void
    {
        $state = ConfigDocument::fold(
            ['general' => ['name' => 'feed', 'mapping' => ['a' => 1]]],
            ['general' => ['mapping' => ['x' => null]]],
        );

        $this->assertSame(['name' => 'feed', 'mapping' => []], $state['general']);
    }

    public function testANullForAStoredKeyDeeperDownStillClearsIt(): void
    {
        $state = ConfigDocument::fold(
            ['general' => ['mapping' => ['a' => 1, 'b' => 2]]],
            ['general' => ['mapping' => ['a' => null, 'b' => 2, 'x' => null]]],
        );

        $this->assertSame(['a' => null, 'b' => 2], $state['general']['mapping']);
    }

    public function testPerEntityANullForAnEntityOrKeyNothingStoresChangesNothing(): void
    {
        $stored = ['schema' => ['entities' => ['Car' => ['read' => true]]]];
        $policy = $this->perEntityPolicy();

        $nulls = ['schema' => ['entities' => ['Bike' => null, 'Car' => ['read' => true, 'x' => null]]]];
        $this->assertSame($stored, ConfigDocument::fold($stored, $nulls, $policy));

        // naming only an entity nothing stores keeps the stored ones rather than emptying them
        $onlyUnstored = ['schema' => ['entities' => ['Bike' => null]]];
        $this->assertSame($stored, ConfigDocument::fold($stored, $onlyUnstored, $policy));

        $cleared = ConfigDocument::fold($stored, ['schema' => ['entities' => ['Car' => null]]], $policy);
        $this->assertSame([], $cleared['schema']['entities']);
    }

    public function testPerEntityAnEntitySentWithOnlyNullsItLacksIsKept(): void
    {
        $stored = ['schema' => ['entities' => ['Car' => ['read' => true], 'Bike' => ['read' => false]]]];
        $policy = $this->perEntityPolicy();

        $this->assertSame($stored, ConfigDocument::fold($stored, [
            'schema' => ['entities' => ['Car' => ['unknownKey' => null]]],
        ], $policy));

        $state = ConfigDocument::fold($stored, [
            'schema' => ['entities' => ['Car' => ['unknownKey' => null], 'Bike' => ['read' => true]]],
        ], $policy);
        $this->assertSame(['Car' => ['read' => true], 'Bike' => ['read' => true]], $state['schema']['entities']);
    }

    public function testPerEntityOnlyNullsItLacksDeeperInAnEntityKeepIt(): void
    {
        $stored = ['schema' => ['entities' => ['Car' => ['read' => true, 'settings' => ['a' => 1]]]]];
        $policy = $this->perEntityPolicy();

        $this->assertSame($stored, ConfigDocument::fold($stored, [
            'schema' => ['entities' => ['Car' => ['settings' => ['unknownKey' => null]]]],
        ], $policy));

        // with a real change the entity still replaces whole, and the map sent is emptied as elsewhere
        $state = ConfigDocument::fold($stored, [
            'schema' => ['entities' => ['Car' => ['read' => false, 'settings' => ['unknownKey' => null]]]],
        ], $policy);
        $this->assertSame(['Car' => ['read' => false, 'settings' => []]], $state['schema']['entities']);
    }

    public function testOnlyNullsAStoredListOrScalarLacksLeaveItAsItIs(): void
    {
        $stored = ['eventsSchema' => ['events' => ['a'], 'limit' => 5, 'name' => 'feed']];

        $this->assertSame($stored, ConfigDocument::fold($stored, [
            'eventsSchema' => ['events' => ['unknownKey' => null], 'limit' => ['x' => null]],
        ]));
    }

    public function testAnEmptySectionStillEmptiesAStoredListOrStandsInForAMissingSection(): void
    {
        $state = ConfigDocument::fold(['general' => ['name' => 'feed'], 'columns' => ['a', 'b']], [
            'columns' => [],
            'delivery' => [],
        ]);

        $this->assertSame([], $state['columns']);
        $this->assertSame([], $state['delivery']);
    }

    public function testSectionsSentAsAPlainValueAreMisshapen(): void
    {
        $this->assertSame(
            ['general', 'schema', 'workspaces'],
            ConfigDocument::misshapenSections([
                'general' => 'inactive',
                'schema' => 0,
                'workspaces' => false,
                'delivery' => null,
                'columns' => [],
                'security' => ['method' => 'none'],
            ]),
        );
    }

    public function testAListWhereAMapIsStoredIsMisshapen(): void
    {
        $this->assertSame(
            ['general', 'workspaces'],
            ConfigDocument::misshapenSections(
                [
                    'general' => ['QA'],
                    'workspaces' => [['cpath' => '/a']],
                    'columns' => ['c'],
                    'delivery' => ['x'],
                    'schema' => [],
                ],
                [
                    'general' => ['name' => 'feed', 'active' => true],
                    'workspaces' => ['object' => []],
                    'columns' => ['a', 'b'],
                    'schema' => ['classes' => []],
                ],
            ),
        );
    }

    public function testAListStoredWithGapsInItsKeysIsStillAList(): void
    {
        $stored = ['general' => ['name' => 'feed'], 'labelSettings' => [0 => ['id' => 'a'], 2 => ['id' => 'b']]];

        $this->assertSame([], ConfigDocument::misshapenSections(['labelSettings' => [['id' => 'c']]], $stored));
        $this->assertSame([], ConfigDocument::fold($stored, ['labelSettings' => []])['labelSettings']);
    }

    public function testGeneralSentAsAListIsMisshapenEvenWithNothingStored(): void
    {
        $this->assertSame(['general'], ConfigDocument::misshapenSections(['general' => ['QA'], 'columns' => ['c']]));
    }

    public function testWithStoredRestoresWhatTheChangeSetNeverCarried(): void
    {
        $configuration = ConfigDocument::withStored(
            ['delivery' => ['filetype' => 'xml', 'transmitter_sftp' => ['host' => 'forged']]],
            [
                'delivery' => ['filetype' => 'csv', 'transmitter_sftp' => ['host' => 'real']],
                'permissions' => ['user' => []],
            ],
            $this->policy(),
        );

        $this->assertSame([
            'delivery' => ['filetype' => 'xml', 'transmitter_sftp' => ['host' => 'real']],
            'permissions' => ['user' => []],
        ], $configuration);
    }

    public function testWithStoredDropsAWithheldPathStorageNeverHad(): void
    {
        $configuration = ConfigDocument::withStored(
            ['delivery' => ['transmitter_sftp' => ['host' => 'forged']]],
            [],
            $this->policy(),
        );

        $this->assertSame(['delivery' => []], $configuration);
    }

    public function testWithStoredRestoresAWithheldKeyUnderASectionTheStateLacks(): void
    {
        $configuration = ConfigDocument::withStored(
            ['delivery' => 'flat'],
            ['delivery' => ['transmitter_sftp' => ['host' => 'real']]],
            $this->policy(),
        );

        $this->assertSame(['delivery' => ['transmitter_sftp' => ['host' => 'real']]], $configuration);
    }

    public function testNameValidation(): void
    {
        $this->assertTrue(ConfigDocument::isValidName('feed-2_b'));
        $this->assertFalse(ConfigDocument::isValidName('-feed'));
        $this->assertFalse(ConfigDocument::isValidName('bad name'));
        $this->assertFalse(ConfigDocument::isValidName('über'));
        // the workspace tables hold the name in a column of 80 characters
        $this->assertTrue(ConfigDocument::isValidName(str_repeat('a', 80)));
        $this->assertFalse(ConfigDocument::isValidName(str_repeat('a', 81)));
    }

    public function testNormalizedIgnoresKeyOrderButKeepsListOrderAndTypes(): void
    {
        $this->assertSame(
            ConfigDocument::normalized(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]),
            ConfigDocument::normalized(['a' => ['x' => 1, 'y' => 2], 'b' => 1]),
        );
        $this->assertNotSame(ConfigDocument::normalized(['l' => [1, 2]]), ConfigDocument::normalized(['l' => [2, 1]]));
        $this->assertNotSame(ConfigDocument::normalized(['v' => '01']), ConfigDocument::normalized(['v' => '1']));
    }

    public function testAWildcardPathHidesEveryMatchingKeyOnRead(): void
    {
        $readable = ConfigDocument::readable([
            'general' => ['name' => 'feed'],
            'deliveryDestination' => [
                'transmitter' => 'sftp',
                'transmitter_sftp' => ['password' => 'secret'],
                'transmitter_retired' => ['token' => 'secret'],
                'transmitterHint' => 'kept',
            ],
        ], $this->wildcardPolicy());

        $this->assertSame([
            'general' => ['name' => 'feed'],
            'deliveryDestination' => ['transmitter' => 'sftp', 'transmitterHint' => 'kept'],
        ], $readable);
    }

    public function testAProposalTouchingAWildcardMatchIsRefused(): void
    {
        $proposed = [
            'deliveryDestination' => [
                'transmitter' => 'ftp',
                'transmitter_ftp' => ['host' => 'x'],
                'transmitter_retired' => [],
            ],
        ];

        $this->assertSame(
            ['deliveryDestination.transmitter_ftp', 'deliveryDestination.transmitter_retired'],
            ConfigDocument::refusedPaths($proposed, $this->wildcardPolicy()),
        );
        $this->assertSame(
            [],
            ConfigDocument::refusedPaths(['deliveryDestination' => ['transmitter' => 'ftp']], $this->wildcardPolicy()),
        );
        $this->assertSame([], ConfigDocument::withheldSections($this->wildcardPolicy()));
    }

    public function testAProposalOmittingTheWildcardBlockKeepsTheStoredSettings(): void
    {
        $stored = [
            'general' => ['name' => 'feed', 'description' => 'old'],
            'deliveryDestination' => [
                'transmitter' => 'sftp',
                'transmitter_sftp' => ['host' => 'real', 'password' => 'secret'],
                'transmitter_retired' => ['token' => 'secret'],
            ],
        ];
        // what an agent sends back after reading: the readable document, edited
        $proposed = ConfigDocument::readable($stored, $this->wildcardPolicy());
        $proposed['general']['description'] = 'new';
        $proposed['deliveryDestination']['transmitter'] = 'ftp';

        $this->assertSame([], ConfigDocument::refusedPaths($proposed, $this->wildcardPolicy()));

        $configuration = ConfigDocument::withStored(
            ConfigDocument::fold($stored, $proposed),
            $stored,
            $this->wildcardPolicy(),
        );
        $delivery = $configuration['deliveryDestination'];
        $this->assertSame($stored['deliveryDestination']['transmitter_sftp'], $delivery['transmitter_sftp']);
        $this->assertSame($stored['deliveryDestination']['transmitter_retired'], $delivery['transmitter_retired']);
        $this->assertSame('ftp', $configuration['deliveryDestination']['transmitter']);
        $this->assertSame('new', $configuration['general']['description']);

        // a section sent whole, without the blocks, cannot drop them either
        $configuration = ConfigDocument::withStored(
            ['general' => $stored['general'], 'deliveryDestination' => ['transmitter' => 'ftp']],
            $stored,
            $this->wildcardPolicy(),
        );
        $this->assertSame([
            'transmitter' => 'ftp',
            'transmitter_sftp' => ['host' => 'real', 'password' => 'secret'],
            'transmitter_retired' => ['token' => 'secret'],
        ], $configuration['deliveryDestination']);
    }

    public function testAWildcardMatchCannotBeOverwrittenOrAdded(): void
    {
        $configuration = ConfigDocument::withStored(
            ['deliveryDestination' => [
                'transmitter_sftp' => ['host' => 'forged'],
                'transmitter_new' => ['host' => 'forged'],
                'transmitterHint' => 'changed',
            ]],
            ['deliveryDestination' => ['transmitter_sftp' => ['host' => 'real'], 'transmitterHint' => 'old']],
            $this->wildcardPolicy(),
        );

        $this->assertSame(
            ['deliveryDestination' => ['transmitterHint' => 'changed', 'transmitter_sftp' => ['host' => 'real']]],
            $configuration,
        );
    }

    public function testAnAddressUnderAWildcardMatchIsWithheld(): void
    {
        $policy = $this->wildcardPolicy();

        $this->assertTrue(ConfigDocument::withholds(['deliveryDestination', 'transmitter_sftp', 'host'], 'x', $policy));
        $this->assertTrue(ConfigDocument::withholds(['deliveryDestination', 'transmitter_x'], [], $policy));
        $this->assertTrue(ConfigDocument::withholds(['deliveryDestination'], ['transmitter_x' => []], $policy));
        $this->assertFalse(ConfigDocument::withholds(['deliveryDestination'], ['transmitter' => 'ftp'], $policy));
        $this->assertFalse(ConfigDocument::withholds(['deliveryDestination', 'transmitter'], 'ftp', $policy));
        $this->assertFalse(ConfigDocument::withholds(['general', 'transmitter_sftp'], 'x', $policy));
    }

    public function testAWildcardUnderAMissingOrScalarSectionMatchesNothing(): void
    {
        $policy = $this->wildcardPolicy();

        $missing = ['general' => ['name' => 'feed']];
        $scalar = ['deliveryDestination' => 'none'];

        $this->assertSame($missing, ConfigDocument::readable($missing, $policy));
        $this->assertSame($scalar, ConfigDocument::readable($scalar, $policy));
        $this->assertSame([], ConfigDocument::refusedPaths($scalar, $policy));
        $this->assertSame(
            ['deliveryDestination' => ['transmitter' => 'ftp']],
            ConfigDocument::withStored(['deliveryDestination' => ['transmitter' => 'ftp']], ['general' => []], $policy),
        );
    }

    public function testExactPathsStillMatchOnlyThemselves(): void
    {
        $policy = $this->policy();
        $document = ['delivery' => ['transmitter_sftp' => ['host' => 'a'], 'transmitter_ftp' => ['host' => 'b']]];

        $this->assertSame(
            ['delivery' => ['transmitter_ftp' => ['host' => 'b']]],
            ConfigDocument::readable($document, $policy),
        );
        $this->assertSame(['delivery.transmitter_sftp'], ConfigDocument::refusedPaths($document, $policy));
        $this->assertTrue(ConfigDocument::withholds(['delivery', 'transmitter_sftp'], 'x', $policy));
        $this->assertFalse(ConfigDocument::withholds(['delivery', 'transmitter_ftp'], 'x', $policy));
        $this->assertTrue(ConfigDocument::withholds(['permissions', 'user'], [], $policy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedWildcards(): iterable
    {
        yield 'wildcard section' => ['transmitter_*'];
        yield 'wildcard in a parent segment' => ['delivery*.transmitter'];
        yield 'wildcard inside the last segment' => ['delivery.trans*mitter'];
        yield 'two wildcards' => ['delivery.transmitter_**'];
    }

    /**
     * @dataProvider unsupportedWildcards
     */
    public function testAWildcardAnywhereButAtTheEndOfTheLastSegmentIsRefused(string $path): void
    {
        $policy = $this->createStub(ConfigProposalPolicyInterface::class);
        $policy->method('withheld')->willReturn([$path]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Withheld path "%s" is not supported', $path));
        ConfigDocument::readable(['delivery' => ['transmitter' => 'x']], $policy);
    }

    /**
     * @dataProvider nonBooleanActiveValues
     */
    public function testAnActiveFlagThatIsNotABooleanIsRefused(mixed $active): void
    {
        $this->assertSame(
            [self::ACTIVE_PROBLEM],
            ConfigDocument::activeProblems(['general' => ['active' => $active]], ['general' => ['active' => true]]),
        );
        $this->assertSame(
            [self::ACTIVE_PROBLEM],
            ConfigDocument::activeProblems(['general' => ['active' => $active]], []),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonBooleanActiveValues(): iterable
    {
        yield 'the string false' => ['false'];
        yield 'the string on' => ['on'];
        yield 'one' => [1];
        yield 'zero' => [0];
        yield 'a list' => [[]];
        yield 'an explicit null' => [null];
    }

    public function testABooleanOrMissingActiveFlagIsAllowed(): void
    {
        $states = [
            ['general' => ['active' => true]],
            ['general' => ['active' => false]],
            ['general' => []],
            [],
        ];
        foreach ($states as $state) {
            $this->assertSame([], ConfigDocument::activeProblems($state, ['general' => ['active' => 'on']]));
        }
    }

    public function testAnActiveFlagStoredAsNullStaysAllowedOnlyAsNull(): void
    {
        $stored = ['general' => ['active' => null]];

        $this->assertSame([], ConfigDocument::activeProblems(['general' => ['active' => null]], $stored));
        $this->assertSame(
            [self::ACTIVE_PROBLEM],
            ConfigDocument::activeProblems(['general' => ['active' => null]], ['general' => []]),
        );
    }

    public function testAnActiveFlagStoredAsItIsStaysAllowed(): void
    {
        $stored = ['general' => ['active' => '1']];

        $this->assertSame([], ConfigDocument::activeProblems(['general' => ['active' => '1']], $stored));
        $this->assertSame(
            [self::ACTIVE_PROBLEM],
            ConfigDocument::activeProblems(['general' => ['active' => 1]], $stored),
        );
    }

    private function wildcardPolicy(): ConfigProposalPolicyInterface
    {
        $policy = $this->createStub(ConfigProposalPolicyInterface::class);
        $policy->method('proposable')->willReturn(['general', 'deliveryDestination']);
        $policy->method('withheld')->willReturn(['deliveryDestination.transmitter_*']);

        return $policy;
    }

    private function policy(): ConfigProposalPolicyInterface
    {
        $policy = $this->createStub(ConfigProposalPolicyInterface::class);
        $policy->method('proposable')->willReturn(['general', 'delivery']);
        $policy->method('withheld')->willReturn(['permissions', 'delivery.transmitter_sftp']);

        return $policy;
    }

    private function perEntityPolicy(): ConfigProposalPolicyInterface&PerEntityMergeInterface
    {
        return new class() extends RecordingConfigPolicy implements PerEntityMergeInterface {
            public function perEntityPaths(): array
            {
                return ['schema.entities'];
            }
        };
    }
}
