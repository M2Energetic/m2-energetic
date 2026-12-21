<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface ResultTypeMetadataInterface
{
    public const FETCH_ALL = 'fetchAll';
    public const FETCH_ROW = 'fetchRow';
    public const FETCH_ASSOC = 'fetchAssoc';
    public const FETCH_COL = 'fetchCol';
    public const FETCH_PAIRS = 'fetchPairs';
    public const FETCH_ONE = 'fetchOne';
}
