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

namespace Pimcore\Bundle\DataHubBundle\Event\GraphQL\Model;

use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Lets a listener add fields to the GraphQL `asset` type of the endpoint that is being built.
 */
final class AssetTypeFieldsEvent extends Event
{
    /**
     * @param array<string, mixed> $fields the fields the type has so far, keyed by field name
     * @param Configuration|null $configuration the endpoint the schema is built for, null outside of an endpoint
     *                                          request
     * @param Service $graphQlService builds the shared types, e.g. `buildGeneralType('anytarget')` for the union
     *                                of the elements the endpoint exposes
     */
    public function __construct(
        private array $fields,
        private readonly ?Configuration $configuration,
        private readonly Service $graphQlService,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function hasField(string $name): bool
    {
        return array_key_exists($name, $this->fields);
    }

    /**
     * @param array<string, mixed>|Type $field a webonyx field definition: a type, or an array with `type`, `args`,
     *                                         `resolve`, ...
     *
     * @throws \InvalidArgumentException when the type already has a field of that name; check hasField() first
     */
    public function addField(string $name, array|Type $field): void
    {
        if ($this->hasField($name)) {
            throw new \InvalidArgumentException(sprintf('The GraphQL asset type already has a field "%s".', $name));
        }

        $this->fields[$name] = $field;
    }

    /**
     * The endpoint configuration the schema is built for, e.g. to check which special entities it enables.
     */
    public function getConfiguration(): ?Configuration
    {
        return $this->configuration;
    }

    public function getGraphQlService(): Service
    {
        return $this->graphQlService;
    }
}
