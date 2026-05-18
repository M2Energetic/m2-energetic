<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface StatsMetadataInterface
{
    const QUERY = 'query';
    const QUERY_COUNT = 'query_count';
    const ENERGETIC = 'energetic';
    const ENERGETIC_COUNT = 'energetic_count';
    const SQL_CACHE_ID = 'sql_cache_id';
    const LOAD_RESULT_FROM_CACHE = 'load_result_from_cache';
    const LOAD_RESULT_FROM_CACHE_COUNT = 'load_result_from_cache_count';
    const LOAD_RESULT_FROM_CACHE_EMPTY_COUNT = 'load_result_from_cache_empty_count';
    const SAVE_RESULT_TO_CACHE_COUNT = 'save_result_to_cache_count';
    const TRIGGER_PREPARE = 'trigger_prepare';
    const CACHE_REQUEST_RATIO = 'cache_request_ratio';
    const IS_SCHEDULER_OFF = 'is_scheduler_off';
}
