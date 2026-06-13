<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\CollectTrait;

class DeterministicTargetRuleRotationPlugin
{
    use CollectTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        Registry $energeticRegistry
    ) {
        $this->energeticRegistry = $energeticRegistry;
    }

    /**
     * @param mixed $subject
     * @param bool $result
     *
     * @return bool
     */
    public function afterIsShuffled($subject, $result)
    {
        if ($this->isCollect()) {
            return false;
        }

        return $result;
    }
}
