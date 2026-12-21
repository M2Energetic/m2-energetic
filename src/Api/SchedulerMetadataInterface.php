<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Api;

interface SchedulerMetadataInterface
{
    public const ENERGETIC_DIRECTORY = 'energetic';
    public const SCHEDULER_SUBDIRECTORY = 'scheduler';
    public const LOG_FILE = 'scheduler/process.log';
    public const PID_FILE = 'scheduler/process.pid';
    public const PROCESS_LOCK_FILE = 'scheduler/process.lock';
}
