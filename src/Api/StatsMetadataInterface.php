<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface StatsMetadataInterface
{
    public const QUERY = 'query';
    public const QUERY_COUNT = 'query_count';
    public const CACHEABLE_QUERY_COUNT = 'cacheable_query_count';
    public const ENERGETIC = 'energetic';
    public const ENERGETIC_COUNT = 'energetic_count';
    public const SQL_CACHE_ID = 'sql_cache_id';
    public const LOAD_RESULT_FROM_CACHE = 'load_result_from_cache';
    public const LOAD_RESULT_FROM_CACHE_COUNT = 'load_result_from_cache_count';
    public const LOAD_RESULT_FROM_CACHE_EMPTY_COUNT = 'load_result_from_cache_empty_count';
    public const SAVE_RESULT_TO_CACHE_COUNT = 'save_result_to_cache_count';
    public const TRIGGER_EXECUTE = 'trigger_execute';
    public const CACHE_REQUEST_RATIO = 'cache_request_ratio';
    public const IS_SCHEDULER_OFF = 'is_scheduler_off';
    public const DEPLOYMENT_CONFIG_GET = 'deployment_config_get';
    public const GENERATE_CACHED_CONFIG = 'generate_cached_config';
    public const STORE_MANAGER_GET_STORE = 'store_manager_get_store';
}
