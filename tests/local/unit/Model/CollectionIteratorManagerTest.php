<?php

declare(strict_types=1);

use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2EnergeticCollector\Model\CollectionIteratorManager;
use PHPUnit\Framework\TestCase;

final class CollectionIteratorManagerTest extends TestCase
{
    public function testIteratorUsesMainDriverWhenLoadPhaseHasMultipleDriverCandidates()
    {
        $subject = $this->createSubject();

        $subject->beforeGetIterator();
        $subject->registerDriverQuery(111, true);
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);

        $iterator = $subject->afterGetIterator(new ArrayIterator([new stdClass()]));
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
    }

    public function testIteratorUsesDriversRegisteredForTheSameCollection()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $subject->beforeGetIterator($collection);
        $subject->registerDriverQuery(111, true);
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);

        $iterator = $subject->afterGetIterator(
            new ArrayIterator([new stdClass()]),
            $collection
        );
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
    }

    public function testLoadedCollectionIteratorDoesNotResetRegisteredDrivers()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $subject->beforeGetIterator($collection);
        $subject->registerDriverQuery(111, true);
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);
        $emptyIterator = $subject->afterGetIterator(new ArrayIterator([]), $collection);
        $emptyIterator->rewind();
        $emptyIterator->valid();

        $subject->beforeGetIterator($collection, true);
        $iterator = $subject->afterGetIterator(
            new ArrayIterator([new stdClass()]),
            $collection
        );
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
    }

    public function testEarlyReturnFromForeachClosesIteratorState()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $subject->beforeGetIterator($collection);
        $subject->registerDriverQuery(111, true);
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);

        $this->iterateAndReturnEarly($subject, $collection);

        $this->assertSame([], $subject->getIteratorContext());
    }

    public function testIteratorDoesNotChooseArbitraryDriverWhenThereIsNoMainDriver()
    {
        $subject = $this->createSubject();

        $subject->beforeGetIterator();
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);

        $iterator = $subject->afterGetIterator(new ArrayIterator([new stdClass()]));
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();

        $this->assertNull($subject->getDriverQueryIndex());
        $this->assertSame([112, 113], $subject->getDriverQueryIndexes());
        $this->assertSame([], $subject->getMainDriverQueryIndexes());
    }

    public function testSingleCandidateRemainsUsableAsDriverWhenMainDriverIsUnknown()
    {
        $subject = $this->createSubject();

        $subject->beforeGetIterator();
        $subject->registerDriverQuery(112, false);

        $iterator = $subject->afterGetIterator(new ArrayIterator([new stdClass()]));
        $iterator->rewind();
        $iterator->valid();
        $iterator->current();

        $this->assertSame(112, $subject->getDriverQueryIndex());
        $this->assertSame([112], $subject->getDriverQueryIndexes());
        $this->assertSame([], $subject->getMainDriverQueryIndexes());
    }

    public function testNestedIteratorUsesNestedCollectionDriver()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $outerCollection,
            111,
            112,
            113
        );

        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());

        $subject->beforeGetIterator($innerCollection);
        $this->loadCollectionWithDrivers(
            $subject,
            $innerCollection,
            219,
            220
        );
        $innerIterator = $subject->afterGetIterator(
            new ArrayIterator([new stdClass()]),
            $innerCollection
        );
        $innerIterator->rewind();
        $innerIterator->valid();
        $innerIterator->current();

        $this->assertSame(219, $subject->getDriverQueryIndex());
        $this->assertSame([219, 220], $subject->getDriverQueryIndexes());
        $this->assertSame([219], $subject->getMainDriverQueryIndexes());
    }

    public function testNestedGetItemsIterationUsesNestedCollectionDriver()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $outerCollection,
            111,
            112,
            113
        );

        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());

        $this->loadCollectionWithDrivers(
            $subject,
            $innerCollection,
            219,
            220
        );
        $subject->activateItemsIteration(
            $innerCollection,
            [new stdClass()]
        );

        $this->assertSame(219, $subject->getDriverQueryIndex());
        $this->assertSame([219, 220], $subject->getDriverQueryIndexes());
        $this->assertSame([219], $subject->getMainDriverQueryIndexes());
    }

    public function testTopLevelGetItemsIterationUsesCollectionDriver()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $collection,
            148,
            149,
            150
        );

        $subject->activateItemsIteration(
            $collection,
            [new stdClass()]
        );

        $this->assertTrue($subject->isInsideIterator());
        $this->assertSame(148, $subject->getDriverQueryIndex());
        $this->assertSame([148, 149, 150], $subject->getDriverQueryIndexes());
        $this->assertSame([148], $subject->getMainDriverQueryIndexes());
    }

    public function testDeactivateItemsIterationClearsTopLevelItemsContext()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $collection,
            148,
            149,
            150
        );

        $subject->activateItemsIteration(
            $collection,
            [new stdClass()]
        );
        $subject->deactivateItemsIteration();

        $this->assertNull($subject->isInsideIterator());
        $this->assertNull($subject->getDriverQueryIndex());
        $this->assertSame([], $subject->getDriverQueryIndexes());
        $this->assertSame([], $subject->getMainDriverQueryIndexes());
    }

    public function testLoadedCollectionLoadDoesNotResetRegisteredDrivers()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $collection,
            111,
            112,
            113
        );

        $subject->beforeCollectionLoad($collection, true);
        $subject->afterCollectionLoad();

        $iterator = $this->startIterator($subject, $collection);
        $iterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
    }

    public function testRawDataReadRegistersDriversForItsOwnCollectionDuringAnotherLoad()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $helperCollection = new stdClass();

        $subject->beforeCollectionLoad($outerCollection);
        $subject->beforeCollectionData($helperCollection);
        $subject->registerDriverQuery(192, true);
        $subject->afterCollectionData();
        $subject->beforeCollectionData($outerCollection);
        $subject->registerDriverQuery(195, true);
        $subject->afterCollectionData();
        $subject->registerDriverQuery(196, false);
        $subject->afterCollectionLoad();

        $iterator = $this->startIterator($subject, $outerCollection);
        $iterator->current();

        $this->assertSame(195, $subject->getDriverQueryIndex());
        $this->assertSame([195, 196], $subject->getDriverQueryIndexes());
        $this->assertSame([195], $subject->getMainDriverQueryIndexes());
        $this->assertSame(195, $subject->getIteratorContext()[0]['driver_query_index']);
    }

    public function testCachedRawDataReadDoesNotErasePreviouslyRegisteredDrivers()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();
        $subject->beforeCollectionData($collection);
        $subject->registerDriverQuery(111, true);
        $subject->afterCollectionData();
        $subject->beforeCollectionData($collection);
        $subject->afterCollectionData();

        $iterator = $this->startIterator($subject, $collection);
        $iterator->current();

        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
        $this->assertSame(111, $subject->getDriverQueryIndex());
    }

    public function testCachedRawDataReadRestoresOuterGetItemsOwnership()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $helperCollection = new stdClass();
        $this->loadCollectionWithDrivers($subject, $helperCollection, 219);
        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $subject->activateItemsIteration($outerCollection, [new stdClass()]);

        $subject->beforeCollectionData($helperCollection);
        $subject->afterCollectionData();

        $this->assertTrue($subject->isInsideIterator());
        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
        $this->assertSame(0, $this->getNestingLevel($subject));
    }

    public function testRawDataReadInsideIteratorPreservesOuterFrame()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $helperCollection = new stdClass();
        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $iterator = $this->startIterator($subject, $outerCollection);
        $iterator->current();
        $expectedContext = $subject->getIteratorContext();

        $subject->beforeCollectionData($helperCollection);
        $subject->registerDriverQuery(219, true);
        $this->assertSame($expectedContext, $subject->getIteratorContext());
        $subject->afterCollectionData();

        $this->assertSame($expectedContext, $subject->getIteratorContext());
        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame(1, $this->getNestingLevel($subject));
    }

    public function testNonIterativeCollectionLoadIsNotRegisteredAsDriver()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $subject->beginNonIterativeCollectionAccess();
        try {
            $subject->beforeCollectionLoad($collection);

            $this->assertNotTrue($subject->isInsideDriverQuery());
            if ($subject->isInsideDriverQuery()) {
                $subject->registerDriverQuery(48, true);
            }

            $subject->afterCollectionLoad();
        } finally {
            $subject->endNonIterativeCollectionAccess();
        }

        $subject->activateItemsIteration($collection, [new stdClass()]);

        $this->assertNull($subject->isInsideIterator());
        $this->assertNull($subject->getDriverQueryIndex());
        $this->assertSame([], $subject->getDriverQueryIndexes());
        $this->assertSame([], $subject->getMainDriverQueryIndexes());
    }

    public function testNonIterativeCollectionAccessDoesNotActivateItemsIteration()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $collection,
            148,
            149,
            150
        );

        $subject->beginNonIterativeCollectionAccess();
        try {
            $subject->activateItemsIteration($collection, [new stdClass()]);

            $this->assertNull($subject->isInsideIterator());
            $this->assertNull($subject->getDriverQueryIndex());
            $this->assertSame([], $subject->getDriverQueryIndexes());
            $this->assertSame([], $subject->getMainDriverQueryIndexes());
        } finally {
            $subject->endNonIterativeCollectionAccess();
        }
    }

    public function testNonIterativeCollectionAccessKeepsOuterIteratorContext()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers(
            $subject,
            $outerCollection,
            111,
            112,
            113
        );

        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();

        $subject->beginNonIterativeCollectionAccess();
        try {
            $subject->beforeCollectionLoad($innerCollection);

            $this->assertNotTrue($subject->isInsideDriverQuery());
            $this->assertTrue($subject->isInsideIterator());
            $this->assertSame(111, $subject->getDriverQueryIndex());
            $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
            $this->assertSame([111], $subject->getMainDriverQueryIndexes());

            $subject->afterCollectionLoad();

            $subject->beforeGetIterator($innerCollection);
            $iterator = $subject->afterGetIterator(
                new ArrayIterator([new stdClass()]),
                $innerCollection
            );
            $iterator->rewind();
            $iterator->valid();
            $iterator->current();

            $subject->activateItemsIteration($innerCollection, [new stdClass()]);

            $this->assertTrue($subject->isInsideIterator());
            $this->assertSame(111, $subject->getDriverQueryIndex());
            $this->assertSame([111, 112, 113], $subject->getDriverQueryIndexes());
            $this->assertSame([111], $subject->getMainDriverQueryIndexes());
        } finally {
            $subject->endNonIterativeCollectionAccess();
        }
    }

    public function testSerializesOrderedActiveDriverFramesForOneLevel()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $collection, 111, 112, 113);
        $iterator = $this->startIterator($subject, $collection);

        $this->assertSame(
            [[
                'depth' => 0,
                'driver_query_index' => 111,
                'driver_query_candidate_indexes' => [111, 112, 113],
                'main_driver_query_indexes' => [111],
                'inside_driver_query' => false,
                'inside_iterator' => true,
                'driver_query_item_location' => [null],
            ]],
            $subject->getIteratorContext()
        );
    }

    public function testSerializesOuterAndInnerFramesForNestedCollection()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();
        $subject->beforeGetIterator($innerCollection);
        $this->loadCollectionWithDrivers($subject, $innerCollection, 219, 220);
        $innerIterator = $this->startIterator($subject, $innerCollection);
        $innerIterator->current();

        $context = $subject->getIteratorContext();

        $this->assertCount(2, $context);
        $this->assertSame(111, $context[0]['driver_query_index']);
        $this->assertSame(219, $context[1]['driver_query_index']);
        $this->assertSame(0, $context[0]['depth']);
        $this->assertSame(1, $context[1]['depth']);
    }

    public function testSerializesThreeActiveFramesInOuterToInnerOrder()
    {
        $subject = $this->createSubject();
        $firstCollection = new stdClass();
        $secondCollection = new stdClass();
        $thirdCollection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $firstCollection, 111);
        $firstIterator = $this->startIterator($subject, $firstCollection);
        $subject->beforeGetIterator($secondCollection);
        $this->loadCollectionWithDrivers($subject, $secondCollection, 219);
        $secondIterator = $this->startIterator($subject, $secondCollection);
        $subject->beforeGetIterator($thirdCollection);
        $this->loadCollectionWithDrivers($subject, $thirdCollection, 319);
        $thirdIterator = $this->startIterator($subject, $thirdCollection);

        $this->assertSame(
            [111, 219, 319],
            array_column($subject->getIteratorContext(), 'driver_query_index')
        );
    }

    public function testNestedGetItemsPreservesOuterFrame()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();
        $subject->beforeGetIterator($innerCollection);
        $this->loadCollectionWithDrivers($subject, $innerCollection, 219, 220);
        $innerIterator = $this->startIterator($subject, $innerCollection);
        $innerIterator->current();
        $subject->activateItemsIteration($innerCollection, [new stdClass()]);

        $context = $subject->getIteratorContext();

        $this->assertSame(
            [111, 219],
            array_column($context, 'driver_query_index')
        );
        $this->assertSame([111], $context[0]['driver_query_candidate_indexes']);
        $this->assertSame([219, 220], $context[1]['driver_query_candidate_indexes']);
    }

    public function testEmptyChildCollectionDoesNotCreateSyntheticFrame()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();
        $subject->beforeCollectionLoad($innerCollection);
        $subject->afterCollectionLoad();
        $subject->activateItemsIteration($innerCollection, []);

        $this->assertCount(1, $subject->getIteratorContext());
        $this->assertSame(111, $subject->getIteratorContext()[0]['driver_query_index']);
    }

    public function testEarlyReturnRestoresPreviousContext()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $collection, 111);
        $this->iterateAndReturnEarly($subject, $collection);

        $this->assertSame([], $subject->getIteratorContext());
    }

    public function testExceptionRestoresPreviousContext()
    {
        $subject = $this->createSubject();
        $outerCollection = new stdClass();
        $innerCollection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $outerCollection, 111);
        $outerIterator = $this->startIterator($subject, $outerCollection);
        $outerIterator->current();
        $subject->beforeCollectionLoad($innerCollection);
        try {
            throw new RuntimeException('stop nested collection');
        } catch (RuntimeException $exception) {
            $subject->afterCollectionLoad();
        }

        $this->assertSame([111], array_column($subject->getIteratorContext(), 'driver_query_index'));
    }

    public function testAmbiguousCandidatesAreNotResolvedArbitrarily()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $subject->beforeCollectionLoad($collection);
        $subject->registerDriverQuery(112, false);
        $subject->registerDriverQuery(113, false);
        $subject->afterCollectionLoad();
        $iterator = $this->startIterator($subject, $collection);
        $iterator->current();

        $this->assertNull($subject->getIteratorContext()[0]['driver_query_index']);
        $this->assertSame([112, 113], $subject->getIteratorContext()[0]['driver_query_candidate_indexes']);
    }

    public function testSerializedContextDoesNotContainObjectHash()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $collection, 111);
        $this->startIterator($subject, $collection);

        $serializedContext = json_encode($subject->getIteratorContext());

        $this->assertNotFalse($serializedContext);
        $this->assertSame(
            false,
            strpos($serializedContext, spl_object_hash($collection))
        );
    }

    public function testLegacyCollectorFieldsRemainPresent()
    {
        $subject = $this->createSubject();
        $collection = new stdClass();

        $this->loadCollectionWithDrivers($subject, $collection, 111, 112);
        $iterator = $this->startIterator($subject, $collection);
        $iterator->current();

        $this->assertSame(111, $subject->getDriverQueryIndex());
        $this->assertSame([111, 112], $subject->getDriverQueryIndexes());
        $this->assertSame([111], $subject->getMainDriverQueryIndexes());
        $this->assertSame(
            [1],
            $subject->getIteratorContext()[0]['driver_query_item_location']
        );
    }

    private function createSubject()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::IS_COLLECT, true);

        return new CollectionIteratorManager($registry);
    }

    private function iterateAndReturnEarly($subject, $collection)
    {
        $subject->beforeGetIterator($collection, true);
        $iterator = $subject->afterGetIterator(
            new ArrayIterator([new stdClass(), new stdClass()]),
            $collection
        );

        foreach ($iterator as $item) {
            return;
        }
    }

    private function getNestingLevel($subject)
    {
        $property = new ReflectionProperty(
            CollectionIteratorManager::class,
            'nestingLevel'
        );
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }

        return $property->getValue($subject);
    }

    private function loadCollectionWithDrivers(
        $subject,
        $collection,
        $mainDriverIndex,
        ...$additionalDriverIndexes
    ) {
        $subject->beforeCollectionLoad($collection);
        $subject->registerDriverQuery($mainDriverIndex, true);
        foreach ($additionalDriverIndexes as $driverIndex) {
            $subject->registerDriverQuery($driverIndex, false);
        }
        $subject->afterCollectionLoad();
    }

    private function startIterator($subject, $collection)
    {
        $subject->beforeGetIterator($collection, true);
        $iterator = $subject->afterGetIterator(
            new ArrayIterator([new stdClass()]),
            $collection
        );
        $iterator->rewind();
        $iterator->valid();

        return $iterator;
    }
}
