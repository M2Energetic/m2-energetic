<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share as CustomerConfigShare;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ConfigProvider as EnergeticConfigProvider;
use PCODE\M2Energetic\Provider\ProductsDataByPathsProvider;
use PCODE\M2Energetic\Provider\SessionIdProvider as EnergeticSessionIdProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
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
    private const OPTION_EXCLUDE_HOT_VARIATION = 'exclude-hot-variation';
    private const OPTION_EXCLUDE_GUEST_VARIATION = 'exclude-guest-variation';
    private const OPTION_EXCLUDE_CUSTOMER_VARIATION = 'exclude-customer-variation';
    private const OPTION_AUTO = 'auto';
    private const OPTION_SEED = 'seed';
    private const CUSTOMER_ACCOUNT_SHARE_SCOPE_WEBSITE = '1';
    private const MAX_SAMPLES_INFO_PRODUCT_IDS = 1000;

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

    /**
     * @var EnergeticSessionIdProvider
     */
    private $energeticSessionIdProvider;

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        EnergeticRegistry $energeticRegistry,
        EnergeticConfigProvider $energeticConfigProvider,
        EnergeticSessionIdProvider $energeticSessionIdProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSessionIdProvider = $energeticSessionIdProvider;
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
            self::OPTION_EXCLUDE_HOT_VARIATION,
            null,
            InputOption::VALUE_NONE,
            'Exclude hot variation'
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
        $basePaths = $input->getOption(self::OPTION_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);
        if (null !== $customerId) {
            $customerId = (int) $customerId;
        }
        $hyvaCustomerId = $input->getOption(self::OPTION_HYVA_CUSTOMER_ID);
        if (null !== $hyvaCustomerId) {
            $hyvaCustomerId = (int) $hyvaCustomerId;
        }
        $excludeColdVariation = $input->getOption(self::OPTION_EXCLUDE_COLD_VARIATION);
        $excludeHotVariation = $input->getOption(self::OPTION_EXCLUDE_HOT_VARIATION);
        $excludeGuestVariation = $input->getOption(self::OPTION_EXCLUDE_GUEST_VARIATION);
        $excludeCustomerVariation = $input->getOption(self::OPTION_EXCLUDE_CUSTOMER_VARIATION);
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

        if ($auto
            && $basePaths
        ) {
            $output->writeln('<error>Options --auto and --path cannot be used together</error>');
            return 1;
        }

        if (!$auto
            && !$basePaths
        ) {
            $output->writeln('<error>At least one --path is required when --auto is not used</error>');
            return 1;
        }

        if ($excludeColdVariation
            && $excludeHotVariation
        ) {
            $output->writeln('<error>Cold and hot variations cannot be excluded at the same time</error>');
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
            && !$this->validateCustomerForStore(
                $customerId,
                $storeId,
                '--store-id',
                $output
            )
        ) {
            return 1;
        }
        if (null !== $hyvaCustomerId
            && null !== $hyvaStoreId
            && !$this->validateCustomerForStore(
                $hyvaCustomerId,
                $hyvaStoreId,
                '--hyva-store-id',
                $output
            )
        ) {
            return 1;
        }

        if ($basePaths) {
            if (null !== $storeId) {
                $error = $this->validatePathsNotOnHomepage(
                    $storeId,
                    $basePaths,
                    $output
                );
                if (null !== $error) {
                    $output->writeln($error);
                    return 1;
                }
            }
            if (null !== $hyvaStoreId) {
                $error = $this->validatePathsNotOnHomepage(
                    $hyvaStoreId,
                    $basePaths,
                    $output
                );
                if (null !== $error) {
                    $output->writeln($error);
                    return 1;
                }
            }
        }

        $paths = $basePaths;

        // split $basePaths into two arrays: $paths and $hyvaPaths
        $hyvaPaths = [];
        if ($storeId) {
            if ($this->getIsHyvaProvider()->provide($storeId)) {
                $output->writeln('<error>Provided --store-id does not use Luma theme</error>');
                return 1;
            }
            $paths = $this->getProductsDataByPathsProvider()->provide(
                $storeId,
                $basePaths,
                ProductsDataByPathsProvider::DATA_KEY_REQUEST_PATH
            );
        }
        if ($hyvaStoreId) {
            if (!$this->getIsHyvaProvider()->provide($hyvaStoreId)) {
                $output->writeln('<error>Provided --hyva-store-id does not use Hyva theme</error>');
                return 1;
            }
            $hyvaPaths = $this->getProductsDataByPathsProvider()->provide(
                $hyvaStoreId,
                $basePaths,
                ProductsDataByPathsProvider::DATA_KEY_REQUEST_PATH
            );
        }

        $collectedProductTypes = [];
        $collectedProductIds = [];
        $hyvaCollectedProductTypes = [];
        $hyvaCollectedProductIds = [];
        if ($auto) {
            $paths = [];
            if ($storeId) {
                [$paths, $collectedProductTypes, $collectedProductIds] = $this->getAutoPathsProvider()->provide(
                    $storeId,
                    null,
                    $seed,
                    $output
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
                [$hyvaPaths, $hyvaCollectedProductTypes, $hyvaCollectedProductIds] = $this->getAutoPathsProvider()->provide(
                    $hyvaStoreId,
                    null,
                    $seed,
                    $output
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
        } else {
            if ($storeId) {
                $collectedProductTypes = $this->getProductsDataByPathsProvider()->provide(
                    $storeId,
                    $paths,
                    ProductsDataByPathsProvider::DATA_KEY_TYPE_ID
                );
            }
            if ($hyvaStoreId) {
                $hyvaCollectedProductTypes = $this->getProductsDataByPathsProvider()->provide(
                    $hyvaStoreId,
                    $hyvaPaths,
                    ProductsDataByPathsProvider::DATA_KEY_TYPE_ID
                );
            }
            if (!$collectedProductTypes && !$hyvaCollectedProductTypes) {
                $output->writeln(
                    '<comment>Could not detect product types for requested paths; samples info will not list them.</comment>'
                );
            }
        }

        if (!$auto) {
            if ($basePaths) {
                if ($storeId) {
                    $collectedProductIds = $this->getProductsDataByPathsProvider()->provide(
                        $storeId,
                        $basePaths,
                        ProductsDataByPathsProvider::DATA_KEY_ENTITY_ID
                    );
                }
                if ($hyvaStoreId) {
                    $hyvaCollectedProductIds = $this->getProductsDataByPathsProvider()->provide(
                        $hyvaStoreId,
                        $basePaths,
                        ProductsDataByPathsProvider::DATA_KEY_ENTITY_ID
                    );
                }
            } else {
                throw new RuntimeException('TODO: Handle case when no base paths are provided.');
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
                $excludeHotVariation,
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
                $excludeHotVariation,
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
            $collectedProductIds,
            $hyvaCollectedProductIds,
            $customerId,
            $hyvaCustomerId,
            $excludeColdVariation,
            $excludeHotVariation,
            $excludeGuestVariation,
            $excludeCustomerVariation,
            $storeId,
            $hyvaStoreId
        );

        $this->writeMetadataTablesInfo();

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
     * @param int[] $collectedProductIds
     * @param int[] $hyvaCollectedProductIds
     * @param int|null $customerId
     * @param int|null $hyvaCustomerId
     * @param bool $excludeColdVariation
     * @param bool $excludeHotVariation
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
        $collectedProductIds,
        $hyvaCollectedProductIds,
        $customerId,
        $hyvaCustomerId,
        $excludeColdVariation,
        $excludeHotVariation,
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
                $collectedProductIds,
                $excludeColdVariation,
                $excludeHotVariation,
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
                $hyvaCollectedProductIds,
                $excludeColdVariation,
                $excludeHotVariation,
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
     * @param int[] $collectedProductIds
     * @param bool $excludeColdVariation
     * @param bool $excludeHotVariation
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
        $collectedProductIds,
        $excludeColdVariation,
        $excludeHotVariation,
        $excludeGuestVariation,
        $hasCustomerVariation,
        $hyvaHasCustomerVariation
    ) {
        $info = [
            'product_types' => $collectedProductTypes,
            'product_ids' => $collectedProductIds,
            'store_id' => $storeId,
            'hyva_store_id' => $hyvaStoreId,
            'customer' => $hasCustomerVariation,
            'customer_id' => $hasCustomerVariation ? (int) $customerId : null,
            'hyva_customer_id' => $hyvaHasCustomerVariation ? (int) $hyvaCustomerId : null,
            'guest' => !$excludeGuestVariation,
            'cold_requests' => !$excludeColdVariation,
            'hot_requests' => !$excludeHotVariation,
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

        $mergedProductIds = array_values(array_unique(array_merge(
            $existing['product_ids'] ?? [],
            $info['product_ids']
        )));
        sort($mergedProductIds);

        $merged = [
            'product_types' => $mergedProductTypes,
            'product_ids' => array_slice($mergedProductIds, 0, self::MAX_SAMPLES_INFO_PRODUCT_IDS),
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

        $this->getFilesystem()->saveVarFile(
            $relativePath,
            $this->formatSamplesInfo($merged)
        );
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
            "product_types: %s\nproduct_ids: %s\nstore_id: %s\nhyva_store_id: %s\ncustomer: %s\ncustomer_id: %s\nhyva_customer_id: %s\nguest: %s\ncold_requests: %s\nhot_requests: %s\n",
            implode(', ', $info['product_types']),
            implode(', ', $info['product_ids']),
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

    /**
     * @param OutputInterface $output
     * @param int $storeId
     * @param string $fullActionName
     * @param array $paths
     * @param int|null $customerId
     * @param bool $excludeColdVariation
     * @param bool $excludeHotVariation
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
        $excludeHotVariation,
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
        $isColdRequestVariations = [true, false];
        if ($excludeColdVariation) {
            $isColdRequestVariations = array_diff(
                $isColdRequestVariations,
                [true]
            );
        }
        if ($excludeHotVariation) {
            $isColdRequestVariations = array_diff(
                $isColdRequestVariations,
                [false]
            );
        }
        foreach ($paths as $requestPath) {
            $separator = false === strpos($requestPath, '?') ? '?' : '&';
            foreach (array_unique($requestCustomerIds) as $requestCustomerId) {
                foreach ($isColdRequestVariations as $isColdRequest) {
                    $sessionId = $this->energeticSessionIdProvider->provide();
                    $requestPathSuffix = UrlRequesterMetadataInterface::COLLECT_CACHE_BYPASS_PARAM
                        . '='
                        . rawurlencode($sessionId);
                    $fullRequestPath = $requestPath . $separator . $requestPathSuffix;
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
                            $this->buildUrl($storeId, $fullRequestPath),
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
                        $fullRequestPath,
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
     * Validate that user-supplied --path values do not reference products
     * that appear on the homepage. If any path maps to a homepage product ID,
     * return an error message; otherwise return null.
     *
     * @param int $storeId
     * @param string[] $paths
     * @param OutputInterface $output
     *
     * @return string|null error message, or null if all paths are acceptable
     */
    private function validatePathsNotOnHomepage($storeId, array $paths, OutputInterface $output)
    {
        $homepageProductIds = $this->getHomepageProductIdsProvider()->provide($storeId);
        if (!$homepageProductIds) {
            return null;
        }

        $output->writeln(
            '<info>Homepage product IDs to validate against: '
            . implode(', ', $homepageProductIds) . '</info>'
        );

        $pathProductIds = $this->getProductsDataByPathsProvider()->provide(
            $storeId,
            $paths,
            'entity_id'
        );
        if (!$pathProductIds) {
            throw new RuntimeException('Failed to get product IDs by paths');
        }

        $forbiddenIds = array_intersect(
            array_map('intval', $pathProductIds),
            array_map('intval', $homepageProductIds)
        );

        if ($forbiddenIds) {
            return sprintf(
                '<error>The following product IDs are present on the homepage '
                . 'and should not be used for sample collection: %s</error>',
                implode(', ', $forbiddenIds)
            );
        }

        return null;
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

    private function writeMetadataTablesInfo()
    {
        $systemConfig = $this->getSystemConfigProvider()->provide();

        $data = $this->getMetadataTablesDataProvider()->provide(
            $systemConfig['table_prefix']
        );

        $yamlDumpArgs = [
            $data,
            90,
            4,
        ];

        // ReflectionUtil is used only during collect
        // pull it from deferred dependencies
        $yamlDumpHasFlagsParam = $this->getReflectionUtil()->methodHasParameter(
            Yaml::class,
            'dump',
            'flags'
        );
        if ($yamlDumpHasFlagsParam) {
            $yamlDumpArgs[] = 128; // Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK
        }

        // phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged
        $yaml = call_user_func_array([Yaml::class, 'dump'], $yamlDumpArgs);
        // phpcs:enable Magento2.Functions.DiscouragedFunction.Discouraged

        $relativePath = sprintf(
            '%s/metadata_tables.yaml',
            CollectMetadataInterface::OUTPUT_DIRECTORY
        );

        $this->getFilesystem()->saveVarFile(
            $relativePath,
            $yaml
        );
    }
}
