<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\CollectMetadataInterface;

trait SqlTrait
{
    /**
     * @param string $sqlStr
     * @param bool $stripComments
     * @param bool $isInTest
     *
     * @return bool
     */
    private function isOptimizableSql(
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
            foreach (CollectMetadataInterface::UNOPTIMIZABLE_SQL_SUBSTRINGS as $substr) {
                if (strpos($sqlStrLower, $substr) !== false) {
                    return false;
                }
            }
        }

        // MySQL "SHOW ..." statements are out of scope of optimization
        if (strpos($sqlStrLower, 'show ') === 0) {
            return false;
        }

        return true;
    }
}
