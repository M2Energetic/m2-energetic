<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface CollectMetadataInterface
{
    public const FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW = 'catalog_product_view';
    public const SUPPORTED_FULL_ACTION_NAMES = [
        self::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW,
    ];

    // these must be in all lower case
    public const UNOPTIMIZABLE_SQL_SUBSTRINGS = [
        '@@session',
        '@@global',
        '@@version',
        '`tsv`.`value` from `eav_attribute_option`',
        'weee_min_price',
        'config_hash',
    ];

    public const OUTPUT_DIRECTORY = 'energetic/samples';
}
