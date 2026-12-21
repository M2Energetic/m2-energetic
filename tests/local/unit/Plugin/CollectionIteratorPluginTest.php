<?php

declare(strict_types=1);

namespace Magento\Framework\Data {
    if (!class_exists(Collection::class)) {
        class Collection
        {
            public function isLoaded()
            {
                return false;
            }
        }
    }
}

namespace {
    use Magento\Framework\Data\Collection;
    use Energetic\M2Energetic\Api\RegistryMetadataInterface;
    use Energetic\M2Energetic\Model\Registry;
    use Energetic\M2EnergeticCollector\Model\CollectionIteratorManager;
    use Energetic\M2EnergeticCollector\Plugin\CollectionIteratorPlugin;
    use PHPUnit\Framework\TestCase;

    final class CollectionIteratorPluginTest extends TestCase
    {
        public function testCaughtRawDataExceptionDoesNotLeakHelperOwnershipIntoOuterLoad()
        {
            [$plugin, $manager] = $this->createSubject();
            $outer = new CollectionIteratorPluginTestCollection();
            $helper = new CollectionIteratorPluginTestCollection();
            $manager->beforeCollectionLoad($outer);
            $caught = null;

            try {
                $this->invokeGetData($plugin, $helper, static function () {
                    throw new RuntimeException('fixture raw data failure');
                });
            } catch (RuntimeException $error) {
                $caught = $error;
            }
            $manager->registerDriverQuery(111, true);
            $manager->afterCollectionLoad();
            $iterator = $this->startIterator($manager, $outer);
            $iterator->current();

            $this->assertInstanceOf(RuntimeException::class, $caught);
            $this->assertSame('fixture raw data failure', $caught->getMessage());
            $this->assertSame(111, $manager->getIteratorContext()[0]['driver_query_index']);
            $this->assertSame([111], $manager->getIteratorContext()[0]['main_driver_query_indexes']);
        }

        public function testCachedRawDataReadPreservesActiveGetItemsOwnership()
        {
            [$plugin, $manager] = $this->createSubject();
            $outer = new CollectionIteratorPluginTestCollection();
            $helper = new CollectionIteratorPluginTestCollection();
            $manager->beforeCollectionLoad($outer);
            $manager->registerDriverQuery(111, true);
            $manager->afterCollectionLoad();
            $manager->activateItemsIteration($outer, [new stdClass()]);
            $expected = [['id' => 22]];

            $result = $this->invokeGetData($plugin, $helper, static function () use ($expected) {
                return $expected;
            });

            $this->assertSame($expected, $result);
            $this->assertTrue($manager->isInsideIterator());
            $this->assertSame(111, $manager->getDriverQueryIndex());
        }

        public function testFailedNestedLoadUnwindsToTheOuterRawReadBoundary()
        {
            [$plugin, $manager] = $this->createSubject();
            $outer = new CollectionIteratorPluginTestCollection();
            $helper = new CollectionIteratorPluginTestCollection();
            $nested = new CollectionIteratorPluginTestCollection();
            $manager->beforeCollectionLoad($outer);

            try {
                $this->invokeGetData($plugin, $helper, static function () use ($plugin, $nested, $manager) {
                    $plugin->beforeLoad($nested);
                    $manager->registerDriverQuery(219, true);
                    throw new RuntimeException('fixture nested load failure');
                });
                $this->fail('The raw read must propagate the nested failure');
            } catch (RuntimeException $error) {
                $this->assertSame('fixture nested load failure', $error->getMessage());
            }
            $this->assertTrue($manager->isInsideDriverQuery());
            $manager->registerDriverQuery(111, true);
            $manager->afterCollectionLoad();
            $iterator = $this->startIterator($manager, $outer);
            $iterator->current();

            $this->assertSame(111, $manager->getIteratorContext()[0]['driver_query_index']);
            $this->assertSame([111], $manager->getIteratorContext()[0]['main_driver_query_indexes']);
        }

        public function testFailedIteratorLoadRestoresRawBoundaryAndOriginalException()
        {
            [$plugin, $manager] = $this->createSubject();
            $outer = new CollectionIteratorPluginTestCollection();
            $helper = new CollectionIteratorPluginTestCollection();
            $nested = new CollectionIteratorPluginTestCollection();
            $manager->beforeCollectionLoad($outer);
            $manager->registerDriverQuery(111, true);
            $manager->afterCollectionLoad();
            $iterator = $this->startIterator($manager, $outer);
            $iterator->current();
            $expectedContext = $manager->getIteratorContext();
            $expectedState = $manager->getState();
            $originalError = new RuntimeException('fixture iterator load failure');
            $caught = null;

            try {
                $this->invokeGetData($plugin, $helper, static function () use ($plugin, $nested, $manager, $originalError) {
                    $plugin->beforeGetIterator($nested);
                    $plugin->beforeLoad($nested);
                    $manager->registerDriverQuery(219, true);
                    throw $originalError;
                });
            } catch (Throwable $error) {
                $caught = $error;
            }

            $this->assertSame($originalError, $caught);
            $this->assertSame($expectedState, $manager->getState());
            $this->assertSame($expectedContext, $manager->getIteratorContext());
            $this->assertTrue($manager->isInsideIterator());
            $this->assertSame(111, $manager->getDriverQueryIndex());
            $iterator->next();
            $this->assertFalse($iterator->valid());
            $this->assertSame([], $manager->getIteratorContext());
        }

        public function testSameCollectionRawReadPreservesDriversForTheEnclosingLoad()
        {
            [$plugin, $manager] = $this->createSubject();
            $collection = new CollectionIteratorPluginTestCollection();
            $plugin->beforeLoad($collection);
            $state = $manager->getState();

            $result = $this->invokeGetData($plugin, $collection, static function () use ($manager) {
                $manager->registerDriverQuery(111, true);

                return [['id' => 11]];
            });
            $this->assertSame([['id' => 11]], $result);
            $this->assertSame($state, $manager->getState());
            $this->assertTrue($manager->isInsideDriverQuery());
            $manager->registerDriverQuery(112, false);
            $plugin->afterLoad($collection, $collection);
            $iterator = $this->startIterator($manager, $collection);
            $iterator->current();

            $this->assertSame(111, $manager->getIteratorContext()[0]['driver_query_index']);
            $this->assertSame([111, 112], $manager->getIteratorContext()[0]['driver_query_candidate_indexes']);
            $this->assertSame([111], $manager->getIteratorContext()[0]['main_driver_query_indexes']);
        }

        public function testNestedRawFailureRestoresTheImmediatelyEnclosingRawScope()
        {
            [$plugin, $manager] = $this->createSubject();
            $outer = new CollectionIteratorPluginTestCollection();
            $inner = new CollectionIteratorPluginTestCollection();
            $pending = new CollectionIteratorPluginTestCollection();

            $this->invokeGetData($plugin, $outer, function () use ($plugin, $manager, $inner, $pending) {
                $state = $manager->getState();
                $failure = new RuntimeException('fixture nested raw failure');
                try {
                    $this->invokeGetData($plugin, $inner, static function () use ($plugin, $pending, $failure) {
                        $plugin->beforeGetIterator($pending);
                        $plugin->beforeLoad($pending);
                        throw $failure;
                    });
                    $this->fail('The nested raw read must propagate its failure');
                } catch (Throwable $error) {
                    $this->assertSame($failure, $error);
                }
                $this->assertSame($state, $manager->getState());
                $this->assertTrue($manager->isInsideDriverQuery());
                $manager->registerDriverQuery(111, true);

                return [['id' => 11]];
            });
            $this->assertSame([], $manager->getIteratorContext());
            $iterator = $this->startIterator($manager, $outer);
            $iterator->current();

            $this->assertSame(111, $manager->getIteratorContext()[0]['driver_query_index']);
            $this->assertSame([111], $manager->getIteratorContext()[0]['main_driver_query_indexes']);
        }

        public function testRawDataBypassesOwnershipOutsideCollectMode()
        {
            $plugin = new CollectionIteratorPlugin(new Registry());
            $collection = new CollectionIteratorPluginTestCollection();
            $expected = [['id' => 22]];

            $result = $this->invokeGetData($plugin, $collection, static function () use ($expected) {
                return $expected;
            });

            $this->assertSame($expected, $result);
        }

        public function testRawDataBypassesArtificialCollection()
        {
            $registry = new Registry();
            $registry->set(RegistryMetadataInterface::IS_COLLECT, true);
            $registry->set(RegistryMetadataInterface::REQUEST_ATTRIBUTES, []);
            $plugin = new CollectionIteratorPlugin($registry);
            $collection = (new ReflectionClass(Collection::class))->newInstanceWithoutConstructor();
            $expected = [['id' => 22]];

            $result = $this->invokeGetData($plugin, $collection, static function () use ($expected) {
                return $expected;
            });

            $this->assertSame($expected, $result);
        }

        public function testRawDataPreservesNonIterativeSuppression()
        {
            [$plugin, $manager] = $this->createSubject();
            $collection = new CollectionIteratorPluginTestCollection();
            $state = $manager->getState();
            $manager->beginNonIterativeCollectionAccess();
            try {
                $result = $this->invokeGetData($plugin, $collection, function () use ($manager, $state) {
                    $this->assertSame($state, $manager->getState());
                    $this->assertNotTrue($manager->isInsideDriverQuery());

                    return [['id' => 22]];
                });
                $this->assertTrue($manager->isInsideNonIterativeCollectionAccess());
                $this->assertSame([['id' => 22]], $result);
            } finally {
                $manager->endNonIterativeCollectionAccess();
            }
            $this->assertSame([], $manager->getIteratorContext());
        }

        private function createSubject()
        {
            $registry = new Registry();
            $registry->set(RegistryMetadataInterface::IS_COLLECT, true);
            $registry->set(RegistryMetadataInterface::REQUEST_ATTRIBUTES, []);
            $manager = new CollectionIteratorManager($registry);
            $plugin = new CollectionIteratorPlugin($registry);
            $property = new ReflectionProperty(CollectionIteratorPlugin::class, 'collectionIteratorManager');
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($plugin, $manager);

            return [$plugin, $manager];
        }

        private function invokeGetData($plugin, $collection, callable $proceed)
        {
            return $plugin->aroundGetData($collection, $proceed);
        }

        private function startIterator($manager, $collection)
        {
            $manager->beforeGetIterator($collection, true);
            $iterator = $manager->afterGetIterator(new ArrayIterator([new stdClass()]), $collection);
            $iterator->rewind();
            $iterator->valid();

            return $iterator;
        }
    }

    final class CollectionIteratorPluginTestCollection extends Collection
    {
        public function __construct()
        {
        }

        public function isLoaded()
        {
            return false;
        }
    }
}
