<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

$currentDir = getcwd();
if (__DIR__ !== $currentDir) {
    chdir(__DIR__);
}

try {
    $ffi = FFI::load(__DIR__.'/sqlcacheid.h');
    if (PHP_SAPI === 'cli') {
        $GLOBALS['PCODE_M2ENERGETIC_SQLCACHEID_FFI'] = $ffi;
    }
    if (PHP_SAPI !== 'cli') {
        opcache_compile_file(__DIR__ . '/../src/Provider/SqlCacheIdFfi.php');
        opcache_compile_file(__DIR__ . '/../src/Provider/SqlCacheIdFfiProvider.php');
    }
} finally {
    if (false !== $currentDir && __DIR__ !== $currentDir) {
        chdir($currentDir);
    }
}
