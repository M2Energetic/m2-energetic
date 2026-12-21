<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface RegistryMetadataInterface
{
    public const STORE_ID = 'store_id';
    public const CURRENT_PRODUCT_ID = 'current_product_id';
    public const REQUEST_ATTRIBUTES = 'request_attributes';
    public const COLLECTED_QUERIES = 'collected_queries';
    public const BLACKLISTED_TABLES = 'blacklisted_tables';
    public const IS_COLLECT = 'is_collect';
    public const COLLECT_FULL_ACTION_NAME = 'collect_full_action_name';
    public const IS_INTERNAL_REFRESH = 'is_internal_refresh';
    public const SESSION_ID = 'session_id';
    public const URI = 'uri';
    public const STATS = 'stats';
    public const STATS_DONE = 'stats_done';
    public const TRIGGER_TIME = 'trigger_time';
    public const INSIDE_ENERGETIC_QUERY = 'inside_energetic_query';
    public const INSIDE_ENERGETIC_LOG_QUERY = 'inside_energetic_log_query';
    public const INSIDE_RENDER_HTML_BLOCK = 'inside_render_html_block';
    public const INSIDE_MAGENTO_COLLECTION_DRIVER_QUERY = 'inside_magento_collection_driver_query';
    public const MAGENTO_COLLECTION_DRIVER_QUERY_ITEM_LOCATION = 'magento_collection_driver_query_item_location';
    public const INSIDE_MAGENTO_COLLECTION_ITERATOR = 'inside_magento_collection_iterator';
    public const CACHE_SEEN_HIT_CACHE_IDS = 'cache_seen_hit_cache_ids';
    public const CACHE_ALL_CACHE_IDS = 'cache_all_cache_ids';
    public const IS_SCHEDULER_OFF = 'is_scheduler_off';
    public const IS_COLD_REQUEST = 'is_cold_request';
}
