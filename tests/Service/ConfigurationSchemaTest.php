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

class ConfigurationSchemaTest extends Unit
{
    /**
     * Configurations stored before the generic types were written with every save lack the key.
     */
    public function testAStoredSchemaWithoutGenericTypesHasNone(): void
    {
        $configuration = new Configuration('graphql', '', 'stored', ['schema' => ['queryEntities' => []]]);

        $this->assertSame([], $configuration->getSpecialEntities());
    }
}
