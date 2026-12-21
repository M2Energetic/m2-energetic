<?php

declare(strict_types=1);

spl_autoload_register(static function ($class): void {
    $prefix = 'Energetic\\M2Energetic\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

spl_autoload_register(static function ($class): void {
    $prefix = 'Energetic\\M2EnergeticCollector\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $path = dirname(__DIR__) . '/../M2EnergeticCollector/src/' . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
