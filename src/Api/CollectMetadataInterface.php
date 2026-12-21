<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface CollectMetadataInterface
{
    public const FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW = 'catalog_product_view';
    // TODO: productDetails is not reliable identifier (depends on GraphQl stack used on the frontend)
    // public const FULL_ACTION_NAME_GRAPHQL_PRODUCT_DETAILS = 'graphql_productDetails';
    public const SUPPORTED_FULL_ACTION_NAMES = [
        self::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW,
        // self::FULL_ACTION_NAME_GRAPHQL_PRODUCT_DETAILS,
    ];
    public const SUPPORTED_PRODUCT_TYPES = [
        'bundle',
        'configurable',
        'grouped',
        'downloadable',
        'virtual',
        'simple',
    ];

    // these must be in all lower case
    public const UNCACHEABLE_SQL_SUBSTRINGS = [
        '@@session',
        '@@global',
        '@@version',
        '`tsv`.`value` from `eav_attribute_option`',
        'config_hash',

        // TODO: remove
        // // TODO: as regex
        // 'store_table_0',
        // 'store_table_1',
        // 'store_table_2',
        // 'store_table_3',
        // 'store_table_4',
        // 'store_table_5',
        // 'store_table_6',
        // 'store_table_7',
        // 'store_table_8',
        // 'store_table_9',
        // 'store_table_10',
        // 'store1',
        // 'store2',
        // 'store3',
        // 'store4',
        // 'store5',
        // 'store6',
        // 'store7',
        // 'store8',
        // 'store9',
        // 'store10',
        // 'store_1',
        // 'store_2',
        // 'store_3',
        // 'store_4',
        // 'store_5',
        // 'store_6',
        // 'store_7',
        // 'store_8',
        // 'store_9',
        // 'store_10',
    ];

    public const OUTPUT_DIRECTORY = 'energetic/samples';
}
