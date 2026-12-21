<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Tests\Local\Unit\Console\Command;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Console\Command\GenerateSchedulesCommand;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class GenerateSchedulesCommandTest extends TestCase
{
    public function testItShowsWorkerProgressAndDoesNotExposePollingOptions()
    {
        $vendorAutoloadFile = dirname(__DIR__, 7) . '/vendor/autoload.php';
        $applicationAutoloadFile = dirname(__DIR__, 8) . '/vendor/autoload.php';
        $autoloadFile = is_file($vendorAutoloadFile) ? $vendorAutoloadFile : $applicationAutoloadFile;
        if (is_file($autoloadFile)) {
            require_once $autoloadFile;
        }
        if (!class_exists('Symfony\\Component\\Console\\Command\\Command')
            || !class_exists(CommandTester::class)
        ) {
            $this->markTestSkipped('Symfony Console command testing is unavailable in this Magento runtime.');
        }

        $directoryList = new class extends DirectoryList {
            public function __construct()
            {
            }

            public function getPath($code)
            {
                return '/tmp';
            }
        };
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->expects($this->once())->method('getApiKey')->willReturn('unit-api-key');
        $service = $this->createMock(ScheduleGenerationService::class);
        $service->expects($this->once())->method('generate')->willReturnCallback(
            function ($jobId, $reportProgress) {
                $reportProgress([
                    'job_id' => '0123456789abcdef0123456789abcdef',
                    'phase' => 'schedule_job_created',
                    'completed' => null,
                    'total' => null,
                ]);
                $reportProgress([
                    'phase' => 'generating_concepts',
                    'completed' => null,
                    'total' => null,
                ]);
                $reportProgress([
                    'phase' => 'generating_concepts',
                    'completed' => 1,
                    'total' => 10,
                    'last_completed_item' => 'Generated concept request 1 of 10',
                ]);
                $reportProgress([
                    'phase' => 'generating_concepts',
                    'completed' => 4,
                    'total' => 10,
                    'last_completed_item' => 'Generated concept request 4 of 10',
                ]);
                $reportProgress([
                    'phase' => 'pre_generating_concepts',
                    'completed' => 2,
                    'total' => 5,
                    'last_completed_item' => 'Grouping query contexts',
                ]);
                $reportProgress([
                    'phase' => 'processing_samples',
                    'completed' => 2,
                    'total' => 4,
                    'last_completed_item' => 'catalog_product_view/simple/guest.yaml',
                ]);

                return ['job_id' => $jobId];
            }
        );
        $command = new GenerateSchedulesCommand($directoryList, $configProvider, $service);
        $tester = new CommandTester($command);

        $this->assertFalse($command->getDefinition()->hasOption('max-unchanged-polls'));
        $this->assertFalse($command->getDefinition()->hasOption('max-polls'));
        $this->assertFalse($command->getDefinition()->hasOption('poll-interval'));
        $this->assertSame(
            0,
            $tester->execute(
                ['job_id' => '0123456789abcdef0123456789abcdef'],
                ['decorated' => true]
            ),
            $tester->getDisplay()
        );
        $this->assertTrue(false !== strpos($tester->getDisplay(), 'Generating concepts'));
        $this->assertTrue(false === strpos(
            $tester->getDisplay(),
            'last: Generated concept request 4 of 10 (ETA'
        ));
        $this->assertTrue(false !== strpos(
            $tester->getDisplay(),
            'Pre-generating concepts (2/5) — Grouping query contexts'
        ));
        $this->assertTrue(false !== strpos($tester->getDisplay(), 'Processing samples (2/4)'));
        $this->assertTrue(false !== strpos($tester->getDisplay(), 'last: guest.yaml'));
        $this->assertTrue(false !== strpos(
            $tester->getDisplay(),
            'Resume with: bin/magento energetic-collector:generate-schedules 0123456789abcdef0123456789abcdef'
        ));
        $this->assertTrue(false !== strpos(
            $tester->getDisplay(),
            "To use generated custom schedule set energetic => schedule_type => 'custom' in env.php"
        ));
        $this->assertTrue(
            false === strpos($tester->getDisplay(), 'Creating schedule jobSchedule job created:'),
            $tester->getDisplay()
        );
    }

    public function testItWritesGenerationFailuresOnANewLineAfterDecoratedProgress()
    {
        $vendorAutoloadFile = dirname(__DIR__, 7) . '/vendor/autoload.php';
        $applicationAutoloadFile = dirname(__DIR__, 8) . '/vendor/autoload.php';
        $autoloadFile = is_file($vendorAutoloadFile) ? $vendorAutoloadFile : $applicationAutoloadFile;
        if (is_file($autoloadFile)) {
            require_once $autoloadFile;
        }
        if (!class_exists('Symfony\\Component\\Console\\Command\\Command')
            || !class_exists(CommandTester::class)
        ) {
            $this->markTestSkipped('Symfony Console command testing is unavailable in this Magento runtime.');
        }

        $directoryList = new class extends DirectoryList {
            public function __construct()
            {
            }

            public function getPath($code)
            {
                return '/tmp';
            }
        };
        $configProvider = $this->createMock(ConfigProvider::class);
        $configProvider->expects($this->once())->method('getApiKey')->willReturn('unit-api-key');
        $service = $this->createMock(ScheduleGenerationService::class);
        $service->expects($this->once())->method('generate')->willReturnCallback(
            function ($jobId, $reportProgress) {
                $reportProgress([
                    'phase' => 'queued',
                    'completed' => null,
                    'total' => null,
                ]);

                throw new \RuntimeException(
                    'Previous schedule processing attempt did not complete. Resume or check this schedule job.',
                    0,
                    new \RuntimeException('Worker reported a failed schedule job.')
                );
            }
        );
        $command = new GenerateSchedulesCommand($directoryList, $configProvider, $service);
        $tester = new CommandTester($command);

        $this->assertSame(
            1,
            $tester->execute(
                ['job_id' => '0123456789abcdef0123456789abcdef'],
                ['decorated' => true]
            )
        );
        $display = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $tester->getDisplay());
        $waitingPosition = strpos($display, 'Waiting for a worker');
        $failurePosition = strpos($display, 'Schedule generation failed.');
        $lineBreakPosition = false === $failurePosition
            ? false
            : strrpos(substr($display, 0, $failurePosition), "\n");
        $this->assertTrue(
            false !== $waitingPosition
            && false !== $failurePosition
            && false !== $lineBreakPosition
            && $lineBreakPosition > $waitingPosition,
            $tester->getDisplay()
        );
    }
}
