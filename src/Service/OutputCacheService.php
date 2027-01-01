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

namespace Pimcore\Bundle\DataHubBundle\Service;

use GraphQL\Error\SyntaxError;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\OutputCachePreLoadEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model\OutputCachePreSaveEvent;
use Pimcore\Bundle\DataHubBundle\Event\GraphQL\OutputCacheEvents;
use Pimcore\Logger;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class OutputCacheService implements OutputCacheServiceInterface
{
    /**
     * @var bool
     */
    private $cacheEnabled = false;

    /**
     * The cached items lifetime in seconds
     *
     * @var int
     */
    private $lifetime = 30;

    /**
     * @var EventDispatcherInterface
     */
    public $eventDispatcher;

    public function __construct(ContainerBagInterface $container, EventDispatcherInterface $eventDispatcher)
    {
        $this->eventDispatcher = $eventDispatcher;

        $dataHubConfig = $container->get('pimcore_data_hub');
        if (isset($dataHubConfig['graphql'])) {
            if (isset($dataHubConfig['graphql']['output_cache_enabled'])) {
                $this->cacheEnabled = filter_var($dataHubConfig['graphql']['output_cache_enabled'], FILTER_VALIDATE_BOOLEAN);
            }

            if (isset($dataHubConfig['graphql']['output_cache_lifetime'])) {
                $this->lifetime = intval($dataHubConfig['graphql']['output_cache_lifetime']);
            }
        }
    }

    /**
     *
     * @return mixed
     */
    public function load(Request $request)
    {
        $cacheKey = $this->computeKey($request);
        if ($cacheKey === null || !$this->useCache($request)) {
            return null;
        }

        return $this->loadFromCache($cacheKey);
    }

    /**
     * @param array $extraTags
     *
     */
    public function save(Request $request, JsonResponse $response, $extraTags = []): void
    {
        $cacheKey = $this->computeKey($request);
        if ($cacheKey !== null && $this->useCache($request)) {
            $clientname = $request->attributes->getString('clientname');
            $extraTags = array_merge(['output', 'datahub', $clientname], $extraTags);

            $event = new OutputCachePreSaveEvent($request, $response);
            $this->eventDispatcher->dispatch($event, OutputCacheEvents::PRE_SAVE);

            $this->saveToCache($cacheKey, $response, $extraTags);
        }
    }

    /**
     * @param string $key
     *
     * @return mixed
     */
    protected function loadFromCache($key)
    {
        Logger::debug('Loading from cache!');

        return \Pimcore\Cache::load($key);
    }

    /**
     * @param string $key
     * @param mixed $item
     * @param array $tags
     *
     */
    protected function saveToCache($key, $item, $tags = []): void
    {
        $ret = \Pimcore\Cache::save($item, $key, $tags, $this->lifetime);
        Logger::debug('Saved to cache! Ret: ' . print_r($ret, true));
    }

    /**
     * Returns the cache key of the request, or null when the request must not be cached: anything but a JSON
     * document (e.g. multipart uploads), documents that cannot be parsed and documents containing a mutation.
     */
    private function computeKey(Request $request): ?string
    {
        $contentType = $request->headers->get('content-type') ?? '';
        if (mb_stripos($contentType, 'multipart/form-data') !== false) {
            return null;
        }

        $input = json_decode($request->getContent());
        if (!$input instanceof \stdClass || !$this->isQueryOnly($input->query ?? null)) {
            return null;
        }

        // json_encode keeps the types of the values, so 1, "1" and true result in different keys
        $content = json_encode($input);
        if ($content === false) {
            // e.g. numbers that overflow to INF: the request cannot be keyed, so it is not cached
            return null;
        }

        $clientname = $request->attributes->getString('clientname');

        return hash('sha256', 'output_' . $clientname . $content);
    }

    private function isQueryOnly(mixed $query): bool
    {
        if (!is_string($query) || $query === '') {
            return false;
        }

        try {
            $document = Parser::parse($query, ['noLocation' => true]);
        } catch (SyntaxError) {
            return false;
        }

        foreach ($document->definitions as $definition) {
            if ($definition instanceof OperationDefinitionNode && $definition->operation !== 'query') {
                return false;
            }
        }

        return true;
    }

    private function useCache(Request $request): bool
    {
        if (!$this->cacheEnabled) {
            Logger::debug('Output cache is disabled');

            return false;
        }

        if (\Pimcore::inDebugMode()) {
            $disableCacheForSingleRequest = filter_var($request->query->get('pimcore_nocache', 'false'), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->query->get('pimcore_outputfilters_disabled', 'false'), FILTER_VALIDATE_BOOLEAN);

            if ($disableCacheForSingleRequest) {
                Logger::debug('Output cache is disabled for this request');

                return false;
            }
        }

        // So far, cache will be used, unless the listener denies it
        $event = new OutputCachePreLoadEvent($request, true);
        $this->eventDispatcher->dispatch($event, OutputCacheEvents::PRE_LOAD);

        return $event->isUseCache();
    }
}
