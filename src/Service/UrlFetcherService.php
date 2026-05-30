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

        return json_decode($process->getOutput(), true);
    }
}
