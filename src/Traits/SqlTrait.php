<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\CollectMetadataInterface;
use Energetic\M2Energetic\Model\MySqlComments;

trait SqlTrait
{
    /**
     * @var MySqlComments
     */
    private $mySqlComments;

    /**
     * @param string $sqlStr
     * @param bool $stripComments
     * @param bool $isInTest
     *
     * @return bool
     */
    private function isCacheableSql(
        $sqlStr,
        $stripComments,
        $isInTest = false
    ) {
        if ($stripComments) {
            $sqlStr = $this->mySqlComments->stripComments($sqlStr);
        }

        $sqlStr = ltrim($sqlStr);
        $sqlStrLower = strtolower($sqlStr);

        if (!$isInTest) {
            foreach (CollectMetadataInterface::UNCACHEABLE_SQL_SUBSTRINGS as $substr) {
                if (strpos($sqlStrLower, $substr) !== false) {
                    return false;
                }
            }
        }

        // MySQL "SHOW ..." statements are not cacheable yet
        // TODO: make them cacheable
        if (strpos($sqlStrLower, 'show ') === 0) {
            return false;
        }

        return true;
    }
}
