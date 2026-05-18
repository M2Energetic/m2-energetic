<?php

declare(strict_types=1);

// phpcs:disable Magento2.Legacy.RestrictedCode.ZendDbSelect
// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\StatsMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use Psr\Log\LoggerInterface;
use Zend_Db_Select;

class SqlCacheIdProvider
{
    const UNCACHEABLE_MARKER = '__UNCACHEABLE__';
    const UNCACHEABLE_QUERIES_SUBSTRINGS = [
        'weee_min_price',
    ];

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
     * @var LoggerInterface
     */
    private $logger;

    public function __construct(
        Registry $registry,
        LoggerInterface $logger
    ) {
        $this->energeticRegistry = $registry;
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
        $registryHasStats = $this->energeticRegistry->has(RegistryMetadataInterface::STATS);

        $mt = null;
        if ($registryHasStats) {
            $mt = microtime(true);
        }

        try {
            if (!$this->energeticRegistry->has(RegistryMetadataInterface::SESSION_ID)) {
                return [self::UNCACHEABLE_MARKER, []];
            }

            $selectStr = (string) $select;

            if (!$isInTest) {
                foreach (self::UNCACHEABLE_QUERIES_SUBSTRINGS as $substr) {
                    if (strpos($selectStr, $substr) !== false) {
                        return [self::UNCACHEABLE_MARKER, []];
                    }
                }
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

            $bindJson = json_encode($cacheBind);
            if (false === $bindJson) {
                $this->logger->error('Failed to encode bind json');

                return [self::UNCACHEABLE_MARKER, []];
            }

            // replace "\/" with "/"
            $bindJson = str_replace("\\/", "/", $bindJson);

            // md5() here is not for cryptographic use.
            // phpcs:disable Magento2.Security.InsecureFunction
            return [
                // TODO add xxh3 hashing method (with fallback to md5 on PHP < 8.1)
                // @see https://php.watch/versions/8.1/xxHash
                md5($sessionId.$cacheId.$bindJson),
                [
                    'session_id' => $sessionId,
                    'cache_id' => $cacheId,
                    'bind_json' => $bindJson,
                ],
            ];
            // phpcs:enable Magento2.Security.InsecureFunction

        } finally {
            if ($registryHasStats) {
                $stats = $this->energeticRegistry->get(RegistryMetadataInterface::STATS);
                $stats[StatsMetadataInterface::SQL_CACHE_ID] += microtime(true) - $mt;
                $this->energeticRegistry->set(RegistryMetadataInterface::STATS, $stats);
            }
        }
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
