<?php

declare(strict_types=1);

namespace Magento\Framework\App\Filesystem {
    class DirectoryList
    {
        public const VAR_DIR = 'var';

        /**
         * @var string
         */
        private $root;

        public function __construct($root)
        {
            $this->root = $root;
        }

        public function getRoot()
        {
            return $this->root;
        }

        public function getPath($code)
        {
            if (self::VAR_DIR === $code) {
                return $this->root . '/var';
            }

            throw new \InvalidArgumentException(sprintf('Unsupported directory code: %s', $code));
        }
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        public function emergency($message, array $context = []);
        public function alert($message, array $context = []);
        public function critical($message, array $context = []);
        public function error($message, array $context = []);
        public function warning($message, array $context = []);
        public function notice($message, array $context = []);
        public function info($message, array $context = []);
        public function debug($message, array $context = []);
        public function log($level, $message, array $context = []);
    }
}

namespace {
    use Magento\Framework\App\Filesystem\DirectoryList;
    use Energetic\M2Energetic\Cron\SchedulerCron;
    use Energetic\M2Energetic\Provider\ConfigProvider;
    use Energetic\M2Energetic\Provider\SchedulerConfigProvider;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\LoggerInterface;

    final class SchedulerCronTest extends TestCase
    {
        public function testDisabledEnergeticStopsLegacySchedulerFromPidFile()
        {
            $root = $this->createMagentoRoot();
            $pidFile = $root . '/var/energetic/scheduler/process.pid';
            file_put_contents($pidFile, "12345\n");

            $subject = $this->createSubject($root, false);
            $subject->setProcess(12345, true);
            $subject->processLockHeld = false;

            $subject->execute();

            $this->assertFalse(is_file($pidFile));
            $this->assertSame([[12345, 15]], $subject->signals);
            $this->assertTrue(
                strpos((string) file_get_contents($root . '/var/energetic/scheduler/process.log'), 'Scheduler stopped with PID 12345') !== false
            );
        }

        public function testDisabledEnergeticDeletesStalePidFileWithoutSignal()
        {
            $root = $this->createMagentoRoot();
            $pidFile = $root . '/var/energetic/scheduler/process.pid';
            file_put_contents($pidFile, "12345\n");

            $subject = $this->createSubject($root, false);
            $subject->setProcess(12345, false);
            $subject->processLockHeld = false;

            $subject->execute();

            $this->assertFalse(is_file($pidFile));
            $this->assertSame([], $subject->signals);
            $this->assertFalse(is_file($root . '/var/energetic/scheduler/process.log'));
        }

        public function testEnabledEnergeticStartsSchedulerThroughWrapperAndKeepsBinaryPid()
        {
            $root = $this->createMagentoRoot();
            $pidFile = $root . '/var/energetic/scheduler/process.pid';

            $subject = $this->createSubject($root, true);
            $subject->writeSchedulerPidOnFirstSleep($pidFile, 22222, true, true);

            $subject->execute();

            $this->assertSame("22222\n", file_get_contents($pidFile));
            $this->assertSame([], $subject->signals);
            $this->assertSame(1, count($subject->executedCommands));
            $this->assertTrue(strpos($subject->executedCommands[0], 'm2energetic-scheduler') !== false);
            $this->assertTrue(strpos($subject->executedCommands[0], 'scheduler/process.log') !== false);
        }

        public function testEnabledEnergeticStopsLegacySchedulerBeforeStartingManagedOne()
        {
            $root = $this->createMagentoRoot();
            $pidFile = $root . '/var/energetic/scheduler/process.pid';
            file_put_contents($pidFile, "12345\n");

            $subject = $this->createSubject($root, true);
            $subject->setProcess(12345, true);
            $subject->processLockHeld = false;
            $subject->writeSchedulerPidOnFirstSleep($pidFile, 22222, true, true);

            $subject->execute();

            $this->assertSame("22222\n", file_get_contents($pidFile));
            $this->assertSame([[12345, 15]], $subject->signals);
            $this->assertSame(1, count($subject->executedCommands));
        }

        public function testEnabledEnergeticRejectsPidThatIsNotAlive()
        {
            $root = $this->createMagentoRoot();
            $pidFile = $root . '/var/energetic/scheduler/process.pid';

            $subject = $this->createSubject($root, true);
            $subject->writeSchedulerPidOnFirstSleep($pidFile, 22222, false, false);

            $this->expectException(\RuntimeException::class);

            try {
                $subject->execute();
            } finally {
                $this->assertSame([], $subject->signals);
            }
        }

        private function createSubject($root, $isEnabled)
        {
            return new SchedulerCronTestSubject(
                new DirectoryList($root),
                new SchedulerCronTestLogger(),
                new SchedulerCronTestConfigProvider($isEnabled),
                new SchedulerCronTestSchedulerConfigProvider()
            );
        }

        private function createMagentoRoot()
        {
            $root = sys_get_temp_dir() . '/m2energetic_cron_test_' . str_replace('.', '_', uniqid('', true));
            mkdir($root . '/var/energetic', 0775, true);
            mkdir($root . '/var/energetic/scheduler', 0775, true);
            mkdir($root . '/app/etc', 0775, true);
            file_put_contents($root . '/app/etc/env.php', "<?php\nreturn [];\n");

            return realpath($root);
        }
    }

    final class SchedulerCronTestSubject extends SchedulerCron
    {
        /**
         * @var array
         */
        public $signals = [];

        /**
         * @var string[]
         */
        public $executedCommands = [];

        /**
         * @var bool
         */
        public $processLockHeld = false;

        /**
         * @var array
         */
        private $processes = [];

        /**
         * @var array|null
         */
        private $pidToWriteOnFirstSleep;

        /**
         * @var int
         */
        private $sleepCount = 0;

        public function setProcess($pid, $alive)
        {
            $this->processes[$pid] = [
                'alive' => $alive,
            ];
        }

        public function writeSchedulerPidOnFirstSleep($pidFile, $pid, $alive, $processLockHeld)
        {
            $this->pidToWriteOnFirstSleep = [$pidFile, $pid, $alive, $processLockHeld];
        }

        protected function executeShellCommand($command)
        {
            $this->executedCommands[] = $command;

            return '';
        }

        protected function sleepMicroseconds($microseconds)
        {
            $this->sleepCount++;
            if (0 === count($this->executedCommands)
                || null === $this->pidToWriteOnFirstSleep
            ) {
                return;
            }

            $this->pidToWriteOnFirstSleep[4] = ($this->pidToWriteOnFirstSleep[4] ?? 0) + 1;
            if (1 !== $this->pidToWriteOnFirstSleep[4]) {
                return;
            }

            [$pidFile, $pid, $alive, $processLockHeld] = $this->pidToWriteOnFirstSleep;

            file_put_contents($pidFile, $pid . PHP_EOL);
            $this->setProcess($pid, $alive);
            $this->processLockHeld = $processLockHeld;
        }

        protected function isProcessAlive($pid)
        {
            return (bool) ($this->processes[$pid]['alive'] ?? false);
        }

        protected function sendSignal($pid, $signal)
        {
            $this->signals[] = [$pid, $signal];
            if (isset($this->processes[$pid])) {
                $this->processes[$pid]['alive'] = false;
            }
            $this->processLockHeld = false;
        }

        protected function isProcessLockHeld($processLockFilePath)
        {
            return $this->processLockHeld;
        }

    }

    final class SchedulerCronTestConfigProvider extends ConfigProvider
    {
        /**
         * @var bool
         */
        private $isEnabled;

        public function __construct($isEnabled)
        {
            $this->isEnabled = $isEnabled;
        }

        public function isEnabled()
        {
            return $this->isEnabled;
        }
    }

    final class SchedulerCronTestSchedulerConfigProvider extends SchedulerConfigProvider
    {
        public function __construct()
        {
        }

        public function isEnableCron()
        {
            return true;
        }
    }


    final class SchedulerCronTestLogger implements LoggerInterface
    {
        public function emergency($message, array $context = []) {}
        public function alert($message, array $context = []) {}
        public function critical($message, array $context = []) {}
        public function error($message, array $context = []) {}
        public function warning($message, array $context = []) {}
        public function notice($message, array $context = []) {}
        public function info($message, array $context = []) {}
        public function debug($message, array $context = []) {}
        public function log($level, $message, array $context = []) {}
    }
}
