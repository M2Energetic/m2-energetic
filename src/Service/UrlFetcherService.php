<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Service;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Service\UrlRequester\UrlRequesterCommand;

class UrlFetcherService
{
    private const PROCESS_TIMEOUT = 120;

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
        ProcessCreatorService $processCreatorService
    ) {
        $this->directoryList = $directoryList;
        $this->processCreatorService = $processCreatorService;
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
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
        $processTimeout = self::PROCESS_TIMEOUT,
        $isInternalRefresh = false // only for internal use
    ) {
        $magentoRoot = $this->directoryList->getRoot();
        $magentoBin = $magentoRoot . '/bin/magento';

        $command = [
            $magentoBin,
            UrlRequesterCommand::COMMAND_NAME,
            (string) (int) $storeId,
            $path,
            $fullActionName,
        ];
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

        $process = $this->processCreatorService->execute($command, $magentoRoot);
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

        return json_decode($process->getOutput(), true);
    }
}
