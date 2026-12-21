<?php

declare(strict_types=1);

use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Api\ResultTypeMetadataInterface;
use Energetic\M2Energetic\Model\MySqlComments;
use Energetic\M2Energetic\Model\QueryCollector;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Provider\BacktraceProvider;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Model\CollectionIteratorManager;
use PHPUnit\Framework\TestCase;

final class QueryCollectorTest extends TestCase
{
    public function testRawDataDriverPreservesTheActiveOuterIteratorContext()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::IS_COLLECT, true);
        $registry->set(RegistryMetadataInterface::REQUEST_ATTRIBUTES, []);
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->expects($this->never())->method('getConfig');
        $manager = new CollectionIteratorManager($registry);
        $collector = new QueryCollector($registry, $configProvider, new MySqlComments());
        $backtraceProvider = $this->createMock(BacktraceProvider::class);
        $backtraceProvider->expects($this->exactly(2))->method('provide')->willReturn([
            'Magento\\Framework\\Data\\Collection\\AbstractDb->_fetchAll()',
        ]);
        $this->setDependency($collector, 'collectionIteratorManager', $manager);
        $this->setDependency($collector, 'backtraceProvider', $backtraceProvider);
        $outerCollection = new stdClass();
        $helperCollection = new stdClass();

        $manager->beforeCollectionLoad($outerCollection);
        $collector->execute('SELECT 11 AS id', [], PDO::FETCH_ASSOC, ResultTypeMetadataInterface::FETCH_ALL, [['id' => 11]]);
        $manager->afterCollectionLoad();
        $manager->beforeGetIterator($outerCollection, true);
        $iterator = $manager->afterGetIterator(new ArrayIterator([new stdClass()]), $outerCollection);
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();
        $expectedContext = $manager->getIteratorContext();

        $manager->beforeCollectionData($helperCollection);
        $collector->execute('SELECT 22 AS id', [], PDO::FETCH_ASSOC, ResultTypeMetadataInterface::FETCH_ALL, [['id' => 22]]);
        $manager->afterCollectionData();
        $queries = $registry->get(RegistryMetadataInterface::COLLECTED_QUERIES);

        $this->assertSame(0, $expectedContext[0]['driver_query_index']);
        $this->assertSame($expectedContext, $queries[1]['iterator_context']);
        $this->assertTrue($queries[1]['is_magento_collection_driver_query']);
        $this->assertFalse($queries[1]['is_magento_collection_iterator_query']);
        $this->assertSame($expectedContext, $manager->getIteratorContext());
        $this->assertSame([0], $manager->getMainDriverQueryIndexes());
    }

    private function setDependency($collector, $name, $value)
    {
        $property = new ReflectionProperty(QueryCollector::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($collector, $value);
    }
}
