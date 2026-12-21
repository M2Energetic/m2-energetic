<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface UrlRequesterMetadataInterface
{
    public const AREA_FRONTEND = 'frontend';
    public const INTERNAL_REFRESH_PROCESS_TIMEOUT = 120;
    public const INTERNAL_REFRESH_PROCESS_TIMEOUT_BUFFER = 30;
    public const HTML_MAX_CHARS = 2 * 1024; // 2kB
    public const COLLECT_CACHE_BYPASS_PARAM = '_m2energetic_collect';
}
