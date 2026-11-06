<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use ArrayIterator;
use PCODE\M2Energetic\Model\IteratorInterceptor;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class CollectionIteratorManager
{
    use DeferredAssertTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var int
     */
    private $nestingLevel = 0;

    /**
     * @var array
     */
    private $statePerNestingLevel = [];

    /**
     * @var array
     */
    private $driverQueryIndexesByItemLocation = [];

    /**
     * @var array
     */
    private $mainDriverQueryIndexesByItemLocation = [];

    /**
     * @var array
     */
    private $collectionIdPerNestingLevel = [];

    /**
     * @var array
     */
    private $activeIteratorCollectionIdPerNestingLevel = [];

    /**
     * @var array
     */
    private $driverQueryIndexesByCollectionId = [];

    /**
     * @var array
     */
    private $mainDriverQueryIndexesByCollectionId = [];

    /**
     * @var array
     */
    private $loadContextStack = [];

    /**
     * @var array
     */
    private $collectionDataContextStack = [];

    /**
     * @var array
     */
    private $activeItemsCollectionIdPerNestingLevel = [];

    /**
     * @var array
     */
    private $activeIteratorFrames = [];

    /**
     * @var int
     */
    private $nonIterativeCollectionAccessNestingLevel = 0;

    public function __construct(
        Registry $energeticRegistry
    ) {
        $this->energeticRegistry = $energeticRegistry;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found

        $this->setState(
            null,
            null,
            null
        );
    }

    /**
     * @return void
     */
    public function beforeGetIterator($collection = null, $isLoaded = false)
    {
        if ($this->isInsideNonIterativeCollectionAccess()) {
            return;
        }

        $this->nestingLevel++;
        $this->collectionIdPerNestingLevel[$this->nestingLevel] = $this->getCollectionId(
            $collection
        );

        $this->setState(
            false,
            null,
            false
        );
        $this->getState()->setDriverQueryItemLocation(null);
    }

    /**
     * @param ArrayIterator $result
     *
     * @return ArrayIterator
     */
    public function afterGetIterator(ArrayIterator $result, $collection = null)
    {
        if ($this->isInsideNonIterativeCollectionAccess()) {
            return $result;
        }

        $collectionId = $this->getCollectionId($collection);
        if (null === $collectionId) {
            $collectionId = $this->getCurrentCollectionId();
        }

        $this->setState(
            false,
            null,
            null
        );

        return new IteratorInterceptor(
            $result,
            function () use ($collectionId) {
                // phpcs:disable Magento2.Security.InsecureFunction.Found
                assert(
                    $this->nestingLevel > 0,
                    'Nesting level should be greater than 0'
                );
                assert(
                    $this->nestingLevel - count($this->statePerNestingLevel) <= 0,
                    'Nesting level to high for state per nesting level'
                );
                // phpcs:enable Magento2.Security.InsecureFunction.Found

                if (count($this->statePerNestingLevel) < $this->nestingLevel + 1) {
                    // add new level of state
                    $this->statePerNestingLevel[] = new CollectionIteratorState();
                }
                $state = $this->getState();
                $this->clearActiveItemsCollectionIds();
                $state->incrementDriverQueryItemLocation();
                $state->setInsideIterator(true);
                $this->activeIteratorCollectionIdPerNestingLevel[$this->nestingLevel] = $collectionId;
                $this->activeIteratorFrames[$this->nestingLevel] = $this->getIteratorFrame($collectionId);
            },
            function ($result) {
                if (!$result) {
                    $this->setState(
                        null,
                        null,
                        false
                    );
                    unset($this->activeIteratorCollectionIdPerNestingLevel[$this->nestingLevel]);
                    unset($this->activeIteratorFrames[$this->nestingLevel]);
                    unset($this->activeItemsCollectionIdPerNestingLevel[$this->nestingLevel]);
                    unset($this->collectionIdPerNestingLevel[$this->nestingLevel]);

                    // phpcs:disable Magento2.Security.InsecureFunction.Found
                    assert(
                        $this->nestingLevel > 0,
                        'Nesting level should be greater than 0'
                    );
                    assert(
                        count($this->statePerNestingLevel) - $this->nestingLevel <= 2,
                        'State per nesting level too high for nesting level'
                    );
                    // phpcs:enable Magento2.Security.InsecureFunction.Found

                    $this->nestingLevel--;
                    if (count($this->statePerNestingLevel) > $this->nestingLevel + 1) {
                        $this->dropState();
                    }
                }
            },
            function () use ($collectionId) {
                $this->setState(
                    null,
                    null,
                    true
                );
                $this->activeIteratorCollectionIdPerNestingLevel[$this->nestingLevel] = $collectionId;
                $this->activeIteratorFrames[$this->nestingLevel] = $this->getIteratorFrame($collectionId);
            }
        );
    }

    /**
     * @return CollectionIteratorState
     */
    public function getState()
    {
        return $this->statePerNestingLevel[$this->nestingLevel];
    }

    /**
     * @param mixed $collection
     * @param bool $isLoaded
     *
     * @return void
     */
    public function beforeCollectionLoad($collection = null, $isLoaded = false)
    {
        $this->beginCollectionLoad($collection, $isLoaded, true);
    }

    /**
     * @param mixed $collection
     *
     * @return void
     */
    public function beforeCollectionData($collection)
    {
        $this->collectionDataContextStack[] = [
            'nesting_level' => $this->nestingLevel,
            'states' => $this->statePerNestingLevel,
            'collection_ids' => $this->collectionIdPerNestingLevel,
            'active_iterator_collection_ids' => $this->activeIteratorCollectionIdPerNestingLevel,
            'active_items_collection_ids' => $this->activeItemsCollectionIdPerNestingLevel,
            'active_iterator_frames' => $this->activeIteratorFrames,
            'load_context_stack' => $this->loadContextStack,
        ];
        $collectionId = $this->getCollectionId($collection);
        $reusesCurrentContext = null !== $collectionId
            && $collectionId === $this->getCurrentCollectionId();

        $this->beginCollectionLoad($collection, $reusesCurrentContext, false);
    }

    /**
     * @return void
     */
    public function afterCollectionData()
    {
        $context = array_pop($this->collectionDataContextStack);
        if (!$context) {
            return;
        }

        $this->nestingLevel = $context['nesting_level'];
        $this->statePerNestingLevel = $context['states'];
        $this->collectionIdPerNestingLevel = $context['collection_ids'];
        $this->activeIteratorCollectionIdPerNestingLevel = $context['active_iterator_collection_ids'];
        $this->activeItemsCollectionIdPerNestingLevel = $context['active_items_collection_ids'];
        $this->activeIteratorFrames = $context['active_iterator_frames'];
        $this->loadContextStack = $context['load_context_stack'];
    }

    /**
     * @param mixed $collection
     * @param bool $isLoaded
     * @param bool $resetDriverQueries
     *
     * @return void
     */
    private function beginCollectionLoad($collection, $isLoaded, $resetDriverQueries)
    {
        if ($this->isInsideNonIterativeCollectionAccess()) {
            $this->loadContextStack[] = [
                'level' => $this->nestingLevel,
                'is_skipped' => true,
            ];
            return;
        }

        if ($isLoaded) {
            $this->loadContextStack[] = [
                'level' => $this->nestingLevel,
                'is_skipped' => true,
            ];
            return;
        }

        if ($this->isInsideIterator()) {
            $this->clearActiveItemsCollectionIds();
        }

        $collectionId = $this->getCollectionId($collection);
        $reusesCurrentContext = $this->canReuseCurrentCollectionContext($collectionId);
        if (!$reusesCurrentContext) {
            $this->nestingLevel++;
            $this->collectionIdPerNestingLevel[$this->nestingLevel] = $collectionId;
        }

        $this->setState(
            true,
            null,
            false
        );
        $this->getState()->setDriverQueryItemLocation(null);
        if ($resetDriverQueries) {
            $this->resetCurrentDriverQueries();
        } else {
            $this->getState()->resetDriverQueries();
        }

        $this->loadContextStack[] = [
            'level' => $this->nestingLevel,
            'is_skipped' => false,
            'reuses_current_context' => $reusesCurrentContext,
        ];
    }

    /**
     * @return void
     */
    public function afterCollectionLoad()
    {
        $context = array_pop($this->loadContextStack);
        if (!$context) {
            return;
        }

        if ($context['is_skipped']) {
            return;
        }

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $context['level'] === $this->nestingLevel,
            'Collection load context level mismatch'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found

        $this->setState(
            false,
            null,
            false
        );

        if ($context['reuses_current_context']) {
            return;
        }

        unset($this->activeIteratorCollectionIdPerNestingLevel[$this->nestingLevel]);
        unset($this->activeIteratorFrames[$this->nestingLevel]);
        unset($this->activeItemsCollectionIdPerNestingLevel[$this->nestingLevel]);
        unset($this->collectionIdPerNestingLevel[$this->nestingLevel]);

        $this->nestingLevel--;
        if (count($this->statePerNestingLevel) > $this->nestingLevel + 1) {
            $this->dropState();
        }
    }

    /**
     * @param mixed $collection
     * @param mixed $itemsOrHasItems
     *
     * @return void
     */
    public function activateItemsIteration($collection, $itemsOrHasItems)
    {
        if ($this->isInsideNonIterativeCollectionAccess()) {
            return;
        }

        $this->clearActiveItemsCollectionIds();

        if (is_array($itemsOrHasItems)) {
            $hasItems = count($itemsOrHasItems) > 0;
        } else {
            $hasItems = (bool) $itemsOrHasItems;
        }

        if (!$hasItems) {
            return;
        }

        $collectionId = $this->getCollectionId($collection);
        if (null === $collectionId) {
            return;
        }

        if (empty($this->driverQueryIndexesByCollectionId[$collectionId])) {
            return;
        }

        $this->activeItemsCollectionIdPerNestingLevel[$this->nestingLevel] = $collectionId;
    }

    /**
     * @return void
     */
    public function deactivateItemsIteration()
    {
        $this->clearActiveItemsCollectionIds();
    }

    /**
     * @return void
     */
    public function beginNonIterativeCollectionAccess()
    {
        ++$this->nonIterativeCollectionAccessNestingLevel;
    }

    /**
     * @return void
     */
    public function endNonIterativeCollectionAccess()
    {
        if ($this->nonIterativeCollectionAccessNestingLevel > 0) {
            --$this->nonIterativeCollectionAccessNestingLevel;
        }
    }

    /**
     * @return bool
     */
    public function isInsideNonIterativeCollectionAccess()
    {
        return $this->nonIterativeCollectionAccessNestingLevel > 0;
    }

    /**
     * @return array
     */
    public function getIteratorContext()
    {
        $context = array_values($this->activeIteratorFrames);
        foreach ($context as $depth => &$frame) {
            $frame['depth'] = $depth;
        }
        unset($frame);

        return $context;
    }

    /**
     * @param string|null $collectionId
     *
     * @return array
     */
    private function getIteratorFrame($collectionId)
    {
        $collectionKey = null === $collectionId ? '' : $collectionId;
        $driverQueryIndexes = $this->driverQueryIndexesByCollectionId[$collectionKey] ?? [];
        $mainDriverQueryIndexes = $this->mainDriverQueryIndexesByCollectionId[$collectionKey] ?? [];
        $driverQueryIndex = null;
        if (1 === count($mainDriverQueryIndexes)) {
            $driverQueryIndex = $mainDriverQueryIndexes[0];
        } elseif (count($mainDriverQueryIndexes) === 0
            && count($driverQueryIndexes) === 1
        ) {
            $driverQueryIndex = $driverQueryIndexes[0];
        }

        return [
            'depth' => 0,
            'driver_query_index' => $driverQueryIndex,
            'driver_query_candidate_indexes' => $driverQueryIndexes,
            'main_driver_query_indexes' => $mainDriverQueryIndexes,
            'inside_driver_query' => $this->isInsideDriverQuery(),
            'inside_iterator' => true,
            'driver_query_item_location' => $this->getDriverQueryItemLocation(),
        ];
    }

    /**
     * @param int $level
     *
     * @return int|null
     */
    private function getDriverQueryIndexForState($level, $collectionId = null)
    {
        $state = $this->statePerNestingLevel[$level];
        $driverQueryIndex = $state->getDriverQueryIndex();
        if (null !== $driverQueryIndex) {
            return $driverQueryIndex;
        }

        $mainDriverQueryIndexes = $this->getMainDriverQueryIndexesForState($level, $collectionId);
        if (1 === count($mainDriverQueryIndexes)) {
            return $mainDriverQueryIndexes[0];
        }

        $driverQueryIndexes = $this->getDriverQueryIndexesForState($level, $collectionId);
        if (1 === count($driverQueryIndexes)) {
            return $driverQueryIndexes[0];
        }

        return null;
    }

    /**
     * @param int $level
     *
     * @return int[]
     */
    private function getDriverQueryIndexesForState($level, $collectionId = null)
    {
        if (null !== $collectionId) {
            return $this->driverQueryIndexesByCollectionId[$collectionId] ?? [];
        }

        return $this->driverQueryIndexesByItemLocation[
            $this->getDriverQueryItemLocationKey($this->getDriverQueryItemLocationForState($level))
        ] ?? [];
    }

    /**
     * @param int $level
     *
     * @return int[]
     */
    private function getMainDriverQueryIndexesForState($level, $collectionId = null)
    {
        if (null !== $collectionId) {
            return $this->mainDriverQueryIndexesByCollectionId[$collectionId] ?? [];
        }

        return $this->mainDriverQueryIndexesByItemLocation[
            $this->getDriverQueryItemLocationKey($this->getDriverQueryItemLocationForState($level))
        ] ?? [];
    }

    /**
     * @param int $level
     *
     * @return array
     */
    private function getDriverQueryItemLocationForState($level)
    {
        $location = [];
        foreach ($this->statePerNestingLevel as $stateLevel => $state) {
            if ($stateLevel > 0 && $stateLevel <= $level) {
                $location[] = $state->getDriverQueryItemLocation();
            }
        }

        return $location;
    }

    /**
     * @return bool|null
     */
    public function isInsideDriverQuery()
    {
        /** @var CollectionIteratorState $state */
        $state = $this->statePerNestingLevel[$this->nestingLevel];

        return $state->isInsideDriverQuery();
    }

    /**
     * @return array
     */
    public function getDriverQueryItemLocation()
    {
        $result = [];
        foreach ($this->statePerNestingLevel as $key => $state) {
            if ($key > 0) {
                /** @var CollectionIteratorState $state */
                $result[] = $state->getDriverQueryItemLocation();
            }
        }

        return $result;
    }

    /**
     * @return bool|null
     */
    public function isInsideIterator()
    {
        if (null !== $this->getActiveItemsCollectionId()) {
            return true;
        }

        /** @var CollectionIteratorState $state */
        $state = $this->statePerNestingLevel[$this->nestingLevel];

        return $state->isInsideIterator();
    }

    /**
     * @param int|null $driverQueryIndex
     *
     * @return void
     */
    public function setDriverQueryIndex($driverQueryIndex)
    {
        $this->getState()->setDriverQueryIndex($driverQueryIndex);
        if (null === $driverQueryIndex) {
            return;
        }

        $this->registerDriverQuery($driverQueryIndex, true);
    }

    /**
     * @param int $driverQueryIndex
     * @param bool $isMainDriverQuery
     *
     * @return void
     */
    public function registerDriverQuery($driverQueryIndex, $isMainDriverQuery)
    {
        $state = $this->getState();
        $state->addDriverQueryIndex($driverQueryIndex);
        if ($isMainDriverQuery) {
            $state->addMainDriverQueryIndex($driverQueryIndex);
        }

        $locationKey = $this->getDriverQueryItemLocationKey(
            $this->getDriverQueryItemLocation()
        );
        $this->driverQueryIndexesByItemLocation[$locationKey] = $state
            ->getDriverQueryIndexes();
        $this->mainDriverQueryIndexesByItemLocation[$locationKey] = $state
            ->getMainDriverQueryIndexes();

        $collectionId = $this->getCurrentCollectionId();
        if (null !== $collectionId) {
            $this->driverQueryIndexesByCollectionId[$collectionId] = $state
                ->getDriverQueryIndexes();
            $this->mainDriverQueryIndexesByCollectionId[$collectionId] = $state
                ->getMainDriverQueryIndexes();
        }
    }

    /**
     * @return bool
     */
    public function hasCurrentDriverQueryIndex()
    {
        return null !== $this->getDriverQueryIndex();
    }

    /**
     * @return int|null
     */
    public function getDriverQueryIndex()
    {
        $driverQueryIndex = $this->getState()->getDriverQueryIndex();
        if (null !== $driverQueryIndex) {
            return $driverQueryIndex;
        }

        $mainDriverQueryIndexes = $this->getMainDriverQueryIndexes();
        if (1 === count($mainDriverQueryIndexes)) {
            return $mainDriverQueryIndexes[0];
        }

        $driverQueryIndexes = $this->getDriverQueryIndexes();
        if (1 === count($driverQueryIndexes)) {
            return $driverQueryIndexes[0];
        }

        return null;
    }

    /**
     * @return int[]
     */
    public function getDriverQueryIndexes()
    {
        $collectionQueryIndexes = $this->getQueryIndexesForActiveItemsCollection(
            $this->driverQueryIndexesByCollectionId
        );
        if ($collectionQueryIndexes) {
            return $collectionQueryIndexes;
        }

        $collectionQueryIndexes = $this->getQueryIndexesForActiveIteratorCollection(
            $this->driverQueryIndexesByCollectionId
        );
        if ($collectionQueryIndexes) {
            return $collectionQueryIndexes;
        }

        return $this->getQueryIndexesForCurrentOrParentLocation(
            $this->getState()->getDriverQueryIndexes(),
            $this->driverQueryIndexesByItemLocation
        );
    }

    /**
     * @return int[]
     */
    public function getMainDriverQueryIndexes()
    {
        $collectionQueryIndexes = $this->getQueryIndexesForActiveItemsCollection(
            $this->mainDriverQueryIndexesByCollectionId
        );
        if ($collectionQueryIndexes) {
            return $collectionQueryIndexes;
        }

        $collectionQueryIndexes = $this->getQueryIndexesForActiveIteratorCollection(
            $this->mainDriverQueryIndexesByCollectionId
        );
        if ($collectionQueryIndexes) {
            return $collectionQueryIndexes;
        }

        return $this->getQueryIndexesForCurrentOrParentLocation(
            $this->getState()->getMainDriverQueryIndexes(),
            $this->mainDriverQueryIndexesByItemLocation
        );
    }

    /**
     * @param bool|null $insideDriverQuery
     * @param int|null $driverQueryItemLocation
     * @param bool|null $insideIterator
     */
    private function setState(
        $insideDriverQuery = null,
        $driverQueryItemLocation = null,
        $insideIterator = null
    ) {
        if (count($this->statePerNestingLevel) < $this->nestingLevel + 1) {
            // add new level of state
            $this->statePerNestingLevel[] = new CollectionIteratorState(
                $insideDriverQuery,
                $driverQueryItemLocation,
                $insideIterator
            );
        } else {
            /** @var CollectionIteratorState $state */
            $state = $this->statePerNestingLevel[$this->nestingLevel];

            if (null !== $insideDriverQuery) {
                $state->setInsideDriverQuery($insideDriverQuery);
            }
            if (null !== $driverQueryItemLocation) {
                $state->setDriverQueryItemLocation($driverQueryItemLocation);
            }
            if (null !== $insideIterator) {
                $state->setInsideIterator($insideIterator);
            }
        }
    }

    /**
     * @return void
     */
    private function dropState()
    {
        array_pop($this->statePerNestingLevel);
    }

    /**
     * @return void
     */
    private function resetCurrentDriverQueries()
    {
        $this->getState()->resetDriverQueries();

        $locationKey = $this->getDriverQueryItemLocationKey(
            $this->getDriverQueryItemLocation()
        );
        $this->driverQueryIndexesByItemLocation[$locationKey] = [];
        $this->mainDriverQueryIndexesByItemLocation[$locationKey] = [];

        $collectionId = $this->getCurrentCollectionId();
        if (null !== $collectionId) {
            $this->driverQueryIndexesByCollectionId[$collectionId] = [];
            $this->mainDriverQueryIndexesByCollectionId[$collectionId] = [];
        }
    }

    /**
     * @param int[] $currentQueryIndexes
     * @param array $queryIndexesByItemLocation
     *
     * @return int[]
     */
    private function getQueryIndexesForCurrentOrParentLocation(
        $currentQueryIndexes,
        $queryIndexesByItemLocation
    ) {
        if ($currentQueryIndexes) {
            return $currentQueryIndexes;
        }

        $itemLocation = $this->getDriverQueryItemLocation();
        if (!$itemLocation) {
            return [];
        }

        $itemLocation[count($itemLocation) - 1] = null;
        $locationKey = $this->getDriverQueryItemLocationKey($itemLocation);

        return $queryIndexesByItemLocation[$locationKey] ?? [];
    }

    /**
     * @param array $queryIndexesByCollectionId
     *
     * @return int[]
     */
    private function getQueryIndexesForActiveIteratorCollection($queryIndexesByCollectionId)
    {
        $collectionId = $this->getActiveIteratorCollectionId();
        if (null === $collectionId) {
            return [];
        }

        return $queryIndexesByCollectionId[$collectionId] ?? [];
    }

    /**
     * @param array $queryIndexesByCollectionId
     *
     * @return int[]
     */
    private function getQueryIndexesForActiveItemsCollection($queryIndexesByCollectionId)
    {
        $collectionId = $this->getActiveItemsCollectionId();
        if (null === $collectionId) {
            return [];
        }

        return $queryIndexesByCollectionId[$collectionId] ?? [];
    }

    /**
     * @param string|null $collectionId
     *
     * @return bool
     */
    private function canReuseCurrentCollectionContext($collectionId)
    {
        if (null === $collectionId) {
            return false;
        }

        return $collectionId === $this->getCurrentCollectionId()
            && !$this->getState()->isInsideIterator();
    }

    /**
     * @param mixed $collection
     *
     * @return string|null
     */
    private function getCollectionId($collection)
    {
        if (!is_object($collection)) {
            return null;
        }

        return spl_object_hash($collection);
    }

    /**
     * @return string|null
     */
    private function getCurrentCollectionId()
    {
        return $this->collectionIdPerNestingLevel[$this->nestingLevel] ?? null;
    }

    /**
     * @return string|null
     */
    private function getActiveIteratorCollectionId()
    {
        return $this->activeIteratorCollectionIdPerNestingLevel[$this->nestingLevel] ?? null;
    }

    /**
     * @return string|null
     */
    private function getActiveItemsCollectionId()
    {
        return $this->activeItemsCollectionIdPerNestingLevel[$this->nestingLevel] ?? null;
    }

    /**
     * @return void
     */
    private function clearActiveItemsCollectionIds()
    {
        $this->activeItemsCollectionIdPerNestingLevel = [];
    }

    /**
     * @param array $itemLocation
     *
     * @return string
     */
    private function getDriverQueryItemLocationKey($itemLocation)
    {
        return (string) json_encode($itemLocation);
    }
}
