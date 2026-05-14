<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Provider\SqlCacheIdFfi;
use Psr\Log\LoggerInterface;

class SqlCacheIdFfiProvider
{
    const FFI_SCOPE = 'PCODE_M2ENERGETIC_SQLCACHEID';
    const FFI_STATUS_OK = 0;
    const FFI_ERROR_INVALID_UTF8 = -2;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var \FFI|false|null
     */
    private $ffi = null;

    public function __construct(
        LoggerInterface $logger
    ) {
        $this->logger = $logger;
    }

    /**
     * @param mixed $sessionId
     * @param string $selectStr
     * @param array $bind
     *
     * @return array|null
     */
    public function provide($sessionId, $selectStr, $bind)
    {
        $ffi = $this->getFfi();
        if (false === $ffi) {
            return null;
        }

        if (is_array($sessionId) || (is_object($sessionId) && !method_exists($sessionId, '__toString'))) {
            return null;
        }

        try {
            $sessionIdString = (string) $sessionId;
            $sessionIdLength = strlen($sessionIdString);
            $selectStrLength = strlen($selectStr);
            $bindCount = count($bind);
            $buffers = [];

            if ($bindCount > 0) {
                $keyPtrs = $ffi->new('const char*['.$bindCount.']');
                $keyLens = $ffi->new('unsigned long['.$bindCount.']');
                $valuePtrs = $ffi->new('const char*['.$bindCount.']');
                $valueLens = $ffi->new('unsigned long['.$bindCount.']');
            } else {
                $keyPtrs = $ffi->cast('const char **', 0);
                $keyLens = $ffi->cast('const unsigned long *', 0);
                $valuePtrs = $ffi->cast('const char **', 0);
                $valueLens = $ffi->cast('const unsigned long *', 0);
            }

            $i = 0;
            foreach ($bind as $key => $value) {
                if (!is_string($key) || is_numeric($key)) {
                    return null;
                }
                if (is_array($value) || (is_object($value) && !method_exists($value, '__toString'))) {
                    return null;
                }

                $value = (string) $value;
                [$keyBuffer, $keyPtr] = $this->createFfiBuffer($ffi, $key);
                [$valueBuffer, $valuePtr] = $this->createFfiBuffer($ffi, $value);
                $buffers[] = $keyBuffer;
                $buffers[] = $valueBuffer;

                $keyPtrs[$i] = $keyPtr;
                $keyLens[$i] = strlen($key);
                $valuePtrs[$i] = $valuePtr;
                $valueLens[$i] = strlen($value);
                $i++;
            }

            $result = $ffi->new('sqlcacheid_result');
            $status = $ffi->sqlcacheid_provide( // @phpstan-ignore-line
                $sessionIdString,
                $sessionIdLength,
                $selectStr,
                $selectStrLength,
                $keyPtrs,
                $keyLens,
                $valuePtrs,
                $valueLens,
                $bindCount,
                \FFI::addr($result) // @phpstan-ignore-line
            );

            try {
                if (self::FFI_ERROR_INVALID_UTF8 === $status) {
                    $this->logger->error('Failed to encode bind json');

                    return [SqlCacheIdProvider::UNCACHEABLE_MARKER, []];
                }

                if (self::FFI_STATUS_OK !== $status) {
                    return null;
                }

                return [
                    // @phpstan-ignore-next-line
                    \FFI::string($result->hash, $result->hash_len),
                    [
                        'session_id' => $sessionId,
                        // @phpstan-ignore-next-line
                        'cache_id' => \FFI::string($result->cache_id, $result->cache_id_len),
                        // @phpstan-ignore-next-line
                        'bind_json' => \FFI::string($result->bind_json, $result->bind_json_len),
                    ],
                ];
            } finally {
                // @phpstan-ignore-next-line
                $ffi->sqlcacheid_result_free(\FFI::addr($result));
                // @phpstan-ignore-next-line
                count($buffers);
            }
        } catch (\Throwable $e) {
            $this->ffi = false;

            return null;
        }
    }

    /**
     * @return \FFI|null|false
     */
    private function getFfi()
    {
        if (null === $this->ffi) {
            $this->ffi = (new SqlCacheIdFfi())->getFfi();
        }

        return $this->ffi;
    }

    /**
     * @param \FFI $ffi
     * @param string $value
     *
     * @return array
     */
    private function createFfiBuffer($ffi, $value)
    {
        $len = strlen($value);
        $buffer = $ffi->new('char['.($len + 1).']');
        if ($len > 0) {
            // @phpstan-ignore-next-line
            \FFI::memcpy($buffer, $value, $len);
        }
        $buffer[$len] = 0;

        return [$buffer, \FFI::addr($buffer[0])];
    }
}
