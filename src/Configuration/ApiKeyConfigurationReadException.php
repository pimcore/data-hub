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

namespace Pimcore\Bundle\DataHubBundle\Configuration;

use RuntimeException;

/**
 * Thrown when a configuration's own YAML file exists but its API key configuration cannot be read.
 *
 * @internal
 */
final class ApiKeyConfigurationReadException extends RuntimeException
{
}
