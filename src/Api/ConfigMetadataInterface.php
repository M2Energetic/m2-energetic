<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface ConfigMetadataInterface
{
    const IS_ENABLED = 'is_enabled';
    const CONNECTIONS_CONFIG = 'connections_config';
    const PHP_SESSION_CONFIG = 'php_session_config';
    const CACHE_ID_PREFIX = 'cache_id_prefix';
    const SCHEDULE_PREFIX = 'schedule_prefix';
    const TRIGGER_HOST = 'trigger_host';
    const TRIGGER_PORT = 'trigger_port';
    const EXCLUDE_BLOCKS = 'exclude_blocks'; // TODO: add implementation,
    // blocks can be for example:
    // product.info.crosssell
    // catalog.product.related
    // product.info.upsell
    const IS_LOG_UNCACHED_QUERIES = 'is_log_uncached_queries';
    const IS_LOG_CACHED_QUERIES = 'is_log_cached_queries';
    const IS_LOG_TRIGGER_TIME = 'is_log_trigger_time';
    const IS_LOG_STATS = 'is_log_stats';
    const IS_LOG_ENABLE_BACKTRACE = 'is_log_enable_backtrace';
    const LOG_BACKTRACE_DEPTH = 'log_backtrace_depth';
    const IS_LOG_PER_SESSION = 'is_log_per_session';
    const BACKEND_FRONT_NAME = 'backend_front_name';
}
