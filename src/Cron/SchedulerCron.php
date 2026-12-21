<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace Energetic\M2Energetic\Cron;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Api\SchedulerMetadataInterface;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2Energetic\Provider\SchedulerConfigProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class SchedulerCron
{
    private const ENERGETIC_VENDOR_DIRECTORY = 'vendor/energetic/m2-energetic';
    private const PROCESS_NAME_MARKER = 'm2energetic-scheduler';
    private const LOCK_FILE = 'scheduler/cron.lock';
    private const START_WAIT_SECONDS = 5;
    private const STOP_WAIT_SECONDS = 5;
    private const STOP_WAIT_STEP_MICROSECONDS = 250000;

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var SchedulerConfigProvider
     */
    private $schedulerConfigProvider;

    public function __construct(
        DirectoryList $directoryList,
        LoggerInterface $logger,
        ConfigProvider $energeticConfigProvider,
        SchedulerConfigProvider $schedulerConfigProvider
    ) {
        $this->directoryList = $directoryList;
        $this->logger = $logger;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->schedulerConfigProvider = $schedulerConfigProvider;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $energeticDirectoryPath = $this->getEnergeticDirectoryPath();
        $this->ensureDirectory($energeticDirectoryPath);
        $this->ensureDirectory($energeticDirectoryPath . '/' . SchedulerMetadataInterface::SCHEDULER_SUBDIRECTORY);

        $lockFilePath = $energeticDirectoryPath . '/' . self::LOCK_FILE;
        $lockHandle = $this->openLockFile($lockFilePath);
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            // Another instance is already running
            fclose($lockHandle);
            return;
        }

        try {
            if (!$this->schedulerConfigProvider->isEnableCron()) {
                return;
            }

            $magentoRoot = $this->normalizePath($this->directoryList->getRoot());
            $pidFilePath = $energeticDirectoryPath . '/' . SchedulerMetadataInterface::PID_FILE;
            $processLockFilePath = $energeticDirectoryPath . '/' . SchedulerMetadataInterface::PROCESS_LOCK_FILE;

            if ($this->energeticConfigProvider->isEnabled()) {
                $wrapperPath = $this->findSchedulerWrapperPath($magentoRoot);
                $this->ensureSchedulerIsRunning(
                    $wrapperPath,
                    $pidFilePath,
                    $processLockFilePath,
                    $energeticDirectoryPath,
                    $magentoRoot
                );
            } else {
                $this->ensureSchedulerIsStopped(
                    $pidFilePath,
                    $processLockFilePath,
                    $energeticDirectoryPath
                );
            }
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf(
                    'M2Energetic scheduler cron failed: %s',
                    $throwable->getMessage()
                ),
                ['exception' => $throwable]
            );

            throw $throwable;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * @param string|null $wrapperPath
     * @param string $pidFilePath
     * @param string $processLockFilePath
     * @param string $energeticDirectoryPath
     * @param string $magentoRoot
     *
     * @return void
     */
    private function ensureSchedulerIsRunning($wrapperPath, $pidFilePath, $processLockFilePath, $energeticDirectoryPath, $magentoRoot)
    {
        $pid = $this->readPidFile($pidFilePath);
        if (null !== $pid) {
            if ($this->isProcessAlive($pid)) {
                if ($this->isProcessLockHeld($processLockFilePath)) {
                    $this->writePidFile($pidFilePath, $pid);
                    return;
                }

                $this->stopScheduler(
                    $pid,
                    $pidFilePath,
                    $processLockFilePath,
                    $energeticDirectoryPath
                );
            } else {
                $this->deletePidFile($pidFilePath);
            }
        }

        if (null === $wrapperPath) {
            throw new RuntimeException('Unable to find m2energetic scheduler wrapper');
        }

        $this->startScheduler(
            $wrapperPath,
            $pidFilePath,
            $processLockFilePath,
            $energeticDirectoryPath,
            $magentoRoot
        );
    }

    /**
     * @param string $pidFilePath
     * @param string $processLockFilePath
     * @param string $energeticDirectoryPath
     *
     * @return void
     */
    private function ensureSchedulerIsStopped($pidFilePath, $processLockFilePath, $energeticDirectoryPath)
    {
        $pid = $this->getAlivePid($pidFilePath);
        if (null === $pid) {
            $this->deletePidFile($pidFilePath);
            return;
        }

        $this->stopScheduler(
            $pid,
            $pidFilePath,
            $processLockFilePath,
            $energeticDirectoryPath
        );
    }

    /**
     * @param string $pidFilePath
     *
     * @return int|null
     */
    private function getAlivePid($pidFilePath)
    {
        $pid = $this->readPidFile($pidFilePath);
        if (null !== $pid && $this->isProcessAlive($pid)) {
            return $pid;
        }

        return null;
    }

    /**
     * @param string $wrapperPath
     * @param string $pidFilePath
     * @param string $processLockFilePath
     * @param string $energeticDirectoryPath
     * @param string $magentoRoot
     *
     * @return void
     */
    private function startScheduler($wrapperPath, $pidFilePath, $processLockFilePath, $energeticDirectoryPath, $magentoRoot)
    {
        $logFilePath = $energeticDirectoryPath . '/' . SchedulerMetadataInterface::LOG_FILE;
        $wrapperCommand = $this->getWrapperCommand($wrapperPath);

        $command = sprintf(
            'cd %s && %s >> %s 2>&1 < /dev/null',
            escapeshellarg($magentoRoot),
            $wrapperCommand,
            escapeshellarg($logFilePath)
        );

        $this->executeShellCommand($command);

        $pid = $this->waitForSchedulerPid($pidFilePath, $processLockFilePath);
        if (null === $pid) {
            throw new RuntimeException('Started m2energetic scheduler did not write a valid PID file');
        }

        $this->logger->info(
            sprintf(
                'M2Energetic scheduler started with PID %d',
                $pid
            )
        );
    }

    /**
     * @param int $pid
     * @param string $pidFilePath
     * @param string $processLockFilePath
     * @param string $energeticDirectoryPath
     *
     * @return void
     */
    private function stopScheduler(
        $pid,
        $pidFilePath,
        $processLockFilePath,
        $energeticDirectoryPath
    ) {
        $usesProcessLock = $this->isProcessLockHeld($processLockFilePath);
        $this->sendSignal($pid, 15);
        $maxIterations = (int) ceil(self::STOP_WAIT_SECONDS * 1000000 / self::STOP_WAIT_STEP_MICROSECONDS);
        for ($i = 0; $i < $maxIterations; $i++) {
            $this->sleepMicroseconds(self::STOP_WAIT_STEP_MICROSECONDS);
            if (!$this->isProcessAlive($pid)
                || ($usesProcessLock && !$this->isProcessLockHeld($processLockFilePath))
            ) {
                $this->deletePidFile($pidFilePath);
                $this->logger->info(
                    sprintf(
                        'M2Energetic scheduler stopped with PID %d',
                        $pid
                    )
                );
                $this->appendSchedulerLog(
                    $energeticDirectoryPath,
                    sprintf(
                        'Scheduler stopped with PID %d',
                        $pid
                    )
                );
                return;
            }
        }

        $this->sendSignal($pid, 9);
        $this->deletePidFile($pidFilePath);
        $this->logger->warning(
            sprintf(
                'M2Energetic scheduler killed with PID %d',
                $pid
            )
        );
        $this->appendSchedulerLog(
            $energeticDirectoryPath,
            sprintf(
                'Scheduler killed with PID %d',
                $pid
            )
        );
    }

    /**
     * @param int $pid
     *
     * @return bool
     */
    protected function isProcessAlive($pid)
    {
        if ($pid <= 0) {
            return false;
        }

        if (function_exists('posix_kill')) {
            // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
            return @posix_kill($pid, 0);
            // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
        }

        return '1' === trim(
            (string) $this->executeShellCommand(
                sprintf(
                    'kill -0 %d 2>/dev/null && echo 1',
                    $pid
                )
            )
        );
    }

    /**
     * @param int $pid
     * @param int $signal
     *
     * @return void
     */
    protected function sendSignal($pid, $signal)
    {
        if (function_exists('posix_kill')) {
            // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
            @posix_kill($pid, $signal);
            // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
            return;
        }

        $this->executeShellCommand(
            sprintf(
                'kill -%d %d 2>/dev/null',
                $signal,
                $pid
            )
        );
    }

    /**
     * @param string $processLockFilePath
     *
     * @return bool
     */
    protected function isProcessLockHeld($processLockFilePath)
    {
        $lockHandle = fopen($processLockFilePath, 'c');
        if (false === $lockHandle) {
            throw new RuntimeException(
                sprintf(
                    'Unable to open scheduler process lock file: %s',
                    $processLockFilePath
                )
            );
        }

        if (flock($lockHandle, LOCK_EX | LOCK_NB)) {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            return false;
        }

        fclose($lockHandle);
        return true;
    }

    /**
     * @param string $magentoRoot
     *
     * @return string|null
     */
    private function findSchedulerWrapperPath($magentoRoot)
    {
        $candidates = [
            dirname(__DIR__, 2) . '/bin/' . self::PROCESS_NAME_MARKER,
            dirname(__DIR__) . '/bin/' . self::PROCESS_NAME_MARKER,
            $magentoRoot . '/'. self::ENERGETIC_VENDOR_DIRECTORY . '/bin/' . self::PROCESS_NAME_MARKER,
        ];

        foreach (array_unique($candidates) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param string $path
     *
     * @return string
     */
    private function normalizePath($path)
    {
        $realPath = realpath($path);
        if (false === $realPath) {
            return rtrim($path, '/');
        }

        return $realPath;
    }

    /**
     * @param string $wrapperPath
     *
     * @return string
     */
    private function getWrapperCommand($wrapperPath)
    {
        return escapeshellarg($wrapperPath);
    }

    /**
     * @param string $command
     *
     * @return string|null
     */
    protected function executeShellCommand($command)
    {
        return shell_exec($command);
    }

    /**
     * @param int $microseconds
     *
     * @return void
     */
    protected function sleepMicroseconds($microseconds)
    {
        usleep($microseconds);
    }

    /**
     * @param string $energeticDirectoryPath
     * @param string $message
     *
     * @return void
     */
    protected function appendSchedulerLog($energeticDirectoryPath, $message)
    {
        $logFilePath = $energeticDirectoryPath . '/' . SchedulerMetadataInterface::LOG_FILE;
        $line = sprintf(
            '[%s] [cron] %s%s',
            date('c'),
            $message,
            PHP_EOL
        );
        file_put_contents($logFilePath, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * @param string $pidFilePath
     * @param string $processLockFilePath
     *
     * @return int|null
     */
    private function waitForSchedulerPid($pidFilePath, $processLockFilePath)
    {
        $maxIterations = (int) ceil(self::START_WAIT_SECONDS * 1000000 / self::STOP_WAIT_STEP_MICROSECONDS);
        for ($i = 0; $i < $maxIterations; $i++) {
            $this->sleepMicroseconds(self::STOP_WAIT_STEP_MICROSECONDS);

            $pid = $this->readPidFile($pidFilePath);
            if (null !== $pid
                && $this->isProcessAlive($pid)
                && $this->isProcessLockHeld($processLockFilePath)
            ) {
                return $pid;
            }
        }

        return null;
    }

    /**
     * @return string
     */
    private function getEnergeticDirectoryPath()
    {
        return $this->directoryList->getPath(DirectoryList::VAR_DIR)
            . '/' . SchedulerMetadataInterface::ENERGETIC_DIRECTORY;
    }

    /**
     * @param string $directoryPath
     *
     * @return void
     */
    private function ensureDirectory($directoryPath)
    {
        if (is_dir($directoryPath)) {
            return;
        }

        if (!mkdir($directoryPath, 0775, true) && !is_dir($directoryPath)) {
            throw new RuntimeException(sprintf('Unable to create directory: %s', $directoryPath));
        }
    }

    /**
     * @param string $lockFilePath
     *
     * @return resource
     */
    private function openLockFile($lockFilePath)
    {
        $lockHandle = fopen($lockFilePath, 'c');
        if (false === $lockHandle) {
            throw new RuntimeException(sprintf('Unable to open lock file: %s', $lockFilePath));
        }

        return $lockHandle;
    }

    /**
     * @param string $pidFilePath
     *
     * @return int|null
     */
    private function readPidFile($pidFilePath)
    {
        if (!is_readable($pidFilePath)) {
            return null;
        }

        return $this->parsePid(file_get_contents($pidFilePath));
    }

    /**
     * @param string $pidFilePath
     * @param int $pid
     *
     * @return void
     */
    private function writePidFile($pidFilePath, $pid)
    {
        if (false === file_put_contents($pidFilePath, $pid . PHP_EOL, LOCK_EX)) {
            throw new RuntimeException(sprintf('Unable to write PID file: %s', $pidFilePath));
        }
    }

    /**
     * @param string $pidFilePath
     *
     * @return void
     */
    private function deletePidFile($pidFilePath)
    {
        if (is_file($pidFilePath)) {
            unlink($pidFilePath);
        }
    }

    /**
     * @param string|null $value
     *
     * @return int|null
     */
    private function parsePid($value)
    {
        $value = trim((string) $value);
        if (!preg_match('/^[1-9][0-9]*$/', $value)) {
            return null;
        }

        return (int) $value;
    }
}
