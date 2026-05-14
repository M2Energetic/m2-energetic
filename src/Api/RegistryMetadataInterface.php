<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface RegistryMetadataInterface
{
    const REQUEST_ATTRIBUTES = 'request_attributes';
    const SYSTEM_ENTITIES = 'system_entities';
    const CURRENT_PRODUCT_DATA = 'current_product_data';
    const COLLECTED_QUERIES = 'collected_queries';
    const BLACKLISTED_TABLES = 'blacklisted_tables';
    const IS_COLLECT = 'is_collect';
    const SHOULD_TRIGGER = 'should_trigger';
    const SESSION_ID = 'session_id';
    const STATS = 'stats';
    const TRIGGER_TIME = 'trigger_time';
    const INSIDE_RENDER_HTML_BLOCK = 'inside_render_html_block';
    const CACHE_SEEN_HIT_CACHE_IDS = 'cache_seen_hit_cache_ids';
    const CACHE_ALL_CACHE_IDS = 'cache_all_cache_ids';
}
