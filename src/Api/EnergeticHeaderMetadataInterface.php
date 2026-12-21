<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface EnergeticHeaderMetadataInterface
{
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
}
