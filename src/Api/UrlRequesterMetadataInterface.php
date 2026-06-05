<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface UrlRequesterMetadataInterface
{
    public const AREA_FRONTEND = 'frontend';
    public const INTERNAL_REFRESH_PROCESS_TIMEOUT = 120;
    public const INTERNAL_REFRESH_PROCESS_TIMEOUT_BUFFER = 30;
    public const HTML_MAX_CHARS = 2 * 1024; // 2kB

    public const HEADER_NAME_PREFIX = 'Energetic-';

    public const HEADER_FIELD_MODE = 'mode';
    public const HEADER_FIELD_FULL_ACTION_NAME = 'fullActionName';
    public const HEADER_FIELD_SESSION_ID = 'sessionId';
    public const HEADER_FIELD_IS_INTERNAL_REFRESH = 'isInternalRefresh';
    public const HEADER_FIELDS = [
        self::HEADER_FIELD_MODE,
        self::HEADER_FIELD_FULL_ACTION_NAME,
        self::HEADER_FIELD_SESSION_ID,
        self::HEADER_FIELD_IS_INTERNAL_REFRESH,
    ];

    public const MODE_COLLECT = 'collect';
    public const COLLECT_CACHE_BYPASS_PARAM = '_m2energetic_collect';
}
