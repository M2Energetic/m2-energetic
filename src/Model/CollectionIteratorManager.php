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
    public function beforeGetIterator()
    {
        $this->nestingLevel++;

        $this->setState(
            true,
            null,
            null
        );
    }

    /**
     * @param ArrayIterator $result
     *
     * @return ArrayIterator
     */
    public function afterGetIterator(ArrayIterator $result)
    {
        $this->setState(
            false,
            null,
            null
        );

        return new IteratorInterceptor(
            $result,
            function () {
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
                $state->incrementDriverQueryItemLocation();
            },
            function ($result) {
                if (!$result) {
                    $this->setState(
                        null,
                        null,
                        false
                    );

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
            function () {
                $this->setState(
                    null,
                    null,
                    true
                );
            },
            function () {
                $this->setState(
                    null,
                    null,
                    false
                );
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
        /** @var CollectionIteratorState $state */
        $state = $this->statePerNestingLevel[$this->nestingLevel];

        return $state->isInsideIterator();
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
}
