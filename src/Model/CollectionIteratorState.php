<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use PCODE\M2Energetic\Model\Registry;

class CollectionIteratorState
{
    /**
     * @var bool|null
     */
    private $insideDriverQuery;

    /**
     * @var int|null
     */
    private $driverQueryItemLocation;

    /**
     * @var bool|null
     */
    private $insideIterator;

    /**
     * @var int|null
     */
    private $driverQueryIndex;

    /**
     * @var int[]
     */
    private $driverQueryIndexes;

    /**
     * @var int[]
     */
    private $mainDriverQueryIndexes;

    public function __construct(
        ?bool $insideDriverQuery = null,
        ?int $driverQueryItemLocation = null,
        ?bool $insideIterator = null,
        ?int $driverQueryIndex = null,
        array $driverQueryIndexes = [],
        array $mainDriverQueryIndexes = []
    ) {
        $this->insideDriverQuery = $insideDriverQuery;
        $this->driverQueryItemLocation = $driverQueryItemLocation;
        $this->insideIterator = $insideIterator;
        $this->driverQueryIndex = $driverQueryIndex;
        $this->driverQueryIndexes = $driverQueryIndexes;
        $this->mainDriverQueryIndexes = $mainDriverQueryIndexes;
    }

    /**
     * @param bool|null $value
     *
     * @return void
     */
    public function setInsideDriverQuery($value)
    {
        $this->insideDriverQuery = $value;
    }

    /**
     * @param int|null $value
     *
     * @return void
     */
    public function setDriverQueryItemLocation($value)
    {
        $this->driverQueryItemLocation = $value;
    }

    /**
     * @param bool|null $value
     *
     * @return void
     */
    public function setInsideIterator($value)
    {
        $this->insideIterator = $value;
    }

    /**
     * @param int|null $value
     *
     * @return void
     */
    public function setDriverQueryIndex($value)
    {
        $this->driverQueryIndex = $value;
    }

    /**
     * @param int $value
     *
     * @return void
     */
    public function addDriverQueryIndex($value)
    {
        if (!in_array($value, $this->driverQueryIndexes, true)) {
            $this->driverQueryIndexes[] = $value;
        }
    }

    /**
     * @param int $value
     *
     * @return void
     */
    public function addMainDriverQueryIndex($value)
    {
        if (!in_array($value, $this->mainDriverQueryIndexes, true)) {
            $this->mainDriverQueryIndexes[] = $value;
        }
    }

    /**
     * @return bool|null
     */
    public function isInsideDriverQuery()
    {
        return $this->insideDriverQuery;
    }

    /**
     * @return int|null
     */
    public function getDriverQueryItemLocation()
    {
        return $this->driverQueryItemLocation;
    }

    /**
     * @return bool|null
     */
    public function isInsideIterator()
    {
        return $this->insideIterator;
    }

    /**
     * @return int|null
     */
    public function getDriverQueryIndex()
    {
        return $this->driverQueryIndex;
    }

    /**
     * @return int[]
     */
    public function getDriverQueryIndexes()
    {
        return $this->driverQueryIndexes;
    }

    /**
     * @return int[]
     */
    public function getMainDriverQueryIndexes()
    {
        return $this->mainDriverQueryIndexes;
    }

    /**
     * @return void
     */
    public function resetDriverQueries()
    {
        $this->driverQueryIndex = null;
        $this->driverQueryIndexes = [];
        $this->mainDriverQueryIndexes = [];
    }

    /**
     * @return int|null
     */
    public function incrementDriverQueryItemLocation()
    {
        if (null === $this->driverQueryItemLocation) {
            $this->driverQueryItemLocation = 1;
        } else {
            ++$this->driverQueryItemLocation;
        }
    }
}
