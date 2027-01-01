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
use Pimcore\Bundle\DataHubBundle\Controller\Studio\Config\GraphQlConfigurationGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class GraphQlConfigurationGuardTest extends Unit
{
    public function testAGraphQlConfigurationPasses(): void
    {
        (new GraphQlConfigurationGuard())->ensureGraphQlType(new Configuration('graphql', null), 'pme');

        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider otherTypeProvider
     */
    public function testAConfigurationOfAnotherAdapterAnswersNotFound(string $type): void
    {
        $this->expectException(NotFoundHttpException::class);

        (new GraphQlConfigurationGuard())->ensureGraphQlType(new Configuration($type, null), 'pme');
    }

    public function testAMissingConfigurationIsLeftToTheService(): void
    {
        (new GraphQlConfigurationGuard())->ensureGraphQlType(null, 'pme');

        $this->addToAssertionCount(1);
    }

    public static function otherTypeProvider(): array
    {
        return [
            'simple rest' => ['simpleRest'],
            'file export' => ['fileExport'],
            'webhooks' => ['webhooks'],
            'importer' => ['dataImporterDataObject'],
            'upper case' => ['GraphQL'],
        ];
    }
}
