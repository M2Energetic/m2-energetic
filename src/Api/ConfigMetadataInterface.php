<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface ConfigMetadataInterface
{
    public const IS_ENABLED = 'is_enabled';
    public const IS_TABLES_BLACKLIST_ENABLED = 'is_tables_blacklist_enabled';
    public const CONNECTIONS_CONFIG = 'connections_config';
    public const PHP_SESSION_CONFIG = 'php_session_config';
    public const CACHE_ID_PREFIX = 'cache_id_prefix';
    public const SCHEDULE_TYPE = 'schedule_type';
    public const TRIGGER_HOST = 'trigger_host';
    public const TRIGGER_PORT = 'trigger_port';
    public const TCP_PORT = 'tcp_port';
    public const TCP_WAIT_TIME = 'tcp_wait_time';
    public const MAX_VERSION_EMPTY_LOAD_COUNT = 'max_version_empty_load_count';

    // blocks can be for example:
    // product.info.crosssell
    // catalog.product.related
    // product.info.upsell
    public const EXCLUDE_BLOCKS = 'exclude_blocks';

    public const URL_REQUESTER_MODE = 'url_requester_mode';
    public const URL_REQUESTER_MODE_NATIVE = 'native';
    public const URL_REQUESTER_MODE_CURL = 'curl';

    public const IS_LOG_UNCACHED_QUERIES = 'is_log_uncached_queries';
    public const IS_LOG_UNCACHED_QUERIES_ONLY_CACHEABLE = 'is_log_uncached_queries_only_cacheable';
    public const IS_LOG_CACHED_QUERIES = 'is_log_cached_queries';
    public const IS_LOG_MISSED_QUERIES = 'is_log_missed_queries';
    public const IS_LOG_TRIGGER_TIME = 'is_log_trigger_time';
    public const IS_LOG_STATS = 'is_log_stats';
    public const IS_LOG_ENABLE_BACKTRACE = 'is_log_enable_backtrace';
    public const LOG_BACKTRACE_DEPTH = 'log_backtrace_depth';
    public const IS_LOG_PER_SESSION = 'is_log_per_session';
    public const BACKEND_FRONT_NAME = 'backend_front_name';
    public const MAGENTO_METADATA = 'magento_metadata';
    public const MAGE_MODE = 'mage_mode';
    public const CACHE_TYPES = 'cache_types';
    public const CRYPT_KEY = 'crypt_key';
    public const DEBUG_WAIT_AFTER_TRIGGER = 'debug_wait_after_trigger';
}
