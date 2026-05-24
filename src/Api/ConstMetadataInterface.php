<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface ConstMetadataInterface
{
    // these must be in all lower case
    public const UNOPTIMIZABLE_SQL_SUBSTRINGS = [
        '@@session',
        '@@global',
        '@@version',
        '`tsv`.`value` from `eav_attribute_option`',
        'weee_min_price',
    ];
}
