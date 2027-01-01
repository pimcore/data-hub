<?php

/**
 * This source file is available under the terms of the
 * Pimcore Open Core License (POCL)
 * Full copyright and license information is available in
 * LICENSE.md which is distributed with this source code.
 *
 *  @copyright  Copyright (c) Pimcore GmbH (https://www.pimcore.com)
 *  @license    Pimcore Open Core License (POCL)
 */

namespace Pimcore\Bundle\DataHubBundle\GraphQL;

use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Model\Asset;

/**
 * Resolves the asset id of an image input, shared by every input that stores an image: an id that is not the id of
 * an image asset is refused instead of being stored as no image, which would clear the field and report success.
 *
 * @internal
 */
final class ImageAssetResolver
{
    /**
     * @throws ClientSafeException
     */
    public static function resolve(mixed $id): Asset\Image
    {
        $asset = is_int($id) || (is_string($id) && ctype_digit($id)) ? Asset::getById((int) $id) : null;

        if (!$asset instanceof Asset\Image) {
            throw self::notFound($id);
        }

        return $asset;
    }

    public static function notFound(mixed $id): ClientSafeException
    {
        return new ClientSafeException(sprintf(
            'Image asset with id %s not found. Nothing was saved.',
            is_scalar($id) ? (string) $id : get_debug_type($id)
        ));
    }
}
