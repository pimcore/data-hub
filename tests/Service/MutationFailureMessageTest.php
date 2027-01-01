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
use Doctrine\DBAL\Exception as DbalException;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\ClassTypeDefinitions;
use Pimcore\Bundle\DataHubBundle\GraphQL\Mutation\MutationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Cache;
use Pimcore\Cache\Core\CoreCacheHandler;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Loader\ImplementationLoader\LoaderInterface;
use Pimcore\Model\AbstractModel;
use Pimcore\Model\Asset;
use Pimcore\Model\Dao\AbstractDao;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\Document;
use Pimcore\Model\Factory;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The create and update mutations answer a failed save with a generic text when the cause is a database or PHP error
 * (and log the real text), and keep every other exception text. The delete mutations are covered by
 * DeleteMutationWorkspaceTest.
 */
class MutationFailureMessageTest extends Unit
{
    private const CONFIG_NAME = 'mutation_failure_message_test';

    private const CLASS_NAME = 'Product';

    private const PARENT_ID = 20;

    private const TARGET_ID = 21;

    private const SECRET = 'secret_table';

    private const LOCKED = 'element is locked';

    private const UPDATING_FAILED = 'updating failed';

    private ?KernelInterface $previousKernel;

    private AbstractLogger $logger;

    private ?CoreCacheHandler $previousCacheHandler;

    private array $previousDaoClasses = [];

    private array $previousDefinitions = [];

    /** @var array<string, array{bool, mixed}> */
    private array $previousCache = [];

    protected function setUp(): void
    {
        $this->previousKernel = \Pimcore::getKernel();

        $container = new Container();
        $container->set('event_dispatcher', new EventDispatcher());
        $this->logger = $this->collectingLogger();
        $container->set('monolog.logger.pimcore', $this->logger);
        $container->set('request_stack', new RequestStack());
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $this->setKernel($kernel);

        $cacheHandler = $this->createMock(CoreCacheHandler::class);
        $cacheHandler->method('load')->willReturn(false);
        $property = new ReflectionProperty(Cache::class, 'handler');
        $this->previousCacheHandler = $property->getValue();
        $property->setValue(null, $cacheHandler);

        $this->fakeClassListing();

        // the type the create and update mutations of the class return
        $this->previousDefinitions = ClassTypeDefinitions::$definitions;
        ClassTypeDefinitions::$definitions[self::CLASS_NAME] = new ObjectType(
            ['name' => self::CLASS_NAME, 'fields' => []]
        );
    }

    protected function tearDown(): void
    {
        $this->setKernel($this->previousKernel);
        ClassTypeDefinitions::$definitions = $this->previousDefinitions;
        (new ReflectionProperty(Cache::class, 'handler'))->setValue(null, $this->previousCacheHandler);
        (new ReflectionProperty(AbstractModel::class, 'daoClassCache'))->setValue(null, $this->previousDaoClasses);
        foreach ($this->previousCache as $key => [$wasRegistered, $value]) {
            if ($wasRegistered) {
                RuntimeCache::set($key, $value);
            } elseif (RuntimeCache::isRegistered($key)) {
                RuntimeCache::getInstance()->offsetUnset($key);
            }
        }
    }

    /**
     * @return array<string, array{string, string, class-string, int, string, string}>
     *     mutation, element type, element class, failing save, generic text, text of a plain exception
     */
    public static function failingSaves(): array
    {
        return [
            'updateAssetFolder' => [
                'updateAssetFolder', 'asset', Asset\Folder::class, 1, self::UPDATING_FAILED, self::LOCKED,
            ],
            'updateObjectFolder' => [
                'updateObjectFolder', 'object', DataObject\Folder::class, 1, self::UPDATING_FAILED, self::LOCKED,
            ],
            'updateDocumentFolder' => [
                'updateDocumentFolder', 'document', Document\Folder::class, 1, self::UPDATING_FAILED, self::LOCKED,
            ],
            'update<Class>' => [
                'update' . self::CLASS_NAME, 'object', DataObject\Concrete::class, 1,
                self::UPDATING_FAILED, self::LOCKED,
            ],
            'create<Class>, first save' => [
                'create' . self::CLASS_NAME, 'object', DataObject\Concrete::class, 1,
                self::UPDATING_FAILED, self::LOCKED,
            ],
            'create<Class>, second save' => [
                'create' . self::CLASS_NAME, 'object', DataObject\Concrete::class, 2, 'creating failed',
                'creating failed: ' . self::LOCKED,
            ],
            'createAsset' => [
                'createAsset', 'asset', Asset\Text::class, 1, 'saving failed', 'saving failed: ' . self::LOCKED,
            ],
        ];
    }

    /**
     * @return array<string, array{\Throwable}>
     */
    public static function internalErrors(): array
    {
        $dbal = new class('table secret_table not found') extends \RuntimeException implements DbalException {
        };

        return [
            'database exception' => [$dbal],
            'database exception wrapped by another one' => [new \Exception('wrapper', 0, $dbal)],
            'PDO exception' => [new \PDOException('table secret_table not found')],
            'PHP warning as exception' => [new \ErrorException('secret_table: file_put_contents(/var/www/x)')],
        ];
    }

    /**
     * @dataProvider failingSaves
     */
    public function testInternalErrorGivesAGenericTextAndIsLogged(
        string $mutation,
        string $type,
        string $class,
        int $failingSave,
        string $generic
    ): void {
        foreach (static::internalErrors() as [$error]) {
            $this->logger->messages = [];

            $result = $this->mutate($mutation, $type, $class, $error, $failingSave);

            $this->assertFalse($result['success'], $mutation);
            $this->assertSame($generic, $result['message'], $mutation . ' ' . $error::class);
            $this->assertStringContainsString(self::SECRET, implode("\n", $this->logger->messages));
        }
    }

    /**
     * @dataProvider failingSaves
     */
    public function testOtherExceptionTextsStayForTheClient(
        string $mutation,
        string $type,
        string $class,
        int $failingSave,
        string $generic,
        string $plainText
    ): void {
        $result = $this->mutate($mutation, $type, $class, new \Exception(self::LOCKED), $failingSave);

        $this->assertFalse($result['success']);
        $this->assertSame($plainText, $result['message']);
        $this->assertSame([], $this->logger->messages);
    }

    /**
     * Resolves the given create or update mutation; the save of the element throws the given error.
     *
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private function mutate(string $mutation, string $type, string $class, \Throwable $error, int $failingSave): array
    {
        $mutationType = (new \ReflectionClass(MutationType::class))->newInstanceWithoutConstructor();
        $mutationType->setGraphQLService($this->graphQlService());
        $mutationType->setOmitPermissionCheck(true);
        (new ReflectionProperty($mutationType, 'eventDispatcher'))->setValue($mutationType, new EventDispatcher());

        $element = $this->failingElement($type, $class, $error, $failingSave);
        $factory = new Factory([$this->loaderOf($element)]);
        (new ReflectionProperty($mutationType, 'modelFactory'))->setValue($mutationType, $factory);

        $writable = ['create' => true, 'update' => true];
        $context = ['clientname' => '', 'configuration' => new Configuration('graphql', '/', self::CONFIG_NAME, [
            'schema' => [
                'specialEntities' => [
                    'asset' => $writable,
                    'asset_folder' => $writable,
                    'object_folder' => $writable,
                    'document_folder' => $writable,
                ],
                'mutationEntities' => [self::CLASS_NAME => $writable],
            ],
        ])];

        $config = ['fields' => []];
        $mutationType->buildDataObjectMutations($config, $context);
        $mutationType->buildCreateAssetMutation($config, $context);
        foreach (['asset', 'object', 'document'] as $folderType) {
            $mutationType->buildUpdateFolderMutation($folderType, $config, $context);
        }

        $args = ['id' => self::TARGET_ID, 'parentId' => self::PARENT_ID, 'key' => 'new', 'filename' => 'new.txt'];
        $args['type'] = 'text';
        if ($mutation === 'createAsset') {
            $this->cacheElement('asset', self::PARENT_ID, $this->parentFolder('asset'));
            // the mutation builds the asset itself: a class that fails on save stands in for the asset type
            $args['type'] = $this->failingAssetType($error);
        }

        $resolve = $config['fields'][$mutation]['resolve'];

        return $resolve(null, $args, $context, $this->createMock(ResolveInfo::class));
    }

    /**
     * An element of the given class whose save throws the error at the given call and is fine at the others. It is
     * found by its id; as created element it is the one the model factory builds.
     *
     * @param class-string $class
     */
    private function failingElement(string $type, string $class, \Throwable $error, int $failingSave): object
    {
        $this->cacheElement($type, self::PARENT_ID, $this->parentFolder($type));

        $isObject = $class === DataObject\Concrete::class;
        $element = $this->getMockBuilder($class)
            ->onlyMethods(['save', 'getParent'])
            ->getMock();
        $calls = 0;
        $element->method('save')->willReturnCallback(
            function () use (&$calls, $failingSave, $error, $element) {
                if (++$calls === $failingSave) {
                    throw $error;
                }

                return $element;
            }
        );
        $element->method('getParent')->willReturn($this->parentFolder($type));
        $element->setId(self::TARGET_ID);
        $element->setParentId(self::PARENT_ID);
        $element->setPath('/shop/');
        if ($isObject) {
            $element->setClassId(self::CLASS_NAME);
        }
        $element instanceof Asset ? $element->setFilename('target') : $element->setKey('target');
        $this->cacheElement($type, self::TARGET_ID, $element);

        return $element;
    }

    /**
     * The service is final and needs the whole container: only the two lookups of the createAsset mutation are set.
     */
    private function graphQlService(): Service
    {
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $assetTypes = new Container();
        $generator = new class() {
            public function build(): Type
            {
                return Type::string();
            }
        };
        $assetTypes->set('asset', $generator);
        (new ReflectionProperty($service, 'assetTypeGeneratorFactories'))->setValue($service, $assetTypes);
        (new ReflectionProperty($service, 'assetDataTypes'))->setValue($service, ['asset_input' => Type::string()]);

        return $service;
    }

    /**
     * A loader for the model factory that builds the given element.
     */
    private function loaderOf(object $element): LoaderInterface
    {
        return new class($element) implements LoaderInterface {
            public function __construct(private readonly object $element)
            {
            }

            public function supports(string $name): bool
            {
                return true;
            }

            public function build(string $name, array $params = []): mixed
            {
                return $this->element;
            }
        };
    }

    private function parentFolder(string $type): object
    {
        $folderClass = match ($type) {
            'asset' => Asset\Folder::class,
            'object' => DataObject\Folder::class,
            'document' => Document\Folder::class,
        };
        $parent = new $folderClass();
        $parent->setId(self::PARENT_ID);
        $parent->setPath('/');

        return $parent;
    }

    private function cacheElement(string $type, int $id, object $element): void
    {
        $key = $type . '_' . $id;
        $registered = RuntimeCache::isRegistered($key);
        $this->previousCache[$key] ??= [$registered, $registered ? RuntimeCache::get($key) : null];
        RuntimeCache::set($key, $element);
    }

    /**
     * createAsset instantiates `Asset\<Type>`: this registers a text asset class whose save throws the error.
     */
    private function failingAssetType(\Throwable $error): string
    {
        $alias = Asset::class . '\\Failingsave';
        if (!class_exists($alias, false)) {
            $asset = new class() extends Asset\Text {
                public static ?\Throwable $error = null;

                public function save(array $parameters = []): static
                {
                    throw static::$error;
                }
            };
            class_alias($asset::class, $alias);
        }
        $alias::$error = $error;

        return 'failingsave';
    }

    private function collectingLogger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }

    /**
     * The create and update mutations are only built for an existing class: answer the class listing without a
     * database.
     */
    private function fakeClassListing(): void
    {
        $dao = new class() extends AbstractDao {
            public function configure(): void
            {
                // no database connection
            }

            public function load(): array
            {
                $class = new ClassDefinition();
                $class->setId('Product');
                $class->setName('Product');
                $this->model->setClasses([$class]);

                return [$class];
            }
        };

        $property = new ReflectionProperty(AbstractModel::class, 'daoClassCache');
        $this->previousDaoClasses = $property->getValue();
        $property->setValue(null, [ClassDefinition\Listing::class => $dao::class] + $this->previousDaoClasses);
    }

    private function setKernel(?KernelInterface $kernel): void
    {
        $property = new ReflectionProperty(\Pimcore::class, 'kernel');
        $property->setValue(null, $kernel);
    }
}
