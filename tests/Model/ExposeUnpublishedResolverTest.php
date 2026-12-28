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

namespace Pimcore\Bundle\DataHubBundle\Tests\Model;

use GraphQL\Utils\SchemaPrinter;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassTypeDefinitions;
use Pimcore\Bundle\DataHubBundle\GraphQL\ElementDescriptor;
use Pimcore\Bundle\DataHubBundle\GraphQL\Exception\ClientSafeException;
use Pimcore\Bundle\DataHubBundle\GraphQL\Query\QueryType as RootQueryType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Resolver\QueryType;
use Pimcore\Localization\LocaleServiceInterface;
use Pimcore\Model\DataObject\AbstractObject;
use Pimcore\Model\DataObject\Concrete;
use Pimcore\Model\Document;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The `exposeUnpublished` security setting on the single getters the root query binds and on the
 * object listing: every one of them has to give the same answer for an unpublished element.
 *
 * The folder getters, `parent` and the tree fields are in
 * {@see ExposeUnpublishedFolderAndTreeTest}; the fixture both share is in
 * {@see ExposeUnpublishedTestCase}.
 */
class ExposeUnpublishedResolverTest extends ExposeUnpublishedTestCase
{
    /**
     * An id no element has, for the message the unpublished object has to be answered with.
     */
    private const MISSING_ID = 999999999;

    private const OBJECT_WITH_ID = "object with id:'";

    private const OBJECT_WITH_FULLPATH = "object with fullpath:'";

    private const NOT_FOUND = "' not found";

    public function testUnpublishedObjectByIdIsAnsweredLikeAnIdThatDoesNotExist(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $this->assertSame(
            self::OBJECT_WITH_ID . $object->getId() . self::NOT_FOUND,
            $this->objectGetterError(['id' => $object->getId()], $configuration)
        );
        $this->assertSame(
            self::OBJECT_WITH_ID . self::MISSING_ID . self::NOT_FOUND,
            $this->objectGetterError(['id' => self::MISSING_ID], $configuration)
        );
    }

    public function testUnpublishedObjectByFullpathIsAnsweredLikeAFullpathThatDoesNotExist(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);
        $missingPath = $object->getRealFullPath() . '-does-not-exist';

        $this->assertSame(
            self::OBJECT_WITH_FULLPATH . $object->getRealFullPath() . self::NOT_FOUND,
            $this->objectGetterError(['fullpath' => $object->getRealFullPath()], $configuration)
        );
        $this->assertSame(
            self::OBJECT_WITH_FULLPATH . $missingPath . self::NOT_FOUND,
            $this->objectGetterError(['fullpath' => $missingPath], $configuration)
        );
    }

    /**
     * The query the getter builds only hides the object while the ambient static is on, so the gate
     * has to be applied to the loaded element as well.
     */
    public function testUnpublishedObjectIsHiddenWhileTheAmbientHideUnpublishedIsOff(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);
        AbstractObject::setHideUnpublished(false);

        $this->assertSame(
            self::OBJECT_WITH_ID . $object->getId() . self::NOT_FOUND,
            $this->objectGetterError(['id' => $object->getId()], $configuration)
        );
    }

    public function testPublishedObjectIsReturnedWhileTheSettingIsOff(): void
    {
        $object = $this->object(true);
        $configuration = $this->useConfiguration(false);

        $result = $this->objectGetter($configuration, $object->getId());

        $this->assertSame($object->getId(), $result['id']);
    }

    public function testUnpublishedObjectIsReturnedWhileTheSettingIsOn(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $result = $this->objectGetter($configuration, $object->getId());

        $this->assertSame($object->getId(), $result['id']);
    }

    /**
     * A mutation result is resolved by the same resolver, built without the enforcement flag
     * (src/GraphQL/Mutation/MutationType.php), so it still answers for the object it just wrote.
     */
    public function testTheMutationResultPathDoesNotEnforceTheSetting(): void
    {
        $object = $this->object(false);
        $configuration = $this->useConfiguration(false);

        $result = $this->objectGetter($configuration, $object->getId(), false);

        $this->assertSame($object->getId(), $result['id']);
    }

    /**
     * Every root query field binds the resolver that getResolver() builds, so that is where the
     * enforcement has to be switched on.
     */
    public function testTheResolverTheRootQueriesBindEnforcesTheSetting(): void
    {
        $unpublished = $this->document(false);
        $published = $this->document(true);
        $configuration = $this->useConfiguration(false);
        $context = $this->context($configuration);
        $resolver = $this->rootQueryResolver();

        $this->assertNull(
            $resolver->resolveDocumentGetter(null, ['id' => $unpublished->getId()], $context, $this->resolveInfo())
        );

        $result = $resolver->resolveDocumentGetter(
            null,
            ['id' => $published->getId()],
            $context,
            $this->resolveInfo()
        );

        $this->assertSame($published->getId(), $result['id'] ?? null);
    }

    public function testListingRefusesPublishedFalseWhileTheSettingIsOff(): void
    {
        $published = $this->object(true);
        $configuration = $this->useConfiguration(false);

        try {
            $this->listedIds($configuration, ['ids' => [$published->getId()], 'published' => false]);
            $this->fail('a listing may not accept published: false while the setting is off');
        } catch (ClientSafeException $exception) {
            $this->assertStringContainsString('exposeUnpublished', $exception->getMessage());
        }
    }

    public function testListingAcceptsPublishedFalseWhileTheSettingIsOn(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(true);

        $ids = $this->listedIds($configuration, [
            'ids' => [$published->getId(), $unpublished->getId()],
            'published' => false,
        ]);

        $this->assertSame([$published->getId(), $unpublished->getId()], $ids);
    }

    public function testListingLeavesOutUnpublishedObjectsWhileTheSettingIsOff(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(false);
        // the listing's own condition has to hide it, not the ambient static
        AbstractObject::setHideUnpublished(false);

        $args = ['ids' => [$published->getId(), $unpublished->getId()]];

        $this->assertSame([$published->getId()], $this->listedIds($configuration, $args));
        $this->assertSame(1, $this->listedTotalCount($configuration, $args));
    }

    public function testListingReturnsUnpublishedObjectsWhileTheSettingIsOn(): void
    {
        $published = $this->object(true);
        $unpublished = $this->object(false);
        $configuration = $this->useConfiguration(true);
        AbstractObject::setHideUnpublished(false);

        $args = ['ids' => [$published->getId(), $unpublished->getId()]];

        $this->assertSame([$published->getId(), $unpublished->getId()], $this->listedIds($configuration, $args));
    }

    public function testUnpublishedDocumentResolvesToNullWhileTheSettingIsOff(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(false);

        $this->assertNull($this->documentGetter($document, $configuration));
    }

    public function testPublishedDocumentIsReturnedWhileTheSettingIsOff(): void
    {
        $document = $this->document(true);
        $configuration = $this->useConfiguration(false);

        $this->assertSame($document->getId(), $this->documentGetter($document, $configuration)['id'] ?? null);
    }

    public function testUnpublishedDocumentIsReturnedWhileTheSettingIsOn(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(true);

        $this->assertSame($document->getId(), $this->documentGetter($document, $configuration)['id'] ?? null);
    }

    /**
     * Create and update document mutations return the written document through a resolver built
     * without the enforcement flag (src/GraphQL/Mutation/MutationType.php), so an unpublished
     * document is still returned while the setting is off.
     */
    public function testTheDocumentMutationResultPathDoesNotEnforceTheSetting(): void
    {
        $document = $this->document(false);
        $configuration = $this->useConfiguration(false);

        $result = $this->documentGetter($document, $configuration, false);

        $this->assertSame($document->getId(), $result['id'] ?? null);
    }

    /**
     * The same type, built twice from configurations that differ only in the setting, prints the same
     * fields and arguments, so introspection cannot tell the two endpoints apart.
     */
    public function testTheQuerySchemaIsIdenticalWhateverTheSetting(): void
    {
        $off = $this->printedQueryType(false);
        $on = $this->printedQueryType(true);

        $this->assertSame($off, $on);
        $this->assertStringContainsString('published: Boolean', $off);
        $this->assertStringNotContainsString('exposeUnpublished', $off);
    }

    /**
     * The root query type as the schema build produces it, printed on its own rather than through a
     * Schema. A build hands out fresh instances of the types it builds while others are cached and
     * reused, so a Schema built here — after every other case in these classes has already brought the
     * document and object types into the process — reaches two generations of the same named type and
     * graphql-php refuses it ("Schema must contain unique named types but contains multiple types named
     * document_email"). That is a property of the bundle's type registry rather than of this setting,
     * and every field and argument the setting could differ in is on this one type.
     */
    private function printedQueryType(bool $exposeUnpublished): string
    {
        $configuration = $this->useConfiguration($exposeUnpublished);
        $context = ['clientname' => self::CLIENT_NAME, self::CONFIGURATION => $configuration];

        ClassTypeDefinitions::build($this->service, $context);
        $queryType = new RootQueryType(
            $this->service,
            \Pimcore::getContainer()->get(LocaleServiceInterface::class),
            // Pimcore\Model\Factory is not a public service; this is the public alias core keeps for it
            \Pimcore::getContainer()->get('pimcore.model.factory'),
            new EventDispatcher(),
            [],
            $context
        );

        return SchemaPrinter::printType($queryType);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function objectGetterError(array $args, Configuration $configuration): string
    {
        try {
            $this->objectResolver($configuration)
                ->resolveObjectGetter(null, $args, $this->context($configuration), $this->resolveInfo());
        } catch (ClientSafeException $exception) {
            return $exception->getMessage();
        }

        $this->fail('the object getter answered for ' . json_encode($args));
    }

    /**
     * The object getter answers with the descriptor itself, where the document getter answers with its
     * array copy; both are read by key here.
     *
     * @return ElementDescriptor|array<string, mixed>|null
     */
    private function objectGetter(
        Configuration $configuration,
        int $id,
        bool $enforce = true
    ): ElementDescriptor|array|null {
        return $this->objectResolver($configuration, $enforce)
            ->resolveObjectGetter(null, ['id' => $id], $this->context($configuration), $this->resolveInfo());
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return int[]
     */
    private function listedIds(Configuration $configuration, array $args): array
    {
        $connection = $this->objectResolver($configuration)
            ->resolveListing(null, $args, $this->context($configuration), $this->resolveInfo());

        $ids = array_map(
            static fn (Concrete $object): int => $object->getId(),
            $connection['edges']()
        );
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function listedTotalCount(Configuration $configuration, array $args): int
    {
        $connection = $this->objectResolver($configuration)
            ->resolveListing(null, $args, $this->context($configuration), $this->resolveInfo());

        return $connection['totalCount']();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function documentGetter(
        Document $document,
        Configuration $configuration,
        bool $enforce = true
    ): ?array {
        return $this->objectResolver($configuration, $enforce)->resolveDocumentGetter(
            null,
            ['id' => $document->getId()],
            $this->context($configuration),
            $this->resolveInfo()
        );
    }

    /**
     * The resolver the root query fields bind, built the way the schema builds it. The root type is
     * final and its constructor builds the whole schema, so only the factory method is exercised.
     */
    private function rootQueryResolver(): QueryType
    {
        $rootQueryType = (new \ReflectionClass(RootQueryType::class))->newInstanceWithoutConstructor();
        $dispatcherProperty = new \ReflectionProperty(RootQueryType::class, 'eventDispatcher');
        $dispatcherProperty->setValue($rootQueryType, new EventDispatcher());
        (new \ReflectionProperty(RootQueryType::class, 'graphQlService'))->setValue($rootQueryType, $this->service);

        return \Closure::bind(
            static fn (RootQueryType $queryType): QueryType => $queryType->getResolver(),
            null,
            RootQueryType::class
        )($rootQueryType);
    }
}
