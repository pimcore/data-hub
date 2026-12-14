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

namespace Pimcore\Bundle\DataHubBundle\Tests\Controller;

use Codeception\Test\Unit;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Symfony\Component\HttpFoundation\Request;

class CheckConsumerPermissionsServiceTest extends Unit
{
    const CORRECT_API_KEY = 'correct_key';

    public function testSecurityCheckFailsWhenNoApiKeyInRequest()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                 'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                 'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request();

        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        // Assert
        $this->assertFalse($result);
    }

    public function testSecurityCheckFailsWhenInvalidApiKeyInRequest()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request(['apikey' => 'wrong_key']);

        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        //Assert
        $this->assertFalse($result);
    }

    public function testSecurityCheckPassesWhenCorrectApiKeyInQuery()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request(['apikey' => self::CORRECT_API_KEY]);

        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        // Assert
        $this->assertTrue($result);
    }

    public function testSecurityCheckPassesWhenCorrectApiKeyInApikeyHeader()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request();
        $request->headers->set('apikey', self::CORRECT_API_KEY);

        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        // Assert
        $this->assertTrue($result);
    }

    public function testSecurityCheckPassesWhenCorrectXApiKeyInApikeyHeader()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request();
        $request->headers->set('X-API-Key', self::CORRECT_API_KEY);
        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        // Assert
        $this->assertTrue($result);
    }

    public function testSecurityCheckPrioritizesHeaderOverQueryParam()
    {
        // Arrange
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn([
                'method' => Configuration::SECURITYCONFIG_AUTH_APIKEY,
                'apikey' => self::CORRECT_API_KEY,
            ]);
        $request = new Request(['apikey', 'wrong_key']);
        $request->headers->set('apikey', self::CORRECT_API_KEY);
        // System under Test
        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();
        // Act
        $result = $sut->performSecurityCheck($request, $configuration);
        // Assert
        $this->assertTrue($result);
    }

    /**
     * A new endpoint from an agent proposal has no security section until a person sets one.
     */
    public function testSecurityCheckFailsWhenNoSecurityIsSet(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')->willReturn([]);
        $request = new Request(['apikey' => self::CORRECT_API_KEY]);

        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();

        $this->assertFalse($sut->performSecurityCheck($request, $configuration));
    }

    public function testSecurityCheckFailsWhenTheApiKeyMethodHasNoKey(): void
    {
        $configuration = $this->createMock(Configuration::class);
        $configuration->method('getSecurityConfig')
            ->willReturn(['method' => Configuration::SECURITYCONFIG_AUTH_APIKEY]);
        $request = new Request();

        $sut = new \Pimcore\Bundle\DataHubBundle\Service\CheckConsumerPermissionsService();

        $this->assertFalse($sut->performSecurityCheck($request, $configuration));
    }
}
