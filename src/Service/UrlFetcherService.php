<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Service\UrlRequester\UrlRequesterCommand;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class UrlFetcherService
{
    use DeferredAssertTrait;
    use DeferredDependenciesTrait;

    private const PROCESS_TIMEOUT = 240;

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var ProcessCreatorService
     */
    private $processCreatorService;

    public function __construct(
        DirectoryList $directoryList,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->directoryList = $directoryList;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        if (PHP_SAPI !== 'cli') {
            // phpcs:disable Magento2.Security.InsecureFunction.Found
            assert(
                $this->isCollect(),
                'Should only be used when collect'
            );
            // phpcs:enable Magento2.Security.InsecureFunction.Found
        }
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
     * @param bool $isDebug
     * @param int $processTimeout
     * @param bool $isInternalRefresh
     *
     * @return array
     */
    public function execute(
        $storeId,
        $path,
        $fullActionName,
        $customerId,
        $isColdRequest = false,
        $isDebug = false,
        $processTimeout = self::PROCESS_TIMEOUT,
        $isInternalRefresh = false // only for internal use
    ) {
        $magentoRoot = $this->directoryList->getRoot();
        $magentoBin = $magentoRoot . '/bin/magento';

        $command = [
            $magentoBin,
        ];
        if ($isDebug) {
            $command[] = '-vvv';
        }
        $command[] = UrlRequesterCommand::COMMAND_NAME;
        $command[] = (string) (int) $storeId;
        $command[] = $path;
        $command[] = $fullActionName;

        if (null !== $customerId) {
            $command[] = '--' . UrlRequesterCommand::OPTION_CUSTOMER_ID;
            $command[] = (string) (int) $customerId;
        }
        if ($isColdRequest) {
            $command[] = '--' . UrlRequesterCommand::OPTION_COLD_REQUEST;
        }
        if ($isInternalRefresh) {
            $command[] = '--' . UrlRequesterCommand::OPTION_INTERNAL_REFRESH;
        }

        // ProcessCreatorService is used only during collect
        // pull it from deferred dependencies
        $process = $this->getProcessCreatorService()->execute($command, $magentoRoot);
        $process->setTimeout($processTimeout);

        $exitCode = $process->run();
        if (0 !== $exitCode) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to request url "%s". Exit code: %d. Output: %s Error: %s',
                    $path,
                    $exitCode,
                    trim($process->getOutput()),
                    trim($process->getErrorOutput())
                )
            );
        }

        if ($isDebug) {
            $this->writeDebugOutput($process->getErrorOutput());
        }

        return $this->decodeProcessOutput($process->getOutput(), $isDebug);
    }

    /**
     * @param string $output
     * @param bool $isDebug
     *
     * @return array
     */
    private function decodeProcessOutput($output, $isDebug)
    {
        $trimmedOutput = trim($output);
        $result = $this->decodeJsonLine($trimmedOutput);
        if (null !== $result) {
            return $result;
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($output));
        for ($index = count($lines) - 1; $index >= 0; --$index) {
            $line = trim($lines[$index]);
            if ('' === $line) {
                continue;
            }

            $result = $this->decodeJsonLine($line);
            if (null !== $result) {
                if ($isDebug) {
                    $this->writeStdoutDebugOutput($lines, $index);
                }

                return $result;
            }
        }

        throw new \RuntimeException(
            sprintf(
                'Failed to parse url requester output as JSON. Output: %s',
                trim($output)
            )
        );
    }

    /**
     * @param string $line
     *
     * @return array|null
     */
    private function decodeJsonLine($line)
    {
        if ('' === $line) {
            return null;
        }

        $result = json_decode($line, true);
        if (JSON_ERROR_NONE === json_last_error() && is_array($result)) {
            return $result;
        }

        return null;
    }

    /**
     * @param array $lines
     * @param int $jsonLineIndex
     *
     * @return void
     */
    private function writeStdoutDebugOutput($lines, $jsonLineIndex)
    {
        foreach ($lines as $index => $line) {
            if ($index === $jsonLineIndex) {
                continue;
            }

            $this->writeDebugOutput($line);
        }
    }

    /**
     * @param string $output
     *
     * @return void
     */
    private function writeDebugOutput($output)
    {
        if ('' === $output) {
            return;
        }

        file_put_contents(
            'php://stderr',
            $output . (preg_match('/(?:\r\n|\r|\n)\z/', $output) ? '' : PHP_EOL)
        );
    }
}
