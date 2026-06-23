<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface SchedulerMetadataInterface
{
    public const ENERGETIC_DIRECTORY = 'energetic';
    public const LOG_FILE = 'scheduler.log';
    public const PID_FILE = 'scheduler.pid';
    public const PROCESS_LOCK_FILE = 'scheduler.process.lock';
}
