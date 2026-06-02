<?php

declare(strict_types=1);

// phpcs:disable Magento2.Security.Superglobal.SuperglobalUsageWarning

namespace PCODE\M2Energetic\Service\UrlRequester;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class UrlRequesterCommand extends Command
{
    use DeferredDependenciesTrait;

    public const COMMAND_NAME = 'energetic:url-requester';
    private const ARG_STORE_ID = 'store_id';
    private const ARG_PATH = 'path';
    private const ARG_FULL_ACTION_NAME = 'full_action_name';
    public const OPTION_CUSTOMER_ID = 'customer-id';
    public const OPTION_COLD_REQUEST = 'cold-request';
    public const OPTION_INTERNAL_REFRESH = 'internal-refresh';
    private const INDEX_PHP_PREFIX = '/index.php';

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        ConfigProvider $energeticConfigProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @return void
     */
    protected function configure()
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Dispatch URL internally and dump SQL queries');

        $this->addArgument(
            self::ARG_STORE_ID,
            InputArgument::REQUIRED,
            'Store ID, e.g. 2'
        );
        $this->addArgument(
            self::ARG_PATH,
            InputArgument::REQUIRED,
            'Request path, e.g. /my-product.html'
        );
        $this->addArgument(
            self::ARG_FULL_ACTION_NAME,
            InputArgument::REQUIRED,
            'Full action name, e.g. catalog_product_view'
        );
        $this->addOption(
            self::OPTION_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID to emulate as logged in before dispatching the frontend request'
        );
        $this->addOption(
            self::OPTION_COLD_REQUEST,
            null,
            InputOption::VALUE_NONE,
            'Do cold request'
        );
        $this->addOption(
            self::OPTION_INTERNAL_REFRESH,
            null,
            InputOption::VALUE_NONE,
            'Do internal refresh'
        );
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeId = (int) $input->getArgument(self::ARG_STORE_ID);
        $path = $input->getArgument(self::ARG_PATH);
        $fullActionName = $input->getArgument(self::ARG_FULL_ACTION_NAME);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);
        $isColdRequest = $input->getOption(self::OPTION_COLD_REQUEST);
        $isInternalRefresh = $input->getOption(self::OPTION_INTERNAL_REFRESH);

        // remove "/index.php" from the front of the path
        if (strpos($path, self::INDEX_PHP_PREFIX) === 0) {
            $path = substr($path, strlen(self::INDEX_PHP_PREFIX));
        }

        $urlRequesterMode = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::URL_REQUESTER_MODE);

        $urlRequesterService = null;
        if (ConfigMetadataInterface::URL_REQUESTER_MODE_NATIVE === $urlRequesterMode) {
            // UrlRequesterNativeService is used only during collect
            // pull it from deferred dependencies
            $urlRequesterService = $this->getUrlRequesterNativeService();
        } elseif (ConfigMetadataInterface::URL_REQUESTER_MODE_CURL === $urlRequesterMode) {
            // UrlRequesterCurlService is used only during collect
            // pull it from deferred dependencies
            $urlRequesterService = $this->getUrlRequesterCurlService();
        }

        $result = $urlRequesterService->execute(
            $storeId,
            $path,
            $fullActionName,
            $customerId,
            $isColdRequest,
            $isInternalRefresh,
            $output->isDebug()
        );

        /** @var string $jsonResult */
        $jsonResult = json_encode($result);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $output->writeln(json_last_error_msg());
            return 1;
        }

        $output->writeln($jsonResult);

        return 0;
    }
}
