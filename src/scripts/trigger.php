<?php

declare(strict_types=1);

use Magento\Framework\App\ObjectManager;
use PCODE\M2Energetic\Model\Trigger;

/** @var Trigger $trigger */
$trigger = ObjectManager::getInstance()->get(Trigger::class);

// setup:di:compile throws "Class execute does not exist" error on Magento 2.2.6
// $trigger->execute();

$method = 'execute';
$trigger->$method();
