<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface ResultTypeMetadataInterface
{
    const FETCH_ALL = 'fetchAll';
    const FETCH_ROW = 'fetchRow';
    const FETCH_ASSOC = 'fetchAssoc';
    const FETCH_COL = 'fetchCol';
    const FETCH_PAIRS = 'fetchPairs';
    const FETCH_ONE = 'fetchOne';
}
