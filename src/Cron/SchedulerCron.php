<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Cron;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Provider\ConfigProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class SchedulerCron
{
    private const ENERGETIC_DIRECTORY = 'energetic';
    private const LOCK_FILE = 'scheduler.lock';
    private const LOG_FILE = 'scheduler.log';
    private const PID_FILE = 'scheduler.pid';
    private const PROCESS_NAME_MARKER = 'm2energetic-scheduler';
    private const PROCESS_BINARY_MARKER = 'm2energetic-scheduler-';
    private const PROCESS_ENV_MANAGED = 'M2ENERGETIC_SCHEDULER_MANAGED';
    private const PROCESS_ENV_MAGENTO_ROOT = 'M2ENERGETIC_MAGENTO_ROOT';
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

    public function __construct(
        DirectoryList $directoryList,
        LoggerInterface $logger,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->directoryList = $directoryList;
        $this->logger = $logger;
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @return void
     */
    public function execute()
    {
        $energeticDirectoryPath = $this->getEnergeticDirectoryPath();
        $this->ensureDirectory($energeticDirectoryPath);

        $lockFilePath = $energeticDirectoryPath . '/' . self::LOCK_FILE;
        $lockHandle = $this->openLockFile($lockFilePath);
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            return;
        }

        try {
            $magentoRoot = $this->normalizePath($this->directoryList->getRoot());
            $pidFilePath = $energeticDirectoryPath . '/' . self::PID_FILE;

            if ($this->energeticConfigProvider->isEnabled()) {
                $wrapperPath = $this->findSchedulerWrapperPath($magentoRoot);
                $this->ensureSchedulerIsRunning($wrapperPath, $pidFilePath, $energeticDirectoryPath, $magentoRoot);
            } else {
                $this->ensureSchedulerIsStopped($pidFilePath, $magentoRoot);
            }
        } catch (Throwable $throwable) {
            $this->logger->error(
                sprintf('M2Energetic scheduler cron failed: %s', $throwable->getMessage()),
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
     * @param string $energeticDirectoryPath
     * @param string $magentoRoot
     *
     * @return void
     */
    private function ensureSchedulerIsRunning($wrapperPath, $pidFilePath, $energeticDirectoryPath, $magentoRoot)
    {
        $pid = $this->getRunningSchedulerPid($pidFilePath, $magentoRoot);
        if (null !== $pid) {
            $this->writePidFile($pidFilePath, $pid);
            return;
        }

        if (null === $wrapperPath) {
            throw new RuntimeException('Unable to find m2energetic scheduler wrapper');
        }

        $this->startScheduler($wrapperPath, $pidFilePath, $energeticDirectoryPath, $magentoRoot);
    }

    /**
     * @param string $pidFilePath
     * @param string $magentoRoot
     *
     * @return void
     */
    private function ensureSchedulerIsStopped($pidFilePath, $magentoRoot)
    {
        $pid = $this->getRunningSchedulerPid($pidFilePath, $magentoRoot);
        if (null === $pid) {
            $this->deletePidFile($pidFilePath);
            return;
        }

        $this->stopScheduler($pid, $pidFilePath);
    }

    /**
     * @param string $pidFilePath
     * @param string $magentoRoot
     *
     * @return int|null
     */
    private function getRunningSchedulerPid($pidFilePath, $magentoRoot)
    {
        $pid = $this->readPidFile($pidFilePath);
        if (null !== $pid) {
            if ($this->isSchedulerProcess($pid, $magentoRoot)) {
                return $pid;
            }

            $this->deletePidFile($pidFilePath);
        }

        return null;
    }

    /**
     * @param string $wrapperPath
     * @param string $pidFilePath
     * @param string $energeticDirectoryPath
     * @param string $magentoRoot
     *
     * @return void
     */
    private function startScheduler($wrapperPath, $pidFilePath, $energeticDirectoryPath, $magentoRoot)
    {
        $logFilePath = $energeticDirectoryPath . '/' . self::LOG_FILE;
        $wrapperCommand = $this->getWrapperCommand($wrapperPath);

        $command = sprintf(
            'cd %s && nohup %s >> %s 2>&1 < /dev/null & echo $!',
            escapeshellarg($magentoRoot),
            $wrapperCommand,
            escapeshellarg($logFilePath)
        );

        $output = shell_exec($command);

        $wrapperPid = $this->parsePid($output);
        if (null === $wrapperPid) {
            throw new RuntimeException('Failed to start m2energetic scheduler: wrapper PID was not returned');
        }

        $pid = $this->waitForSchedulerPid($pidFilePath, $magentoRoot);
        if (null === $pid) {
            if ($this->isProcessAlive($wrapperPid)) {
                $this->sendSignal($wrapperPid, 15);
            }

            throw new RuntimeException('Started m2energetic scheduler did not write a valid PID file');
        }

        $this->logger->info(sprintf('M2Energetic scheduler started with PID %d', $pid));
    }

    /**
     * @param int $pid
     * @param string $pidFilePath
     *
     * @return void
     */
    private function stopScheduler($pid, $pidFilePath)
    {
        $this->sendSignal($pid, 15);
        $maxIterations = (int) ceil(self::STOP_WAIT_SECONDS * 1000000 / self::STOP_WAIT_STEP_MICROSECONDS);
        for ($i = 0; $i < $maxIterations; $i++) {
            usleep(self::STOP_WAIT_STEP_MICROSECONDS);
            if (!$this->isProcessAlive($pid)) {
                $this->deletePidFile($pidFilePath);
                $this->logger->info(sprintf('M2Energetic scheduler stopped with PID %d', $pid));
                return;
            }
        }

        $this->sendSignal($pid, 9);
        $this->deletePidFile($pidFilePath);
        $this->logger->warning(sprintf('M2Energetic scheduler killed with PID %d', $pid));
    }

    /**
     * @param int $pid
     * @param string $magentoRoot
     *
     * @return bool
     */
    private function isSchedulerProcess($pid, $magentoRoot)
    {
        if (!$this->isProcessAlive($pid)) {
            return false;
        }

        $commandLine = $this->readProcessCommandLine($pid);
        if (null === $commandLine) {
            return false;
        }

        if (strpos($commandLine, self::PROCESS_BINARY_MARKER) === false) {
            return false;
        }

        $environment = $this->readProcessEnvironment($pid);
        if ('1' !== ($environment[self::PROCESS_ENV_MANAGED] ?? null)) {
            return false;
        }

        if ($magentoRoot !== ($environment[self::PROCESS_ENV_MAGENTO_ROOT] ?? null)) {
            return false;
        }

        $processCwd = $this->readProcessCwd($pid);
        return $magentoRoot === $processCwd;
    }

    /**
     * @param int $pid
     *
     * @return bool
     */
    private function isProcessAlive($pid)
    {
        if ($pid <= 0) {
            return false;
        }

        if (function_exists('posix_kill')) {
            // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
            if (@posix_kill($pid, 0)) {
                return true;
            }
            // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
        }

        return is_dir('/proc/' . $pid);
    }

    /**
     * @param int $pid
     * @param int $signal
     *
     * @return void
     */
    private function sendSignal($pid, $signal)
    {
        if (function_exists('posix_kill')) {
            // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
            @posix_kill($pid, $signal);
            // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged
            return;
        }

        $command = sprintf('kill -%d %d 2>/dev/null', $signal, $pid);
        shell_exec($command);
    }

    /**
     * @param int $pid
     *
     * @return string|null
     */
    private function readProcessCommandLine($pid)
    {
        $path = '/proc/' . $pid . '/cmdline';
        if (!is_readable($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if (false === $content || '' === $content) {
            return null;
        }

        return str_replace("\0", ' ', $content);
    }

    /**
     * @param int $pid
     *
     * @return string|null
     */
    private function readProcessCwd($pid)
    {
        $path = '/proc/' . $pid . '/cwd';
        if (!is_link($path)) {
            return null;
        }

        // phpcs:disable Generic.PHP.NoSilencedErrors.Discouraged
        $cwd = @readlink($path);
        // phpcs:enable Generic.PHP.NoSilencedErrors.Discouraged

        if (false === $cwd) {
            return null;
        }

        return $cwd;
    }

    /**
     * @param int $pid
     *
     * @return array
     */
    private function readProcessEnvironment($pid)
    {
        $path = '/proc/' . $pid . '/environ';
        if (!is_readable($path)) {
            return [];
        }

        $content = file_get_contents($path);
        if (false === $content || '' === $content) {
            return [];
        }

        $environment = [];
        foreach (explode("\0", $content) as $entry) {
            if ('' === $entry || strpos($entry, '=') === false) {
                continue;
            }

            [$key, $value] = explode('=', $entry, 2);
            $environment[$key] = $value;
        }

        return $environment;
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
            $magentoRoot . '/vendor/pcode/m2-energetic/bin/' . self::PROCESS_NAME_MARKER,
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
        if (is_executable($wrapperPath)) {
            return escapeshellarg($wrapperPath);
        }

        return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($wrapperPath);
    }

    /**
     * @param string $pidFilePath
     * @param string $magentoRoot
     *
     * @return int|null
     */
    private function waitForSchedulerPid($pidFilePath, $magentoRoot)
    {
        $maxIterations = (int) ceil(self::START_WAIT_SECONDS * 1000000 / self::STOP_WAIT_STEP_MICROSECONDS);
        for ($i = 0; $i < $maxIterations; $i++) {
            usleep(self::STOP_WAIT_STEP_MICROSECONDS);

            $pid = $this->readPidFile($pidFilePath);
            if (null !== $pid && $this->isSchedulerProcess($pid, $magentoRoot)) {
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
        return $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/' . self::ENERGETIC_DIRECTORY;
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
