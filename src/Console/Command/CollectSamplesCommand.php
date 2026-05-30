<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class CollectSamplesCommand extends Command
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    private const COMMAND_NAME = 'energetic:collect-samples';
    private const ARGUMENT_FULL_ACTION_NAME = 'full_action_name';
    private const OPTION_STORE_ID = 'store-id';
    private const OPTION_PATH = 'path';
    private const OPTION_CUSTOMER_ID = 'customer-id';
    private const OPTION_EXCLUDE_COLD_VARIATION = 'exclude-cold-variation';
    private const OPTION_EXCLUDE_GUEST_VARIATION = 'exclude-guest-variation';

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        EnergeticRegistry $energeticRegistry,
        EnergeticConfigProvider $energeticConfigProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

    /**
     * @return void
     */
    protected function configure()
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Dispatch URL paths internally and collect samples of SQL queries');

        $this->addArgument(
            self::ARGUMENT_FULL_ACTION_NAME,
            InputArgument::OPTIONAL,
            'Full action name, e.g. catalog_product_view',
            // TODO: remove this default if more
            // "full action names" will be supported in the future
            CollectMetadataInterface::FULL_ACTION_NAME_CATALOG_PRODUCT_VIEW
        );
        $this->addOption(
            self::OPTION_STORE_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Store ID, e.g. 2',
            1
        );
        $this->addOption(
            self::OPTION_PATH,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Request path, e.g. /my-product.html - can be specified multiple times'
        );
        $this->addOption(
            self::OPTION_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID to emulate as logged in before dispatching the frontend request'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_COLD_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude cold variation'
        );
        $this->addOption(
            self::OPTION_EXCLUDE_GUEST_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude guest variation'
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
        $fullActionName = $input->getArgument(self::ARGUMENT_FULL_ACTION_NAME);
        if (!in_array($fullActionName, CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES)) {
            $output->writeln('<error>Unsupported full action name: ' . $fullActionName . '</error>');
            return 1;
        }

        $storeId = (int) $input->getOption(self::OPTION_STORE_ID);
        $paths = $input->getOption(self::OPTION_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);
        $excludeColdVariation = $input->getOption(self::OPTION_EXCLUDE_COLD_VARIATION);
        $excludeGuestVariation = $input->getOption(self::OPTION_EXCLUDE_GUEST_VARIATION);

        if ($excludeGuestVariation
            && null === $customerId
        ) {
            $output->writeln('<error>Guest variation cannot be excluded without customer ID</error>');
            return 1;
        }

        $this->setIsCollect($fullActionName);

        $isEnabled = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED);
        if (!$isEnabled) {
            return 0;
        }

        $mageMode = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::MAGE_MODE);
        if ('production' !== $mageMode) {
            $output->writeln('<error>Only "production" MAGE_MODE is supported (change it in env.php)</error>');
            return 1;
        }

        $cacheTypes = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CACHE_TYPES);
        if (1 != $cacheTypes['block_html'] ?? null) {
            $output->writeln('<error>Only enabled "block_html" cache type is supported (change it in env.php)</error>');
            return 1;
        }

        $outputDirectory = sprintf(
            '%s/%s',
            CollectMetadataInterface::OUTPUT_DIRECTORY,
            $fullActionName
        );
        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->clearOrCreateVarDirectory($outputDirectory);

        $this->handleVariations(
            $output,
            $storeId,
            $fullActionName,
            $paths,
            $customerId,
            $excludeColdVariation,
            $excludeGuestVariation
        );

        return 0;
    }

    /**
     * @param OutputInterface $output
     * @param int $storeId
     * @param string $fullActionName
     * @param array $paths
     * @param int|null $customerId
     * @param bool $excludeColdVariation
     * @param bool $excludeGuestVariation
     *
     * @return void
     */
    private function handleVariations(
        $output,
        $storeId,
        $fullActionName,
        $paths,
        $customerId,
        $excludeColdVariation,
        $excludeGuestVariation
    ) {
        foreach ($paths as $requestPath) {
            foreach (array_unique($excludeGuestVariation ? [$customerId] : [null, $customerId]) as $requestCustomerId) {
                foreach ($excludeColdVariation ? [false] : [true, false] as $isColdRequest) {
                    $output->writeln(
                        sprintf(
                            <<<EOT
<info>Requesting: %s
Store ID: %d
Full Action Name: %s
Customer ID: %d
Is cold request: %s</info>
EOT
                            ,
                            $requestPath,
                            $storeId,
                            $fullActionName,
                            $requestCustomerId ? $requestCustomerId : 'null',
                            $isColdRequest ? 'yes' : 'no'
                        )
                    );

                    // UrlFetcherService is used only during collect
                    // pull it from deferred dependencies
                    [
                        'status' => $status,
                        'html_length' => $htmlLength,
                        'html' => $html,
                    ] = $this->getUrlFetcherService()->execute(
                        $storeId,
                        $requestPath,
                        $fullActionName,
                        $requestCustomerId,
                        $isColdRequest
                    );

                    if ($output->isVeryVerbose()) {
                        $output->writeln('');
                        $output->writeln('<comment>Response body:</comment>');
                        $output->writeln($html);
                    }
                    $output->writeln('<info>Response status:</info> ' . $status);
                    $output->writeln('<info>Response length:</info> ' . $htmlLength);
                    if (200 != $status) {
                        $output->writeln('<error>Expected status 200 - sample not collected</error>');
                    }
                    $output->writeln('');
                }
            }
        }
    }
}
