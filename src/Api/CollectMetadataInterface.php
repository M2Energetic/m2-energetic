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
    public const UNCACHEABLE_SQL_SUBSTRINGS = [
        '@@session',
        '@@global',
        '@@version',
        '`tsv`.`value` from `eav_attribute_option`',
        'weee_min_price',
        'config_hash',

        // TODO: as regex
        'store_table_0',
        'store_table_1',
        'store_table_2',
        'store_table_3',
        'store_table_4',
        'store_table_5',
        'store_table_6',
        'store_table_7',
        'store_table_8',
        'store_table_9',
        'store_table_10',
        'index_store1',
        'index_store2',
        'index_store3',
        'index_store4',
        'index_store5',
        'index_store6',
        'index_store7',
        'index_store8',
        'index_store9',
        'index_store10',
    ];

    public const OUTPUT_DIRECTORY = 'energetic/samples';
}
