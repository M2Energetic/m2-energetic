<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share as CustomerConfigShare;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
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
use Zend_Db_Expr;

class CollectSamplesCommand extends Command
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    private const COMMAND_NAME = 'energetic:collect-samples';
    private const ARGUMENT_FULL_ACTION_NAME = 'full_action_name';
    private const OPTION_STORE_ID = 'store-id';
    private const OPTION_HYVA_STORE_ID = 'hyva-store-id';
    private const OPTION_PATH = 'path';
    private const OPTION_CUSTOMER_ID = 'customer-id';
    private const OPTION_HYVA_CUSTOMER_ID = 'hyva-customer-id';
    private const OPTION_EXCLUDE_COLD_VARIATION = 'exclude-cold-variation';
    private const OPTION_EXCLUDE_GUEST_VARIATION = 'exclude-guest-variation';
    private const OPTION_EXCLUDE_CUSTOMER_VARIATION = 'exclude-customer-variation';
    private const OPTION_PRODUCT_TYPE = 'product-type';
    private const OPTION_AUTO = 'auto';
    private const OPTION_SEED = 'seed';
    private const CUSTOMER_ACCOUNT_SHARE_SCOPE_WEBSITE = '1';

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        EnergeticRegistry $energeticRegistry,
        EnergeticConfigProvider $energeticConfigProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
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
            'Store ID, e.g. 2'
        );
        $this->addOption(
            self::OPTION_HYVA_STORE_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Optional Hyva store ID. When provided, collect the same variations for this store into samples/hyva.'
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
            self::OPTION_HYVA_CUSTOMER_ID,
            null,
            InputOption::VALUE_REQUIRED,
            'Customer ID to emulate as logged in on Hyva store before dispatching the frontend request'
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
        $this->addOption(
            self::OPTION_EXCLUDE_CUSTOMER_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude customer variation'
        );
        $this->addOption(
            self::OPTION_PRODUCT_TYPE,
            null,
            InputOption::VALUE_REQUIRED,
            'Collect only samples for given product type, e.g. configurable'
        );
        $this->addOption(
            self::OPTION_AUTO,
            null,
            InputOption::VALUE_NONE,
            'Automatically choose rich product paths for selected product type(s)'
        );
        $this->addOption(
            self::OPTION_SEED,
            null,
            InputOption::VALUE_REQUIRED,
            'Optional integer seed for reproducible pseudo-random ordering of --auto product picks'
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

        $storeId = $input->getOption(self::OPTION_STORE_ID);
        if (null !== $storeId) {
            $storeId = (int) $storeId;
        }
        $hyvaStoreId = $input->getOption(self::OPTION_HYVA_STORE_ID);
        if (null !== $hyvaStoreId) {
            $hyvaStoreId = (int) $hyvaStoreId;
        }
        $paths = $input->getOption(self::OPTION_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);
        if (null !== $customerId) {
            $customerId = (int) $customerId;
        }
        $hyvaCustomerId = $input->getOption(self::OPTION_HYVA_CUSTOMER_ID);
        if (null !== $hyvaCustomerId) {
            $hyvaCustomerId = (int) $hyvaCustomerId;
        }
        $excludeColdVariation = $input->getOption(self::OPTION_EXCLUDE_COLD_VARIATION);
        $excludeGuestVariation = $input->getOption(self::OPTION_EXCLUDE_GUEST_VARIATION);
        $excludeCustomerVariation = $input->getOption(self::OPTION_EXCLUDE_CUSTOMER_VARIATION);
        $productType = $input->getOption(self::OPTION_PRODUCT_TYPE);
        $auto = (bool) $input->getOption(self::OPTION_AUTO);
        $seed = $input->getOption(self::OPTION_SEED);
        if (null !== $seed && '' !== $seed) {
            if (!is_numeric($seed) || (string) (int) $seed !== (string) $seed) {
                $output->writeln('<error>--' . self::OPTION_SEED . ' must be an integer</error>');
                return 1;
            }
            $seed = (int) $seed;
        } else {
            $seed = null;
        }

        if ($productType
            && !in_array($productType, CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES, true)
        ) {
            $output->writeln('<error>Unsupported product type: ' . $productType . '</error>');
            return 1;
        }
        if ($productType
            && $paths
        ) {
            $output->writeln('<error>Options --product-type and --path cannot be used together</error>');
            return 1;
        }

        if ($auto
            && $paths
        ) {
            $output->writeln('<error>Options --auto and --path cannot be used together</error>');
            return 1;
        }

        if (!$auto
            && !$paths
        ) {
            $output->writeln('<error>At least one --path is required when --auto is not used</error>');
            return 1;
        }

        if ($excludeGuestVariation
            && null === $customerId
            && null === $hyvaCustomerId
        ) {
            $output->writeln('<error>Guest variation cannot be excluded without specifying --customer-id and --hyva-customer-id</error>');
            return 1;
        }

        if ($excludeGuestVariation
            && $excludeCustomerVariation
        ) {
            $output->writeln('<error>Guest and customer variations cannot be excluded at the same time</error>');
            return 1;
        }

        if (null === $storeId
            && null === $hyvaStoreId
        ) {
            $output->writeln('<error>Either option --store-id or option --hyva-store-id should be set</error>');
            return 1;
        }
        if ($storeId === $hyvaStoreId) {
            $output->writeln('<error>Options --store-id and --hyva-store-id cannot be equal</error>');
            return 1;
        }

        if (null === $storeId
            && null !== $customerId
        ) {
            $output->writeln('<error>Option --customer-id requires option --store-id to be set</error>');
            return 1;
        }
        if (null === $hyvaStoreId
            && null !== $hyvaCustomerId
        ) {
            $output->writeln('<error>Option --hyva-customer-id requires option --hyva-store-id to be set</error>');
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
        if (($cacheTypes['block_html'] ?? null) != 1) {
            $output->writeln('<error>Only enabled "block_html" cache type is supported (change it in env.php)</error>');
            return 1;
        }

        if (null !== $customerId
            && null !== $storeId
            && !$this->validateCustomerForStore($customerId, $storeId, '--store-id', $output)
        ) {
            return 1;
        }
        if (null !== $hyvaCustomerId
            && null !== $hyvaStoreId
            && !$this->validateCustomerForStore($hyvaCustomerId, $hyvaStoreId, '--hyva-store-id', $output)
        ) {
            return 1;
        }

        $hyvaPaths = [];
        if ($hyvaStoreId) {
            if (!$this->getIsHyvaProvider()->provide($hyvaStoreId)) {
                $output->writeln('<error>Provided --hyva-store-id does not use Hyva theme</error>');
                return 1;
            }
            $hyvaPaths = $this->getProductsDataByPaths($hyvaStoreId, $paths, 'request_path');
        }
        if ($storeId) {
            if ($this->getIsHyvaProvider()->provide($storeId)) {
                $output->writeln('<error>Provided --store-id does not use Luma theme</error>');
                return 1;
            }
            $paths = $this->getProductsDataByPaths($storeId, $paths, 'request_path');
        }

        $collectedProductTypes = [];
        $hyvaCollectedProductTypes = [];
        if ($auto) {
            $paths = [];
            if ($storeId) {
                [$paths, $collectedProductTypes] = $this->getAutoPaths(
                    $storeId,
                    $productType,
                    $output,
                    $seed
                );
                if (!$paths) {
                    $output->writeln(
                        sprintf(
                            '<error>No auto product paths found for store ID: %d</error>',
                            $storeId
                        )
                    );
                    return 1;
                }

                $this->warnIfStoreHasNoProductRatings($storeId, $output);
            }

            $hyvaPaths = [];
            if ($hyvaStoreId) {
                [$hyvaPaths, $hyvaCollectedProductTypes] = $this->getAutoPaths(
                    $hyvaStoreId,
                    $productType,
                    $output,
                    $seed
                );
                if (!$hyvaPaths) {
                    $output->writeln(
                        sprintf(
                            '<error>No auto product paths found for Hyva store ID: %d</error>',
                            $hyvaStoreId
                        )
                    );
                    return 1;
                }

                $this->warnIfStoreHasNoProductRatings($hyvaStoreId, $output);
            }

        } elseif ($productType) {
            $collectedProductTypes = [$productType];
            $hyvaCollectedProductTypes = [$productType];
        } else {
            if ($storeId) {
                $collectedProductTypes = $this->getProductsDataByPaths($storeId, $paths, 'type_id');
            }
            if ($hyvaStoreId) {
                $hyvaCollectedProductTypes = $this->getProductsDataByPaths($hyvaStoreId, $hyvaPaths, 'type_id');
            }
            if (!$collectedProductTypes && !$hyvaCollectedProductTypes) {
                $output->writeln(
                    '<comment>Could not detect product types for requested paths; samples info will not list them.</comment>'
                );
            }
        }

        $outputDirectory = sprintf(
            '%s/%s',
            CollectMetadataInterface::OUTPUT_DIRECTORY,
            $fullActionName
        );
        $hyvaOutputDirectory = sprintf(
            '%s/hyva/%s',
            CollectMetadataInterface::OUTPUT_DIRECTORY,
            $fullActionName
        );
        if ($productType) {
            $outputDirectory .= '/' . $productType;
            $hyvaOutputDirectory .= '/' . $productType;
        }

        // // Filesystem is used only during logging or collect
        // // pull it from deferred dependencies
        // $this->getFilesystem()->clearOrCreateVarDirectory($outputDirectory);
        // if ($this->shouldPrepareHyvaOutputDirectory($storeId, $hyvaStoreId)) {
        //     $this->getFilesystem()->clearOrCreateVarDirectory($hyvaOutputDirectory);
        // }

        if (null !== $storeId) {
            // Filesystem is used only during logging or collect
            // pull it from deferred dependencies
            $this->getFilesystem()->clearOrCreateVarDirectory($outputDirectory);
        }
        if (null !== $hyvaStoreId) {
            // Filesystem is used only during logging or collect
            // pull it from deferred dependencies
            $this->getFilesystem()->clearOrCreateVarDirectory($hyvaOutputDirectory);
        }

        $result = 0;
        if (null !== $storeId) {
            $result = $this->handleVariations(
                $output,
                $storeId,
                $fullActionName,
                $paths,
                $customerId,
                $excludeColdVariation,
                $excludeGuestVariation,
                $excludeCustomerVariation
            );
        }

        if (null !== $hyvaStoreId) {
            $hyvaResult = $this->handleVariations(
                $output,
                $hyvaStoreId,
                $fullActionName,
                $hyvaPaths,
                $hyvaCustomerId,
                $excludeColdVariation,
                $excludeGuestVariation,
                $excludeCustomerVariation
            );
            if (0 !== $hyvaResult) {
                $result = $hyvaResult;
            }
        }

        $this->writeSamplesInfo(
            $fullActionName,
            $collectedProductTypes,
            $hyvaCollectedProductTypes,
            $customerId,
            $hyvaCustomerId,
            $excludeColdVariation,
            $excludeGuestVariation,
            $excludeCustomerVariation,
            $storeId,
            $hyvaStoreId
        );

        return $result;
    }

    /**
     * Save (and merge with any pre-existing entry) a samples.txt summary for a given
     * full action name. Booleans are OR-ed and product types are unioned across runs,
     * so the file always reflects what is currently sitting in the samples directory.
     *
     * @param string $fullActionName
     * @param string[] $collectedProductTypes
     * @param string[] $hyvaCollectedProductTypes
     * @param int|null $customerId
     * @param int|null $hyvaCustomerId
     * @param bool $excludeColdVariation
     * @param bool $excludeGuestVariation
     * @param bool $excludeCustomerVariation
     * @param int $storeId
     * @param int|null $hyvaStoreId
     *
     * @return void
     */
    private function writeSamplesInfo(
        $fullActionName,
        $collectedProductTypes,
        $hyvaCollectedProductTypes,
        $customerId,
        $hyvaCustomerId,
        $excludeColdVariation,
        $excludeGuestVariation,
        $excludeCustomerVariation,
        $storeId,
        $hyvaStoreId
    ) {
        $hasCustomerVariation = !$excludeCustomerVariation && null !== $customerId;
        $hyvaHasCustomerVariation = !$excludeCustomerVariation && null !== $hyvaCustomerId;

        if (null !== $storeId) {
            $info = $this->prepareSamplesInfo(
                $storeId,
                $hyvaStoreId,
                $customerId,
                $hyvaCustomerId,
                $collectedProductTypes,
                $excludeColdVariation,
                $excludeGuestVariation,
                $hasCustomerVariation,
                $hyvaHasCustomerVariation
            );

            $relativePath = sprintf(
                '%s/%s/samples.txt',
                CollectMetadataInterface::OUTPUT_DIRECTORY,
                $fullActionName
            );
            $this->mergeAndSaveSamplesInfo($relativePath, $info);
        }

        if (null !== $hyvaStoreId) {
            $info = $this->prepareSamplesInfo(
                $storeId,
                $hyvaStoreId,
                $customerId,
                $hyvaCustomerId,
                $hyvaCollectedProductTypes,
                $excludeColdVariation,
                $excludeGuestVariation,
                $hasCustomerVariation,
                $hyvaHasCustomerVariation
            );

            $hyvaRelativePath = sprintf(
                '%s/hyva/%s/samples.txt',
                CollectMetadataInterface::OUTPUT_DIRECTORY,
                $fullActionName
            );
            $this->mergeAndSaveSamplesInfo($hyvaRelativePath, $info);
        }
    }

    /**
     * @param int|null $storeId
     * @param int|null $hyvaStoreId
     * @param int|null $customerId
     * @param int|null $hyvaCustomerId
     * @param string[] $collectedProductTypes
     * @param bool $excludeColdVariation
     * @param bool $excludeGuestVariation
     * @param bool $hasCustomerVariation
     * @param bool $hyvaHasCustomerVariation
     *
     * @return array
     */
    private function prepareSamplesInfo(
        $storeId,
        $hyvaStoreId,
        $customerId,
        $hyvaCustomerId,
        $collectedProductTypes,
        $excludeColdVariation,
        $excludeGuestVariation,
        $hasCustomerVariation,
        $hyvaHasCustomerVariation
    ) {
        $info = [
            'product_types' => $collectedProductTypes,
            'store_id' => $storeId,
            'hyva_store_id' => $hyvaStoreId,
            'customer' => $hasCustomerVariation,
            'customer_id' => $hasCustomerVariation ? (int) $customerId : null,
            'hyva_customer_id' => $hyvaHasCustomerVariation ? (int) $hyvaCustomerId : null,
            'guest' => !$excludeGuestVariation,
            'cold_requests' => !$excludeColdVariation,
            // both branches of the iteration include $isColdRequest=false,
            // so hot requests are always collected
            'hot_requests' => true,
        ];

        return $info;
    }

    /**
     * @param string $relativePath
     * @param array $info
     *
     * @return void
     */
    private function mergeAndSaveSamplesInfo($relativePath, array $info)
    {
        $existing = $this->parseSamplesInfo($this->getFilesystem()->readVarFile($relativePath));

        $mergedProductTypes = array_values(array_unique(array_merge(
            $existing['product_types'] ?? [],
            $info['product_types']
        )));
        sort($mergedProductTypes);

        $merged = [
            'product_types' => $mergedProductTypes,
            'store_id' => $info['store_id'] ?? ($existing['store_id'] ?? null),
            'hyva_store_id' => $info['hyva_store_id'] ?? ($existing['hyva_store_id'] ?? null),
            'customer' => ($existing['customer'] ?? false) || $info['customer'],
            // Prefer newly provided customer_id; otherwise keep whatever was stored
            // previously, so that re-running without --customer-id does not erase it.
            'customer_id' => $info['customer_id'] ?? ($existing['customer_id'] ?? null),
            'hyva_customer_id' => $info['hyva_customer_id'] ?? ($existing['hyva_customer_id'] ?? null),
            'guest' => ($existing['guest'] ?? false) || $info['guest'],
            'cold_requests' => ($existing['cold_requests'] ?? false) || $info['cold_requests'],
            'hot_requests' => ($existing['hot_requests'] ?? false) || $info['hot_requests'],
        ];

        $this->getFilesystem()->saveVarFile($relativePath, $this->formatSamplesInfo($merged));
    }

    /**
     * @param string|null $content
     *
     * @return array
     */
    private function parseSamplesInfo($content)
    {
        if (null === $content || '' === trim($content)) {
            return [];
        }

        $booleanKeys = ['customer', 'guest', 'cold_requests', 'hot_requests'];
        $result = [];

        foreach (preg_split('/\R/', $content) as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }

            $colonPosition = strpos($line, ':');
            if (false === $colonPosition) {
                continue;
            }

            $key = trim(substr($line, 0, $colonPosition));
            $value = trim(substr($line, $colonPosition + 1));

            if ('product_types' === $key) {
                $result[$key] = '' === $value
                    ? []
                    : array_values(array_filter(array_map('trim', explode(',', $value))));
                continue;
            }

            if ('customer_id' === $key || 'hyva_customer_id' === $key) {
                $result[$key] = '' === $value ? null : (int) $value;
                continue;
            }

            if (in_array($key, $booleanKeys, true)) {
                $result[$key] = 'yes' === strtolower($value);
            }
        }

        return $result;
    }

    /**
     * @param array $info
     *
     * @return string
     */
    private function formatSamplesInfo(array $info)
    {
        return sprintf(
            "product_types: %s\nstore_id: %s\nhyva_store_id: %s\ncustomer: %s\ncustomer_id: %s\nhyva_customer_id: %s\nguest: %s\ncold_requests: %s\nhot_requests: %s\n",
            implode(', ', $info['product_types']),
            $info['store_id'],
            $info['hyva_store_id'],
            $info['customer'] ? 'yes' : 'no',
            null === ($info['customer_id'] ?? null) ? '' : (string) $info['customer_id'],
            null === ($info['hyva_customer_id'] ?? null) ? '' : (string) $info['hyva_customer_id'],
            $info['guest'] ? 'yes' : 'no',
            $info['cold_requests'] ? 'yes' : 'no',
            $info['hot_requests'] ? 'yes' : 'no'
        );
    }

    // TODO: remove
    // /**
    //  * @param int $storeId
    //  * @param int|null $hyvaStoreId
    //  *
    //  * @return bool
    //  */
    // private function shouldPrepareHyvaOutputDirectory($storeId, $hyvaStoreId)
    // {
    //     if ($this->getIsHyvaProvider()->provide($storeId)) {
    //         return true;
    //     }

    //     return null !== $hyvaStoreId
    //         && $this->getIsHyvaProvider()->provide($hyvaStoreId);
    // }

    /**
     * @param OutputInterface $output
     * @param int $storeId
     * @param string $fullActionName
     * @param array $paths
     * @param int|null $customerId
     * @param bool $excludeColdVariation
     * @param bool $excludeGuestVariation
     * @param bool $excludeCustomerVariation
     *
     * @return int
     */
    private function handleVariations(
        $output,
        $storeId,
        $fullActionName,
        $paths,
        $customerId,
        $excludeColdVariation,
        $excludeGuestVariation,
        $excludeCustomerVariation
    ) {
        $requestCustomerIds = [];
        if ($excludeGuestVariation) {
            $requestCustomerIds[] = $customerId;
        } elseif ($excludeCustomerVariation) {
            $requestCustomerIds[] = null;
        } else {
            $requestCustomerIds = [null, $customerId];
        }

        $result = 0;
        foreach ($paths as $requestPath) {
            foreach (array_unique($requestCustomerIds) as $requestCustomerId) {
                foreach ($excludeColdVariation ? [false] : [true, false] as $isColdRequest) {
                    $output->writeln(
                        sprintf(
                            <<<EOT
<info>Requesting: %s
Store ID: %d
Full Action Name: %s
Customer ID: %s
Is cold request: %s</info>
EOT
                            ,
                            $this->buildUrl($storeId, $requestPath),
                            $storeId,
                            $fullActionName,
                            null === $requestCustomerId ? 'null' : (string) $requestCustomerId,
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
                        $isColdRequest,
                        $output->isDebug()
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
                        $result = 1;
                    }
                    $output->writeln('');
                }
            }
        }

        return $result;
    }

    /**
     * @param int $storeId
     * @param string $path
     *
     * @return string
     */
    private function buildUrl($storeId, $path)
    {
        $store = $this->storeManager->getStore($storeId);
        $isSecure = $store->isUrlSecure();
        $baseUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $isSecure);

        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
    }

    /**
     * @param int $customerId
     * @param int $storeId
     * @param string $optionName
     * @param OutputInterface $output
     *
     * @return bool
     */
    private function validateCustomerForStore(
        $customerId,
        $storeId,
        $optionName,
        OutputInterface $output
    ) {
        $store = $this->storeManager->getStore($storeId);
        $storeWebsiteId = (int) $store->getWebsiteId();

        $customer = $this->findCustomerForValidation($customerId);
        if (!$customer) {
            $output->writeln('<error>Customer ID does not exist: ' . $customerId . '</error>');
            return false;
        }

        $customerWebsiteId = (int) $customer['website_id'];
        $shareScope = (string) $this->scopeConfig->getValue(
            CustomerConfigShare::XML_PATH_CUSTOMER_ACCOUNT_SHARE,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if (self::CUSTOMER_ACCOUNT_SHARE_SCOPE_WEBSITE === $shareScope
            && $customerWebsiteId !== $storeWebsiteId
        ) {
            $output->writeln(
                sprintf(
                    '<error>Customer ID %d belongs to website ID %d, but store ID %d belongs to website ID %d. '
                    . 'Use a customer from the same website, change %s, or omit --customer-id.</error>',
                    $customerId,
                    $customerWebsiteId,
                    $storeId,
                    $storeWebsiteId,
                    $optionName

                )
            );
            return false;
        }

        return true;
    }

    /**
     * @param int $customerId
     *
     * @return array|null
     */
    private function findCustomerForValidation($customerId)
    {
        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(CustomerInterface::class);

        $select = $connection->select()
            ->from(
                $metadata->getEntityTable(),
                [
                    'entity_id' => $metadata->getIdentifierField(),
                    CustomerInterface::WEBSITE_ID,
                ]
            )
            ->where($metadata->getIdentifierField() . ' = :customer_id');

        $row = $connection->fetchRow(
            (string) $select,
            [
                ':customer_id' => (int) $customerId,
            ]
        );

        return $row ?: null;
    }

    /**
     * @param int $storeId
     * @param string|null $productType
     * @param OutputInterface $output
     * @param int|null $seed
     *
     * @return array{0: string[], 1: string[]} tuple of [paths, collected product types]
     */
    private function getAutoPaths(
        $storeId,
        $productType,
        OutputInterface $output,
        ?int $seed = null
    ) {
        $paths = [];
        $collectedProductTypes = [];
        $productTypes = $productType
            ? [$productType]
            : CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES;

        foreach ($productTypes as $oneProductType) {
            $product = $this->findAutoProduct($storeId, $oneProductType, $seed);
            if (!$product) {
                $output->writeln(
                    '<comment>No auto product found for type: ' . $oneProductType . '</comment>'
                );
                continue;
            }

            $path = '/' . ltrim($product['request_path'], '/');
            $paths[] = $path;
            $collectedProductTypes[] = $oneProductType;
            $output->writeln(
                sprintf(
                    '<info>In store %d auto selected %s product: #%d %s '
                    . '(reviews=%d, rating_votes=%d, related=%d, upsell=%d, crosssell=%d)</info>',
                    $storeId,
                    $oneProductType,
                    $product['entity_id'],
                    $path,
                    $product['approved_review_count'],
                    $product['rating_vote_count'],
                    $product['related_count'],
                    $product['upsell_count'],
                    $product['crosssell_count']
                )
            );
        }

        return [$paths, $collectedProductTypes];
    }

    /**
     * @param int $storeId
     * @param string $productType
     * @param int|null $seed
     *
     * @return array|null
     */
    private function findAutoProduct($storeId, $productType, ?int $seed = null)
    {
        $result = $this->getSuitableProductsProvider()->provide(
            $storeId,
            $productType,
            1,
            true,
            true,
            $seed
        );

        return $result ? $result[0] : null;
    }

    /**
     * @param int $storeId
     * @param string[] $paths
     * @param string $dataKey
     *
     * @return string[]
     */
    private function getProductsDataByPaths(
        $storeId,
        $paths,
        $dataKey
    ) {
        if (!in_array($dataKey, ['type_id', 'request_path'])) {
            throw new LocalizedException(__('Unknown $dataKey: %1', $dataKey));
        }

        $normalizedPaths = [];
        $productIds = [];
        foreach ($paths as $path) {
            $path = trim((string) $path);
            if ('' === $path) {
                continue;
            }

            $normalizedPaths[] = ltrim($path, '/');
            $productId = $this->extractProductIdFromControllerPath($path);
            if (null !== $productId) {
                $productIds[] = $productId;
            }
        }
        $normalizedPaths = array_values(array_unique($normalizedPaths));
        $productIds = array_values(array_unique($productIds));
        if (!$normalizedPaths && !$productIds) {
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
        $productIdentifierField = $metadata->getIdentifierField();
        $urlRewriteTable = $this->resourceConnection->getTableName('url_rewrite');
        $result = [];

        if ($normalizedPaths) {
            $select = $connection->select()
                ->from(
                    ['ur' => $urlRewriteTable],
                    'type_id' === $dataKey ? [] : ['request_path']
                )
                ->join(
                    ['e' => $metadata->getEntityTable()],
                    sprintf('e.%s = ur.entity_id', $productIdentifierField),
                    'request_path' === $dataKey ? [] : ['type_id' => 'e.' . ProductInterface::TYPE_ID]
                )
                ->where('ur.entity_type = :url_rewrite_entity_type')
                ->where('ur.store_id = :store_id')
                ->where('ur.redirect_type = :redirect_type')
                ->where('ur.request_path IN (?)', $normalizedPaths)
                ->group('e.' . ProductInterface::TYPE_ID)
                ->order('e.' . ProductInterface::TYPE_ID . ' ASC');

            $result = array_merge(
                $result,
                $connection->fetchCol(
                    (string) $select,
                    [
                        ':store_id' => (int) $storeId,
                        ':url_rewrite_entity_type' => 'product',
                        ':redirect_type' => 0,
                    ]
                )
            );
        }

        if ($productIds) {
            if ('type_id' === $dataKey) {
                $select = $connection->select()
                    ->from(
                        ['e' => $metadata->getEntityTable()],
                        ['type_id' => 'e.' . ProductInterface::TYPE_ID]
                    )
                    ->where('e.' . $productIdentifierField . ' IN (?)', $productIds)
                    ->group('e.' . ProductInterface::TYPE_ID)
                    ->order('e.' . ProductInterface::TYPE_ID . ' ASC');
            }
            if ('request_path' === $dataKey) {
                $select = $connection->select()
                    ->from(
                        ['ur' => $urlRewriteTable],
                        ['request_path' => 'ur.' . UrlRewrite::REQUEST_PATH]
                    )
                    ->where('ur.' . UrlRewrite::ENTITY_ID . ' IN (?)', $productIds);
            }

            $result = array_merge(
                $result,
                $connection->fetchCol((string) $select)
            );
        }

        if ('type_id' === $dataKey) {
            return array_values(array_intersect(
                CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES,
                array_values(array_unique($result))
            ));
        }
        if ('request_path' === $dataKey) {
            return array_unique($result);
        }
        return [];
    }

    /**
     * @param string $path
     *
     * @return int|null
     */
    private function extractProductIdFromControllerPath($path)
    {
        if (!preg_match('#(?:^|/)catalog/product/view/id/(\d+)(?:/|$)#', $path, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @param int $storeId
     * @param OutputInterface $output
     *
     * @return void
     */
    private function warnIfStoreHasNoProductRatings($storeId, OutputInterface $output)
    {
        $connection = $this->resourceConnection->getConnection();

        $select = $connection->select()
            ->from(
                ['main_table' => $this->resourceConnection->getTableName('rating')],
                ['rating_count' => new Zend_Db_Expr('COUNT(*)')]
            )
            ->join(
                ['rating_entity' => $this->resourceConnection->getTableName('rating_entity')],
                'main_table.entity_id = rating_entity.entity_id',
                []
            )
            ->join(
                ['rating_store' => $this->resourceConnection->getTableName('rating_store')],
                'main_table.rating_id = rating_store.rating_id',
                []
            )
            ->where('rating_store.store_id = :store_id')
            ->where('main_table.is_active = :is_active')
            ->where('rating_entity.entity_code = :rating_entity_code');

        if (
            (int) $connection->fetchOne(
                (string) $select,
                [
                    ':store_id' => (int) $storeId,
                    ':is_active' => 1,
                    ':rating_entity_code' => 'product',
                ]
            ) === 0
        ) {
            $output->writeln(
                '<comment>Selected store has no active product ratings; '
                . 'review rating option queries may be absent from samples.</comment>'
            );
        }
    }
}
