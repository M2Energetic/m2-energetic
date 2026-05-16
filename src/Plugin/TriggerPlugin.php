<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Framework\App\Http as HttpApp;
use PCODE\M2Energetic\Model\Trigger;

class TriggerPlugin
{
    /**
     * @var Trigger
     */
    private $trigger;

    public function __construct(Trigger $trigger)
    {
        $this->trigger = $trigger;
    }

    /**
     * @param HttpApp $subject
     *
     * @return void
     */
    public function beforeLaunch($subject)
    {
        $this->trigger->execute();
    }
}
