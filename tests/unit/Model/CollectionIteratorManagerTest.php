<?php

declare(strict_types=1);

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\CollectionIteratorManager;
use PCODE\M2Energetic\Model\Registry;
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

        $this->assertSame(0, $this->getNestingLevel($subject));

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

    private function createSubject()
    {
        $registry = new Registry();
        $registry->set(RegistryMetadataInterface::IS_COLLECT, true);

        return new CollectionIteratorManager($registry);
    }

    private function iterateAndReturnEarly($subject, $collection)
    {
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
