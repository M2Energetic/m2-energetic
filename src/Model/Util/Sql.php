<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\Util;

class Sql
{
    // used in normal flow - not deferrable

    /**
     * @param string $sql
     * @param string $initiator
     *
     * @return string
     */
    public function normalizeEnergeticSql($sql, $initiator)
    {
        $sql = preg_replace('/\s+/', ' ', $sql);

        return trim(sprintf('%s -- initiator: M2Energetic %s', $sql, $initiator));
    }
}
