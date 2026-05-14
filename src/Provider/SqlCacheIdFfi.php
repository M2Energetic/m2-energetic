<?php

declare(strict_types=1);

// phpcs:disable Magento2.PHP.FinalImplementation.FoundFinal
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
// phpcs:disable Magento2.Security.Superglobal.SuperglobalUsageError
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Provider;

final class SqlCacheIdFfi
{
    const FFI_SCOPE = 'PCODE_M2ENERGETIC_SQLCACHEID';
    const CLI_FFI_GLOBAL = 'PCODE_M2ENERGETIC_SQLCACHEID_FFI';

    /**
     * @var \FFI|false|null
     */
    private static $ffi = null;

    public function __construct()
    {
        if (null === self::$ffi) {
            try {
                self::$ffi = \FFI::scope(self::FFI_SCOPE);
            } catch (\Throwable $e) {
                self::$ffi = false;
            }

            if (false === self::$ffi && PHP_SAPI === 'cli') {
                self::$ffi = $this->getCliPreloadedFfi();
            }
        }
    }

    /**
     * @return \FFI|null|false
     */
    public function getFfi()
    {
        return self::$ffi;
    }

    /**
     * @return \FFI|null
     */
    private function getCliPreloadedFfi()
    {
        if (isset($GLOBALS[self::CLI_FFI_GLOBAL]) && $GLOBALS[self::CLI_FFI_GLOBAL] instanceof \FFI) {
            return $GLOBALS[self::CLI_FFI_GLOBAL];
        }

        $currentDir = getcwd();
        $libraryDir = dirname(__DIR__, 2).'/libsqlcacheid';
        if ($libraryDir !== $currentDir) {
            chdir($libraryDir);
        }
        try {
            return \FFI::load($libraryDir.'/sqlcacheid.h');
        } finally {
            if (false !== $currentDir && $libraryDir !== $currentDir) {
                chdir($currentDir);
            }
        }
    }
}
