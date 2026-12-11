<?php

declare(strict_types=1);

namespace Magento\Framework\Component;

interface ComponentRegistrarInterface
{
    public function getPaths($type);

    public function getPath($type, $componentName);
}

final class ComponentRegistrar implements ComponentRegistrarInterface
{
    const MODULE = 'module';
    const LIBRARY = 'library';
    const THEME = 'theme';
    const LANGUAGE = 'language';
    const SETUP = 'setup';

    private static $paths = [
        self::MODULE => [],
        self::LIBRARY => [],
        self::THEME => [],
        self::LANGUAGE => [],
        self::SETUP => [],
    ];

    public static function register($type, $componentName, $path): void
    {
        self::$paths[$type][$componentName] = $path;
    }

    public function getPaths($type)
    {
        return self::$paths[$type];
    }

    public function getPath($type, $componentName)
    {
        return self::$paths[$type][$componentName] ?? null;
    }
}
