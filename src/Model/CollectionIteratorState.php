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

    public function __construct(
        ?bool $insideDriverQuery = null,
        ?int $driverQueryItemLocation = null,
        ?bool $insideIterator = null
    ) {
        $this->insideDriverQuery = $insideDriverQuery;
        $this->driverQueryItemLocation = $driverQueryItemLocation;
        $this->insideIterator = $insideIterator;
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
    public function incrementDriverQueryItemLocation()
    {
        if (null === $this->driverQueryItemLocation) {
            $this->driverQueryItemLocation = 1;
        } else {
            ++$this->driverQueryItemLocation;
        }
    }
}
