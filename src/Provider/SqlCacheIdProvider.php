<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\MySqlComments;
use PCODE\M2Energetic\Traits\SqlTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Psr\Log\LoggerInterface;
use Zend_Db_Select;

class SqlCacheIdProvider
{
    // used in normal flow - not deferrable

    use SqlTrait;
    use StatsTrait;

    public const UNCACHEABLE_MARKER = '__UNCACHEABLE__';
    private const HASH_ALGORITHM_MD5 = 'md5';
    private const HASH_ALGORITHM_XXH3 = 'xxh3';

    // disabled: currently this is actually making runtime slower (14ms -> 17ms)
    // // only most common reserved words
    // const SQL_RESERVED_WORDS = [
    //     'select',
    //     'from',
    //     'join',
    //     'where',
    //     'order by',
    //     'having',
    //     'limit',
    //     'group by',
    //     ' as ',
    //     'union',
    //     //
    //     // 'coalesce',
    //     // 'collate',
    //     // 'concat',
    //     // 'current',
    //     // 'date',
    //     // 'distinct',
    //     // 'isnull',
    //     // 'is null',
    //     // 'timestamp',
    //     // 'unique',
    // ];

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var MySqlComments
     */
    private $mySqlComments;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        MySqlComments $mySqlComments,
        LoggerInterface $logger
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->mySqlComments = $mySqlComments;
        $this->logger = $logger;
    }

    /**
     * @param string|Zend_Db_Select $select
     * @param array $bind
     * @param bool $isInTest
     *
     * @return array
     */
    public function provide(
        $select,
        $bind,
        $isInTest = false
    ) {
        $shouldDoStats = $this->shouldDoStats();

        $mt = null;
        if ($shouldDoStats) {
            $mt = microtime(true);
        }

        try {
            if (!$this->energeticRegistry->has(RegistryMetadataInterface::SESSION_ID)) {
                return [self::UNCACHEABLE_MARKER, []];
            }

            $selectStr = (string) $select;

            $selectStr = $this->mySqlComments->stripComments($selectStr);

            if (!$this->isCacheableSql($selectStr, false, $isInTest)) {
                return [self::UNCACHEABLE_MARKER, []];
            }

            $sessionId = $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID);

            $cacheId = $selectStr;

            // make lowercase
            $cacheId = strtolower($cacheId);

            // disabled: currently this is actually making runtime slower (14ms -> 17ms)
            // remove common words
            // $cacheId = str_replace(
            //     self::SQL_RESERVED_WORDS,
            //     '',
            //     $cacheId
            // );

            if (!$isInTest) {
                // replace IFNULL > COALESCE (compatibility with schedule data)
                $cacheId = str_replace('ifnull', 'coalesce', $cacheId);

                // replace != > <> (compatibility with schedule data)
                $cacheId = str_replace('!=', '<>', $cacheId);

                /** @var string $cacheId */
                // replace BINARY `identifier` => CAST(`identifier` AS BINARY) (compatibility with schedule data)
                $cacheId = preg_replace('/binary\s+(`?\w+`?)/i', 'cast($1 as binary)', $cacheId);
            }

            // replace all newlines, spaces, single quotes, double quotes and slashes with empty string
            $cacheId = str_replace(
                [" ", "\t", "\n", "\r", "\f", "\0", "\x0B", "'", '"', "\\"],
                "",
                $cacheId
            );

            if (!$isInTest) {
                // TODO: check / incoporate into contract test
                // fix some cases
                $cacheId = str_replace('(0,0)', '(0)', $cacheId);
                $cacheId = str_replace('(1,1)', '(1)', $cacheId);
            }

            // replace duplicated IN parts
            $inParts = [];
            preg_match_all('/in\((.*?)\)/i', $cacheId, $inParts);
            if (isset($inParts[1]) && !empty($inParts[1])) { // @phpstan-ignore-line
                foreach ($inParts[1] as $inPart) {
                    // split by ","
                    $inPartExploded = array_filter(
                        explode(',', $inPart),
                        static function ($value) {
                            return $value !== '' && $value !== null;
                        }
                    );
                    if (count($inPartExploded) < 2) {
                        continue;
                    }

                    // remove duplicates
                    $inPartExploded = array_unique($inPartExploded);

                    // sort as strings
                    sort($inPartExploded, SORT_STRING);

                    // replace
                    $cacheId = str_replace(
                        'in('.$inPart.')',
                        'in('.implode(',', $inPartExploded).')',
                        $cacheId
                    );
                }
            }

            // for stable key (Go vs PHP)
            $bindKeys = array_keys($bind);
            sort($bindKeys, SORT_STRING);
            $cacheBind = [];
            foreach ($bindKeys as $k) {
                $cacheK = $k;
                if (strpos($k, ':') === 0) {
                    $cacheK = substr($k, 1);
                }
                $bindValue = $bind[$k];
                if ($this->isIntegerString($bindValue)) {
                    $bindValue = (int) $bindValue;
                }
                $cacheBind[] = sprintf("%s: %s", $cacheK, $bindValue);
            }

            /** @var string $bindJson */
            $bindJson = json_encode($cacheBind);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->logger->error(
                    sprintf('Failed to encode bind json: %s', json_last_error_msg())
                );

                return [self::UNCACHEABLE_MARKER, []];
            }

            // replace "\/" with "/"
            $bindJson = str_replace("\\/", "/", $bindJson);

            return [
                $this->hashCacheId($sessionId.$cacheId.$bindJson),
                [
                    'session_id' => $sessionId,
                    'cache_id' => $cacheId,
                    'bind_json' => $bindJson,
                ],
            ];

        } finally {
            if ($shouldDoStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::SQL_CACHE_ID] += microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
    }

    /**
     * @return string
     */
    public static function getHashAlgorithm()
    {
        static $algorithm = null;

        if (null !== $algorithm) {
            return $algorithm;
        }

        $algorithm = self::HASH_ALGORITHM_MD5;
        if (PHP_VERSION_ID >= 80100
            && in_array(self::HASH_ALGORITHM_XXH3, hash_algos(), true)
        ) {
            $algorithm = self::HASH_ALGORITHM_XXH3;
        }

        return $algorithm;
    }

    /**
     * @param string $value
     *
     * @return string
     */
    private function hashCacheId($value)
    {
        // hash()/md5() here are used for cache keys only, not cryptographic use.
        // phpcs:disable Magento2.Security.InsecureFunction
        if (self::HASH_ALGORITHM_XXH3 === self::getHashAlgorithm()) {
            $hash = hash(self::HASH_ALGORITHM_XXH3, $value);
        } else {
            $hash = md5($value);
        }
        // phpcs:enable Magento2.Security.InsecureFunction

        return $hash;
    }

    /**
     * @param mixed $value
     *
     * @return bool
     */
    private function isIntegerString($value)
    {
        return preg_match('/^-?\d+$/', (string) $value) === 1;
    }
}
