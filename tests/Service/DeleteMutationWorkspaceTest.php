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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use GraphQL\Type\Definition\ResolveInfo;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Pimcore\Bundle\DataHubBundle\GraphQL\Mutation\MutationType;
use Pimcore\Bundle\DataHubBundle\GraphQL\Service;
use Pimcore\Bundle\DataHubBundle\PimcoreDataHubBundle;
use Pimcore\Bundle\DataHubBundle\WorkspaceHelper;
use Pimcore\Cache;
use Pimcore\Cache\Core\CoreCacheHandler;
use Pimcore\Cache\RuntimeCache;
use Pimcore\Model\AbstractModel;
use Pimcore\Model\Asset;
use Pimcore\Model\Dao\AbstractDao;
use Pimcore\Model\DataObject;
use Pimcore\Model\DataObject\ClassDefinition;
use Pimcore\Model\Document;
use Pimcore\Model\Element\ElementInterface;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The delete mutations remove an element with everything below it. Besides the 'delete' right on the element,
 * no workspace of the configuration below it may withhold 'delete'.
 */
class DeleteMutationWorkspaceTest extends Unit
{
    private const CONFIG_NAME = 'delete_mutation_workspace_test';

    private const CLASS_NAME = 'Product';

    private const ROOT_PATH = '/shop';

    private const TARGET_PATH = self::ROOT_PATH . '/my_folder';

    private const BELOW_PATH = self::TARGET_PATH . '/sub/keep';

    private const ROOT_ID = 20;

    private const TARGET_ID = 21;

    private const BELOW_ID = 22;

    private ?KernelInterface $previousKernel;

    private Container $container;

    private AbstractLogger $logger;

    private ?CoreCacheHandler $previousCacheHandler;

    private int $previousPolicy;

    private array $previousDaoClasses = [];

    /** @var array<string, array{bool, mixed}> */
    private array $previousCache = [];

    protected function setUp(): void
    {
        $this->previousKernel = \Pimcore::getKernel();
        $this->previousPolicy = PimcoreDataHubBundle::$notAllowedPolicy;
        PimcoreDataHubBundle::setNotAllowedPolicy(PimcoreDataHubBundle::NOT_ALLOWED_POLICY_NULL);

        $container = new Container();
        $container->set('event_dispatcher', new EventDispatcher());
        $this->logger = $this->collectingLogger();
        $container->set('monolog.logger.pimcore', $this->logger);
        // building the exception message asks Asset::getFullPath() whether this is a frontend request
        $container->set('request_stack', new RequestStack());
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getContainer')->willReturn($container);
        $this->setKernel($kernel);
        $this->container = $container;

        // a persistent cache without entries
        $cacheHandler = $this->createMock(CoreCacheHandler::class);
        $cacheHandler->method('load')->willReturn(false);
        $property = new ReflectionProperty(Cache::class, 'handler');
        $this->previousCacheHandler = $property->getValue();
        $property->setValue(null, $cacheHandler);

        $this->rememberCache(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY);
        $this->setSkipPermissionCheck(false);
        $this->fakeClassListing();
    }

    protected function tearDown(): void
    {
        $this->setKernel($this->previousKernel);
        (new ReflectionProperty(Cache::class, 'handler'))->setValue(null, $this->previousCacheHandler);
        PimcoreDataHubBundle::setNotAllowedPolicy($this->previousPolicy);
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
     * @return array<string, array{string, string, class-string<ElementInterface>}>
     */
    public static function deleteMutations(): array
    {
        return [
            'deleteAssetFolder' => ['deleteAssetFolder', 'asset', Asset\Folder::class],
            'deleteObjectFolder' => ['deleteObjectFolder', 'object', DataObject\Folder::class],
            'deleteDocumentFolder' => ['deleteDocumentFolder', 'document', Document\Folder::class],
            'deleteAsset' => ['deleteAsset', 'asset', Asset\Text::class],
            'deleteDocument' => ['deleteDocument', 'document', Document\Page::class],
            'delete<Class>' => ['delete' . self::CLASS_NAME, 'object', DataObject\Concrete::class],
        ];
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testWorkspaceBelowWithoutDeleteKeepsTheElement(string $mutation, string $type, string $class): void
    {
        $this->workspaces($type, [self::BELOW_ID => [self::BELOW_PATH, 0]]);
        $element = $this->target($type, $class);
        $element->expects($this->never())->method('delete');

        $result = $this->delete($mutation);

        $this->assertFalse($result['success']);
        $this->assertStringEndsWith('permission denied.', $result['message']);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testWorkspaceBelowWithDeleteAllowsTheDelete(string $mutation, string $type, string $class): void
    {
        $this->workspaces($type, [self::BELOW_ID => [self::BELOW_PATH, 1]]);
        $element = $this->target($type, $class);
        $element->expects($this->once())->method('delete');

        $this->assertTrue($this->delete($mutation)['success']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pathsThatAreNotBelow(): array
    {
        return [
            'sibling sharing the name as prefix' => [self::TARGET_PATH . '-other'],
            'folder below such a sibling' => [self::TARGET_PATH . '-other/keep'],
            'underscore is no wildcard' => [self::ROOT_PATH . '/myXfolder/keep'],
            'unrelated tree' => ['/elsewhere'],
        ];
    }

    /**
     * @dataProvider pathsThatAreNotBelow
     */
    public function testWorkspaceThatIsNotBelowIsIgnored(string $path): void
    {
        $this->workspaces('asset', [self::BELOW_ID => [$path, 0]]);
        $this->target('asset', Asset\Folder::class)->expects($this->once())->method('delete');

        $this->assertTrue($this->delete('deleteAssetFolder')['success']);
    }

    public function testWorkspaceOfAnotherElementTypeBelowIsIgnored(): void
    {
        $this->workspaces('asset', []);
        $this->workspaces('object', [self::BELOW_ID => [self::BELOW_PATH, 0]]);
        $this->target('asset', Asset\Folder::class)->expects($this->once())->method('delete');

        $this->assertTrue($this->delete('deleteAssetFolder')['success']);
    }

    public function testWorkspaceBelowWithUnsetDeleteColumnKeepsTheElement(): void
    {
        $this->workspaces('asset', [self::BELOW_ID => [self::BELOW_PATH, null]]);
        $this->target('asset', Asset\Folder::class)->expects($this->never())->method('delete');

        $this->assertFalse($this->delete('deleteAssetFolder')['success']);
    }

    public function testMissingDeleteRightOnTheElementStillRefuses(): void
    {
        $this->workspaces('asset', [], 0);
        $this->target('asset', Asset\Folder::class)->expects($this->never())->method('delete');

        $this->assertFalse($this->delete('deleteAssetFolder')['success']);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testOwnWorkspaceWithoutDeleteKeepsTheElement(string $mutation, string $type, string $class): void
    {
        $this->workspaces($type, [self::TARGET_ID => [self::TARGET_PATH, 0]]);
        $element = $this->target($type, $class);
        $element->expects($this->never())->method('delete');

        $this->assertFalse($this->delete($mutation)['success']);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testExceptionPolicyReportsTheDeniedElement(string $mutation, string $type, string $class): void
    {
        PimcoreDataHubBundle::setNotAllowedPolicy(PimcoreDataHubBundle::NOT_ALLOWED_POLICY_EXCEPTION);
        $this->workspaces($type, [self::BELOW_ID => [self::BELOW_PATH, 0]]);
        $element = $this->target($type, $class);
        $element->expects($this->never())->method('delete');

        $result = $this->delete($mutation);

        // deleteAsset and deleteDocument leave 'success' unset when the check throws
        $this->assertNotTrue($result['success'] ?? null);
        $this->assertSame(
            'delete access for ' . $type . ' denied',
            $result['message']
        );
        $this->assertStringNotContainsString('my_folder', $result['message']);
        $this->assertStringContainsString(
            'delete access denied for ' . self::TARGET_PATH,
            implode("\n", $this->logger->messages)
        );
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
     * @dataProvider internalErrors
     */
    public function testInternalErrorsGiveAGenericTextAndAreLogged(\Throwable $error): void
    {
        $this->workspaces('asset', []);
        $this->target('asset', Asset\Folder::class)->method('delete')->willThrowException($error);

        $result = $this->delete('deleteAssetFolder');

        $this->assertFalse($result['success']);
        $this->assertSame('deleting failed', $result['message']);
        $this->assertStringContainsString('secret_table', implode("\n", $this->logger->messages));
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testInternalErrorOfEveryDeleteMutationGivesAGenericText(
        string $mutation,
        string $type,
        string $class
    ): void {
        $this->workspaces($type, []);
        $this->target($type, $class)->method('delete')->willThrowException(new \PDOException('secret_table'));

        $result = $this->delete($mutation);

        $this->assertFalse($result['success']);
        $this->assertSame('deleting failed', $result['message']);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testOtherExceptionTextsStayForTheClient(string $mutation, string $type, string $class): void
    {
        $this->workspaces($type, []);
        $this->target($type, $class)->method('delete')->willThrowException(new \Exception('element is locked'));

        $result = $this->delete($mutation);

        $this->assertFalse($result['success']);
        $this->assertSame('element is locked', $result['message']);
        $this->assertSame([], $this->logger->messages);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testSkipPermissionCheckIgnoresTheWorkspaces(string $mutation, string $type, string $class): void
    {
        $this->setSkipPermissionCheck(true);
        $this->workspaces($type, [self::BELOW_ID => [self::BELOW_PATH, 0]]);
        $this->target($type, $class)->expects($this->once())->method('delete');

        $this->assertTrue($this->delete($mutation)['success']);
    }

    /**
     * @dataProvider deleteMutations
     */
    public function testOmitPermissionCheckIgnoresTheWorkspaces(string $mutation, string $type, string $class): void
    {
        $this->workspaces($type, [self::BELOW_ID => [self::BELOW_PATH, 0]]);
        $this->target($type, $class)->expects($this->once())->method('delete');

        $this->assertTrue($this->delete($mutation, true)['success']);
    }

    /**
     * Renaming or moving an element saves the workspaces under their new paths. A delete later in the same
     * request has to see these, not the rows read before.
     *
     * @dataProvider deleteMutations
     */
    public function testSavedWorkspacesApplyToTheSameRequest(string $mutation, string $type, string $class): void
    {
        $pathBeforeRename = self::ROOT_PATH . '/old_name/sub/keep';
        $this->workspaces($type, [self::BELOW_ID => [$pathBeforeRename, 0]]);
        $this->database([[self::ROOT_ID, self::ROOT_PATH, 1], [self::BELOW_ID, self::BELOW_PATH, 0]]);
        $this->target($type, $class)->expects($this->never())->method('delete');

        WorkspaceHelper::saveWorkspaces($this->configuration(), []);

        $this->assertFalse($this->delete($mutation)['success']);
    }

    public function testRemovedWorkspacesGrantNothingInTheSameRequest(): void
    {
        $this->workspaces('asset', []);
        $this->database([]);
        $this->target('asset', Asset\Folder::class)->expects($this->never())->method('delete');

        WorkspaceHelper::deleteConfiguration($this->configuration());

        $this->assertFalse($this->delete('deleteAssetFolder')['success']);
    }

    /**
     * A logger that keeps the messages, to see what the code logs instead of telling the client.
     */
    private function collectingLogger(): AbstractLogger
    {
        return new class() extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        };
    }

    private function configuration(): Configuration
    {
        return new Configuration('graphql', '/', self::CONFIG_NAME);
    }

    /**
     * The workspace rows the database returns from now on.
     *
     * @param list<array{int, string, int}> $rows [id, path, delete]
     */
    private function database(array $rows): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAllAssociative')->willReturn(array_map(
            static fn (array $row): array => [
                'cid' => $row[0],
                'cpath' => $row[1],
                'create' => 1,
                'read' => 1,
                'update' => 1,
                'delete' => $row[2],
            ],
            $rows
        ));
        $this->container->set('doctrine.dbal.default_connection', $db);
    }

    /**
     * Resolves the given delete mutation for the target element.
     *
     * @return array<string, mixed>
     */
    private function delete(string $mutation, bool $omitPermissionCheck = false): array
    {
        // the constructors would need the whole service container; the mutations are built by hand instead
        $mutationType = (new \ReflectionClass(MutationType::class))->newInstanceWithoutConstructor();
        $mutationType->setGraphQLService((new \ReflectionClass(Service::class))->newInstanceWithoutConstructor());
        $mutationType->setOmitPermissionCheck($omitPermissionCheck);
        (new ReflectionProperty($mutationType, 'eventDispatcher'))->setValue($mutationType, new EventDispatcher());

        $deletable = ['delete' => true];
        $context = ['configuration' => new Configuration('graphql', '/', self::CONFIG_NAME, [
            'schema' => [
                'specialEntities' => [
                    'asset' => $deletable,
                    'document' => $deletable,
                    'asset_folder' => $deletable,
                    'object_folder' => $deletable,
                    'document_folder' => $deletable,
                ],
                'mutationEntities' => [self::CLASS_NAME => $deletable],
            ],
        ])];

        $config = ['fields' => []];
        $mutationType->buildDataObjectMutations($config, $context);
        $mutationType->buildDeleteAssetMutation($config, $context);
        $mutationType->buildDeleteDocumentMutation($config, $context);
        foreach (['asset', 'object', 'document'] as $type) {
            $mutationType->buildDeleteFolderMutation($type, $config, $context);
        }

        $resolve = $config['fields'][$mutation]['resolve'];

        return $resolve(null, ['id' => self::TARGET_ID], $context, $this->createMock(ResolveInfo::class));
    }

    /**
     * A workspace on the root folder (with or without 'delete') plus the given ones.
     *
     * @param array<int, array{string, int|null}> $rows id => [path, delete]
     */
    private function workspaces(string $type, array $rows, int $rootDelete = 1): void
    {
        $lookupTable = [];
        foreach ([self::ROOT_ID => [self::ROOT_PATH, $rootDelete]] + $rows as $id => [$path, $delete]) {
            $lookupTable[$id] = [
                'cid' => $id,
                'cpath' => $path,
                'create' => 1,
                'read' => 1,
                'update' => 1,
                'delete' => $delete,
            ];
        }

        $key = 'datahub_workspace_permissions_' . self::CONFIG_NAME . '_' . $type;
        $this->rememberCache($key);
        RuntimeCache::save($lookupTable, $key);
    }

    /**
     * The element to delete, found by its id in the runtime cache, a child of the root workspace folder.
     *
     * @param class-string<ElementInterface> $class
     */
    private function target(string $type, string $class): ElementInterface
    {
        $folderClass = match ($type) {
            'asset' => Asset\Folder::class,
            'object' => DataObject\Folder::class,
            'document' => Document\Folder::class,
        };
        $parent = $this->getMockBuilder($folderClass)->onlyMethods(['getParent'])->getMock();
        $parent->setId(self::ROOT_ID);

        $isObject = $class === DataObject\Concrete::class;
        $element = $this->getMockBuilder($class)
            ->onlyMethods($isObject ? ['delete', 'getParent', 'getClassId'] : ['delete', 'getParent'])
            ->getMock();
        $element->method('getParent')->willReturn($parent);
        if ($isObject) {
            $element->method('getClassId')->willReturn(self::CLASS_NAME);
        }
        $element->setId(self::TARGET_ID);
        $element->setParentId(self::ROOT_ID);
        $element->setPath(self::ROOT_PATH . '/');
        $name = basename(self::TARGET_PATH);
        $element instanceof Asset ? $element->setFilename($name) : $element->setKey($name);

        $key = $type . '_' . self::TARGET_ID;
        $this->rememberCache($key);
        RuntimeCache::set($key, $element);

        return $element;
    }

    private function setSkipPermissionCheck(bool $skip): void
    {
        RuntimeCache::set(PimcoreDataHubBundle::RUNTIME_CONTEXT_KEY, ['configuration' => new Configuration(
            'graphql',
            '/',
            self::CONFIG_NAME,
            ['security' => ['skipPermissionCheck' => $skip]]
        )]);
    }

    /**
     * The delete<Class> mutation is only built for an existing class: answer the class listing without a database.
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

    private function rememberCache(string $key): void
    {
        $registered = RuntimeCache::isRegistered($key);
        $this->previousCache[$key] ??= [$registered, $registered ? RuntimeCache::get($key) : null];
    }

    private function setKernel(?KernelInterface $kernel): void
    {
        $property = new ReflectionProperty(\Pimcore::class, 'kernel');
        $property->setValue(null, $kernel);
    }
}
