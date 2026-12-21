<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Tests\Local\Unit\Cron;

use PHPUnit\Framework\TestCase;

final class SchedulerBinaryWrapperTest extends TestCase
{
    public function testItMapsSupportedLinuxAndMacOsArchitecturesToSchedulerBinaries()
    {
        $wrapperPath = dirname(__DIR__, 4) . '/bin/m2energetic-scheduler';
        $wrapper = file_get_contents($wrapperPath);
        $this->assertTrue(false !== $wrapper, 'Could not read the scheduler wrapper.');

        foreach ([
            "'Linux:x86_64' => 'm2energetic-scheduler-linux-amd64'",
            "'Linux:aarch64' => 'm2energetic-scheduler-linux-arm64'",
            "'Darwin:x86_64' => 'm2energetic-scheduler-darwin-amd64'",
            "'Darwin:arm64' => 'm2energetic-scheduler-darwin-arm64'",
        ] as $platformMapping) {
            $this->assertTrue(
                false !== strpos($wrapper, $platformMapping),
                'Missing scheduler platform mapping: ' . $platformMapping
            );
        }
    }
}
