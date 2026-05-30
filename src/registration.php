<?php

declare(strict_types=1);

// TODO: time it
$doAutoload = true; // workaround for Magento 2.2: defined as variable
// workaround for Magento 2.2: class name as string and FQCN usage
if (class_exists('Magento\Framework\Component\ComponentRegistrar', $doAutoload)) {
    /**/
    \Magento\Framework\Component\ComponentRegistrar::register(
        \Magento\Framework\Component\ComponentRegistrar::MODULE,
        'PCODE_M2Energetic',
        __DIR__
    );
    /**/
}
