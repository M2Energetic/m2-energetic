<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface RegistryMetadataInterface
{
    const STORE_ID = 'store_id';
    const PRODUCT_ID = 'product_id';
    const REQUEST_ATTRIBUTES = 'request_attributes';
    const COLLECTED_QUERIES = 'collected_queries';
    const BLACKLISTED_TABLES = 'blacklisted_tables';
    const IS_COLLECT = 'is_collect';
    const SESSION_ID = 'session_id';
    const URI = 'uri';
    const STATS = 'stats';
    const TRIGGER_TIME = 'trigger_time';
    const INSIDE_ENERGETIC_QUERY = 'inside_energetic_query';
    const INSIDE_ENERGETIC_LOG_QUERY = 'inside_energetic_log_query';
    const INSIDE_RENDER_HTML_BLOCK = 'inside_render_html_block';
    const CACHE_SEEN_HIT_CACHE_IDS = 'cache_seen_hit_cache_ids';
    const CACHE_ALL_CACHE_IDS = 'cache_all_cache_ids';
    const IS_SCHEDULER_OFF = 'is_scheduler_off';
}
