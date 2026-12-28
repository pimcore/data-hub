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

namespace Pimcore\Bundle\DataHubBundle\Tests\Service\Studio;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDehydrator;
use Pimcore\Bundle\DataHubBundle\Hydrator\ConfigurationDetailHydrator;

/**
 * The `security.exposeUnpublished` key as the configuration update API handles it: the payload goes
 * through the dehydrator that ConfigurationService::updateConfiguration() applies before it stores the
 * section, and what is stored is read back through the detail hydrator getConfiguration() answers with.
 */
class ConfigurationServiceExposeUnpublishedTest extends Unit
{
    /**
     * @dataProvider payloadProvider
     */
    public function testTheSettingRoundTripsThroughTheUpdatePayload(array $security, bool $expected): void
    {
        $stored = (new ConfigurationDehydrator())->dehydrate(['security' => $security]);

        $configuration = new Configuration('graphql', '/1', 'datahub-expose-unpublished-roundtrip');
        $configuration->setConfiguration($stored);
        // the detail hydrator types the modification date as int, which a stored configuration always
        // carries and one that was only built in memory does not
        $configuration->setModificationDate(time());

        $detail = (new ConfigurationDetailHydrator())->hydrate($configuration, [], []);

        $this->assertSame($expected, $configuration->exposeUnpublished());
        $this->assertSame($expected, $detail->getConfiguration()['security']['exposeUnpublished'] ?? false);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function payloadProvider(): array
    {
        return [
            'saved as true' => [['method' => 'datahub_apikey', 'exposeUnpublished' => true], true],
            'saved as false' => [['method' => 'datahub_apikey', 'exposeUnpublished' => false], false],
            'saved without the key' => [['method' => 'datahub_apikey'], false],
        ];
    }
}
