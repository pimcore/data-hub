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

use Codeception\Test\Unit;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class OutputCacheServiceTest extends Unit
{
    private const ENDPOINT = '/api';

    private const CONTENT_TYPE = 'Content-Type';

    private const JSON_TYPE = 'application/json';

    private const QUERY_WITH_ID = 'query Q($id: ID) { a(id: $id) }';

    protected $container;

    protected $eventDispatcher;

    protected $request;

    protected $sut;

    protected function setUp(): void
    {
        $this->container = $this->createMock(ContainerBagInterface::class);
        $this->container->method('get')
            ->willReturn([
                'graphql' => [
                    'output_cache_enabled' => true,
                    'output_cache_lifetime' => 25,
                ],
            ]);

        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcher->method('dispatch')
            ->willReturnArgument(0);

        $this->sut = $this->getMockBuilder(OutputCacheService::class)
            ->setConstructorArgs([$this->container, $this->eventDispatcher])
            ->onlyMethods(['loadFromCache', 'saveToCache'])
            ->getMock();

        $payload = '{"query":"{\n  getProductCategoryListing {\n    edges {\n      node {\n        fullpath\n      }\n    }\n  }\n}","variables":null,"operationName":null}';
        $query = ['apikey' => 'super_secret_api_key'];
        $this->request = Request::create(self::ENDPOINT, 'POST', $query, [], [], [], $payload);
        $this->request->headers->set(self::CONTENT_TYPE, self::JSON_TYPE);
        $this->request->request->set('clientname', 'test-datahub-config');
    }

    public function testReturnNullWhenItemIsNotCached()
    {
        // Arrange
        $this->sut->method('loadFromCache')->willReturn(null);

        // Act
        $cacheItem = $this->sut->load($this->request);

        // Assert
        $this->assertEquals(null, $cacheItem);
    }

    public function testReturnItemWhenItIsCached()
    {
        // Arrange
        $response = new JsonResponse(['data' => 123]);
        $this->sut->method('loadFromCache')->willReturn($response);

        // Act
        $cacheItem = $this->sut->load($this->request);

        // Assert
        $this->assertEquals($response, $cacheItem);
    }

    public function testSaveItemWhenCacheIsEnabled()
    {
        // Arrange
        $this->sut
            ->expects($this->once())
            ->method('saveToCache');

        $response = new JsonResponse(['data' => 123]);

        // Act
        $this->sut->save($this->request, $response);
    }

    public function testIgnoreSaveWhenCacheIsDisabled()
    {
        // Arrange
        $this->container = $this->createMock(ContainerBagInterface::class);
        $this->container->method('get')
            ->willReturn([
                'graphql' => [
                    'output_cache_enabled' => false,
                ],
            ]);

        $this->sut = $this->getMockBuilder(OutputCacheService::class)
            ->setConstructorArgs([$this->container, $this->eventDispatcher])
            ->onlyMethods(['saveToCache'])
            ->getMock();

        $this->sut
            ->expects($this->never())
            ->method('saveToCache');

        $response = new JsonResponse(['data' => 123]);

        // Act
        $this->sut->save($this->request, $response);
    }

    public function testIgnoreLoadWhenCacheIsDisabled()
    {
        // Arrange
        $this->container = $this->createMock(ContainerBagInterface::class);
        $this->container->method('get')
        ->willReturn([
            'graphql' => [
                'output_cache_enabled' => false,
            ],
        ]);

        $this->sut = $this->getMockBuilder(OutputCacheService::class)
            ->setConstructorArgs([$this->container, $this->eventDispatcher])
            ->onlyMethods(['loadFromCache'])
            ->getMock();

        $this->sut
            ->expects($this->never())
            ->method('loadFromCache');

        $response = new JsonResponse(['data' => 123]);

        // Act
        $this->sut->save($this->request, $response);
    }

    public function testIgnoreCacheWhenRequestParameterIsPassed()
    {
        // Arrange
        $response = new JsonResponse(['data' => 123]);
        $this->sut->method('loadFromCache')->willReturn($response);
        $this->request->query->set('pimcore_nocache', 'true');

        // Act
        $cacheItem = $this->sut->load($this->request);

        // Assert
        $this->assertTrue(\Pimcore::inDebugMode());
        $this->assertEquals(null, $cacheItem);
    }

    public function testMultipartRequestIsNeverCached()
    {
        $body = "--b\r\nContent-Disposition: form-data; name=\"operations\"\r\n\r\n{}\r\n--b--";
        $request = Request::create(self::ENDPOINT, 'POST', [], [], [], [], $body);
        $request->headers->set(self::CONTENT_TYPE, 'multipart/form-data; boundary=b');

        $this->sut->expects($this->never())->method('loadFromCache');
        $this->sut->expects($this->never())->method('saveToCache');

        $this->assertNull($this->sut->load($request));
        $this->sut->save($request, new JsonResponse(['data' => 123]));
    }

    public function testRequestWithoutJsonBodyIsNeverCached()
    {
        $request = Request::create(self::ENDPOINT, 'GET');

        $this->sut->expects($this->never())->method('loadFromCache');
        $this->sut->expects($this->never())->method('saveToCache');

        $this->assertNull($this->sut->load($request));
        $this->sut->save($request, new JsonResponse(['data' => 123]));
    }

    /**
     * @dataProvider uncacheableQueryProvider
     */
    public function testMutationsAndInvalidDocumentsAreNeverCached(string $query)
    {
        $request = $this->jsonRequest(['query' => $query]);

        $this->sut->expects($this->never())->method('loadFromCache');
        $this->sut->expects($this->never())->method('saveToCache');

        $this->assertNull($this->sut->load($request));
        $this->sut->save($request, new JsonResponse(['data' => 123]));
    }

    public static function uncacheableQueryProvider(): array
    {
        return [
            'mutation' => ['mutation { createAsset(path: "/a", filename: "b.txt") { success } }'],
            'anonymous mutation operation only' => ['mutation { x }'],
            'query and mutation' => ['query Q { a } mutation M { b }'],
            'syntax error' => ['{ a'],
            'empty' => [''],
        ];
    }

    public function testQueryWithOperationNameIsCached()
    {
        $this->sut->expects($this->once())->method('saveToCache');

        $request = $this->jsonRequest(['query' => 'query Q { a }', 'operationName' => 'Q']);
        $this->sut->save($request, new JsonResponse([]));
    }

    public function testValuesOfDifferentTypesResultInDifferentKeys()
    {
        $keys = [];
        $this->sut->method('loadFromCache')->willReturnCallback(function ($key) use (&$keys) {
            $keys[] = $key;

            return null;
        });

        $variants = [1, '1', true, false, null, '', 0, '0', [], 1.5];
        foreach ($variants as $value) {
            $this->sut->load($this->jsonRequest(['query' => self::QUERY_WITH_ID, 'variables' => ['id' => $value]]));
        }

        $this->assertCount(count($variants), $keys);
        $this->assertCount(count($variants), array_unique($keys));
    }

    public function testSameRequestResultsInSameKey()
    {
        $keys = [];
        $this->sut->method('loadFromCache')->willReturnCallback(function ($key) use (&$keys) {
            $keys[] = $key;

            return null;
        });

        $this->sut->load($this->jsonRequest(['query' => '{ a }', 'variables' => ['id' => 1]]));
        $this->sut->load($this->jsonRequest(['query' => '{ a }', 'variables' => ['id' => 1]]));

        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
    }

    public function testRequestThatCannotBeEncodedIsNeverCached()
    {
        // 1e999 is decoded to INF, which json_encode cannot encode
        $request = Request::create(
            self::ENDPOINT,
            'POST',
            [],
            [],
            [],
            [],
            '{"query":"query Q($x: Float) { a(x: $x) }","variables":{"x":1e999}}'
        );
        $request->headers->set(self::CONTENT_TYPE, self::JSON_TYPE);

        $this->sut->expects($this->never())->method('loadFromCache');
        $this->sut->expects($this->never())->method('saveToCache');

        $this->assertNull($this->sut->load($request));
        $this->sut->save($request, new JsonResponse(['data' => 123]));
    }

    private function jsonRequest(array $payload): Request
    {
        $request = Request::create(self::ENDPOINT, 'POST', [], [], [], [], json_encode($payload));
        $request->headers->set(self::CONTENT_TYPE, self::JSON_TYPE);

        return $request;
    }
}
