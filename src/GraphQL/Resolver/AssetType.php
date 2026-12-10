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

namespace Pimcore\Bundle\DataHubBundle\GraphQL\Resolver;

use Exception;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\AssetMetadataEvents;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ElementTagTrait;
use Pimcore\Bundle\DataHubBundle\GraphQL\Traits\ServiceTrait;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Event\Model\AssetEvent;
use Pimcore\Model\Asset;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
final class AssetType
{
    use ServiceTrait, ElementTagTrait;

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws Exception
     */
    public function resolveTag($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);

        if ($asset) {
            $result = $this->getTags('asset', $asset->getId());
            if ($result) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws Exception
     */
    public function resolveMetadata($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);
        $metadata = $asset?->getMetadata(raw: true);
        if (!$metadata) {
            return $this->emptyMetadataResult($args);
        }

        //Relational data would return as a comma separated list. each element type and id by `_`, eg. "object_154,asset_489"
        $event = new AssetEvent($asset, [
            'metadata' => $metadata,
            'context' => $context,
        ]);
        /** @var EventDispatcher $eventDispatcher */
        $eventDispatcher = \Pimcore::getContainer()->get('event_dispatcher');
        $eventDispatcher->dispatch($event, AssetMetadataEvents::PRE_RESOLVE);
        $metadata = $event->getArgument('metadata');

        // filtered after the event, so names a listener adds or changes are filtered too
        $metadata = $this->filterMetadataByKeys($metadata, $args);

        if (isset($args['ignore_language']) && $args['ignore_language']) {
            return $metadata;
        }

        $map = [];
        $keys = [];
        $language = $args['language'] ?? $this->getGraphQlService()->getLocaleService()->findLocale();

        foreach ($metadata as $item) {
            $keys[$item['name']] = 1;
            $l = $item['language'] ?: 'default';
            if ($item['type'] === 'date') {
                $item['data'] = $this->getGraphQlService()->getFormattedDateTimeStringFromTimestamp(
                    $item['data']
                );
            }
            $map[$l][$item['name']] = $item;

        }
        $result = [];

        foreach ($keys as $key => $found) {
            if (isset($map[$language][$key])) {
                $result[] = $map[$language][$key];
            } elseif (isset($map['default'][$key])) {
                $result[] = $map['default'][$key];
            }
        }

        if ($result) {
            return $result;
        }

        return $this->emptyMetadataResult($args);
    }

    /**
     * Keeps only the metadata items whose name is in the `keys` argument, if it is given.
     */
    private function filterMetadataByKeys(array $metadata, array $args): array
    {
        if (!isset($args['keys'])) {
            return $metadata;
        }

        return array_values(array_filter(
            $metadata,
            static fn (array $item): bool => in_array($item['name'] ?? null, $args['keys'], true)
        ));
    }

    /**
     * Like properties(keys: ...), a `keys` filter that matches nothing yields an empty list; without it, null.
     */
    private function emptyMetadataResult(array $args): ?array
    {
        return isset($args['keys']) ? [] : null;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws Exception
     */
    public function resolveEmbeddedMetaInfo($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);
        if (!$asset) {
            return null;
        }
        $result = [];
        foreach ($asset->getCustomSetting('embeddedMetaData') ?? [] as $key => $value) {
            $result[] = ['name' => $key, 'value' => $value];
        }

        return $result;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return string|null
     *
     * @throws Exception
     */
    public function resolvePath($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);
        if (!$asset) {
            return null;
        }

        $thumbNailConfig = $args['thumbnail'] ?? null;
        $thumbNailFormat = $args['format'] ?? null;
        $deferred = $args['deferred'] ?? false;
        $assetFieldHelper = $this->getGraphQLService()->getAssetFieldHelper();

        if (!isset($thumbNailConfig)) {
            return $asset->getFullPath();
        }

        return $assetFieldHelper->getAssetThumbnail(
            $asset,
            $thumbNailConfig,
            $thumbNailFormat,
            $deferred,
            $value['editableCrop'] ?? null
        );
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return string|null
     *
     * @throws Exception
     */
    public function resolveData($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);
        if (!$asset) {
            return null;
        }
        $thumbNailConfig = $args['thumbnail'] ?? null;
        $thumbNailFormat = $args['format'] ?? null;
        $deferred = $args['deferred'] ?? false;
        $assetFieldHelper = $this->getGraphQLService()->getAssetFieldHelper();

        if (!isset($thumbNailConfig)) {
            return base64_encode(stream_get_contents($asset->getStream()));
        }
        $thumb = $assetFieldHelper->getAssetThumbnail(
            $asset,
            $thumbNailConfig,
            $thumbNailFormat,
            $deferred,
            $value['editableCrop'] ?? null
        );

        return $thumb ? base64_encode(stream_get_contents($thumb->getStream())) : base64_encode(stream_get_contents($asset->getStream()));
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws Exception
     */
    public function resolveSrcSet($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);

        if ($asset instanceof Asset\Image) {
            $thumbNailConfig = $args['thumbnail'] ?? null;
            $thumbNailFormat = $args['format'] ?? null;
            $deferred = $args['deferred'] ?? null;
            $assetFieldHelper = $this->getGraphQLService()->getAssetFieldHelper();

            $mediaQueries = [];
            $thumbnail = $assetFieldHelper->getAssetThumbnail(
                $asset,
                $thumbNailConfig,
                $thumbNailFormat,
                $deferred,
                $value['editableCrop'] ?? null
            );
            $thumbnailConfig = $asset->getThumbnail($args['thumbnail'], $deferred)->getConfig();
            if ($thumbnailConfig) {
                foreach ($thumbnailConfig->getMedias() as $key => $val) {
                    $mediaQueries[] = [
                        'descriptor' => $key,
                        'url' => $thumbnail->getMedia($key),
                        'thumbnail' => $thumbnail,
                    ];
                }
            }

            return $mediaQueries;
        }

        return null;
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws Exception
     */
    public function resolveResolutions($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $types = $args['types'];
        $thumbnail = $value['url'] ?? null;

        if ($thumbnail instanceof Asset\Image\Thumbnail) {
            $resolutions = [];
            /** @var Asset\Image $asset */
            $asset = $thumbnail->getAsset();
            if (!WorkspaceHelper::checkPermission($asset, 'read')) {
                return null;
            }

            // The media thumbnail has no media queries left and, for a cropped editable, an auto generated
            // name that cannot be loaded again: take the resolutions from the thumbnail the srcset was built from.
            $parent = $value['thumbnail'] ?? null;
            $thumbnail = $parent instanceof Asset\Image\Thumbnail ? $parent : $asset->getThumbnail(
                $thumbnail->getConfig()->getName(),
                false
            );
            if ($thumbnail->getConfig()->hasMedias()) {
                foreach ($types as $type) {
                    $key = $value['descriptor'];
                    $resolutions[] = [
                        'url' => $thumbnail->getMedia($key, $type),
                        'resolution' => $type,
                    ];
                }
            }

            return $resolutions;
        }

        if ($value instanceof ElementDescriptor) {
            $resolutions = [];
            $thumbnailName = $args['thumbnail'];
            $thumbnailFormat = $args['format'] ?? null;
            $assetFieldHelper = $this->getGraphQLService()->getAssetFieldHelper();

            /** @var Asset\Image|null $asset */
            $asset = $this->getAssetFromValue($value, $context);
            if (!$asset) {
                return null;
            }

            $thumbnail = $assetFieldHelper->getAssetThumbnail(
                $asset,
                $thumbnailName,
                $thumbnailFormat,
                false,
                $value['editableCrop'] ?? null
            );
            if (isset($thumbnail)) {
                $thumbnailConfig = $thumbnail->getConfig();
                foreach ($types as $type) {
                    $thumbConfigRes = clone $thumbnailConfig;
                    $thumbConfigRes->setHighResolution($type);
                    $thumbConfigRes->setMedias([]);
                    $resolutions[] = [
                        'url' => $assetFieldHelper->getAssetThumbnail($asset, $thumbConfigRes, $thumbnailFormat),
                        'resolution' => $type,
                    ];
                }
            }

            return $resolutions;
        }

        return [];
    }

    /**
     * @param ElementDescriptor|null $value
     * @param array $args
     * @param array $context
     *
     * @return array|null
     *
     * @throws \Exception
     */
    public function resolveDimensions($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        if ($value instanceof ElementDescriptor) {
            $thumbnailName = $args['thumbnail'] ?? null;
            $asset = $this->getAssetFromValue($value, $context);
            if (!$asset) {
                return null;
            }

            if ($asset instanceof Asset\Video) {
                $width = $asset->getCustomSetting('videoWidth');
                $height = $asset->getCustomSetting('videoHeight');

                if ($thumbnailName) {
                    $thumbnail = $asset->getImageThumbnail($thumbnailName);
                    $width = $thumbnail->getWidth();
                    $height = $thumbnail->getHeight();
                }

                return [
                    'width' => $width,
                    'height' => $height,
                ];
            }

            if (!$asset instanceof Asset\Image) {
                return null;
            }

            if (!$thumbnailName) {
                return [
                    'width' => $asset->getWidth(),
                    'height' => $asset->getHeight(),
                ];
            }

            $thumbnail = $this->getGraphQlService()->getAssetFieldHelper()
                ->getAssetThumbnail($asset, $thumbnailName, null, false, $value['editableCrop'] ?? null);

            $width = $thumbnail->getWidth();
            $height = $thumbnail->getHeight();

            return [
                'width' => $width,
                'height' => $height,
            ];
        }

        return [];
    }

    /**
     *
     * @throws Exception
     */
    public function resolveDuration(ElementDescriptor | null $value = null, array $context = []): ?float
    {
        if (!$value instanceof ElementDescriptor) {
            return null;
        }

        $asset = $this->getAssetFromValue($value, $context);

        if (!$asset instanceof Asset\Video) {
            return null;
        }

        return $asset->getDuration();
    }

    /**
     * @throws Exception
     */
    public function resolveVersion($value = null, $args = [], $context = [], ?ResolveInfo $resolveInfo = null)
    {
        $asset = $this->getAssetFromValue($value, $context);
        if ($asset) {
            foreach (array_reverse($asset->getVersions()) as $version) {
                if ($asset->getModificationDate() === $version->getDate()) {
                    return $version->getId();
                }
            }
        }

        return null;
    }

    /**
     * @return array{x: float, y: float}|null
     *
     * @throws Exception
     */
    public function resolveFocalPoints(?ElementDescriptor $value = null, array $context = []): ?array
    {
        $asset = $this->getAssetFromValue($value, $context);

        if (!$asset instanceof Asset\Image) {
            return null;
        }

        $x = $asset->getCustomSetting('focalPointX');
        $y = $asset->getCustomSetting('focalPointY');

        // returning an array of nulls would make the default field resolver resolve every
        // subfield on its own, so the response would contain {x: null, y: null} instead of null
        if ($x === null || $y === null) {
            return null;
        }

        return [
            'x' => (float) $x,
            'y' => (float) $y,
        ];
    }

    /**
     * @throws Exception
     */
    public function resolveModificationDate(
        ElementDescriptor $value
    ): ?string {
        $asset = $this->getAssetFromValue($value, []);
        if (!$asset) {
            return null;
        }

        return $this->getGraphQlService()->getFormattedDateTimeStringFromTimestamp(
            $asset->getModificationDate()
        );
    }

    /**
     * @throws Exception
     */
    public function resolveCreationDate(
        ElementDescriptor $value
    ): ?string {
        $asset = $this->getAssetFromValue($value, []);
        if (!$asset) {
            return null;
        }

        return $this->getGraphQlService()->getFormattedDateTimeStringFromTimestamp(
            $asset->getCreationDate()
        );
    }

    /**
     * @param ElementDescriptor $value
     * @param array $context
     *
     * @return Asset|null
     *
     * @throws \Exception
     */
    protected function getAssetFromValue($value, $context)
    {
        if (!$value instanceof ElementDescriptor) {
            return null;
        }

        $asset = Asset::getById($value['id']);

        if (!WorkspaceHelper::checkPermission($asset, 'read')) {
            return null;
        }

        return $asset;
    }
}
