<?php

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

if (class_exists(\Magento\Framework\Component\ComponentRegistrar::class)) {
    /**/
    ComponentRegistrar::register(
        ComponentRegistrar::MODULE,
        'PCODE_M2Energetic',
        __DIR__
    );
    /**/
}
