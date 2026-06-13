<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use Magento\Catalog\Api\Data\ProductInterface;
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
    private const OPTION_EXCLUDE_COLD_VARIATION = 'exclude-cold-variation';
    private const OPTION_EXCLUDE_GUEST_VARIATION = 'exclude-guest-variation';
    private const OPTION_EXCLUDE_CUSTOMER_VARIATION = 'exclude-customer-variation';
    private const OPTION_PRODUCT_TYPE = 'product-type';
    private const OPTION_AUTO = 'auto';
    private const PRODUCT_LINK_TYPE_RELATED = 1;
    private const PRODUCT_LINK_TYPE_UPSELL = 4;
    private const PRODUCT_LINK_TYPE_CROSSSELL = 5;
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
            'Store ID, e.g. 2',
            1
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
            'Clear only samples for given product type, e.g. configurable'
        );
        $this->addOption(
            self::OPTION_AUTO,
            null,
            InputOption::VALUE_NONE,
            'Automatically choose rich product paths for selected product type(s)'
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
        $hyvaStoreId = $input->getOption(self::OPTION_HYVA_STORE_ID);
        if (null !== $hyvaStoreId) {
            $hyvaStoreId = (int) $hyvaStoreId;
        }
        $paths = $input->getOption(self::OPTION_PATH);
        $customerId = $input->getOption(self::OPTION_CUSTOMER_ID);
        if (null !== $customerId) {
            $customerId = (int) $customerId;
        }
        $excludeColdVariation = $input->getOption(self::OPTION_EXCLUDE_COLD_VARIATION);
        $excludeGuestVariation = $input->getOption(self::OPTION_EXCLUDE_GUEST_VARIATION);
        $excludeCustomerVariation = $input->getOption(self::OPTION_EXCLUDE_CUSTOMER_VARIATION);
        $productType = $input->getOption(self::OPTION_PRODUCT_TYPE);
        $auto = (bool) $input->getOption(self::OPTION_AUTO);

        if ($productType
            && !in_array($productType, CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES, true)
        ) {
            $output->writeln('<error>Unsupported product type: ' . $productType . '</error>');
            return 1;
        }

        if ($auto && $paths) {
            $output->writeln('<error>Options --auto and --path cannot be used together</error>');
            return 1;
        }

        if (!$auto && !$paths) {
            $output->writeln('<error>At least one --path is required when --auto is not used</error>');
            return 1;
        }

        if ($excludeGuestVariation
            && null === $customerId
        ) {
            $output->writeln('<error>Guest variation cannot be excluded without customer ID</error>');
            return 1;
        }

        if ($excludeGuestVariation
            && $excludeCustomerVariation
        ) {
            $output->writeln('<error>Guest and customer variations cannot be excluded at the same time</error>');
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

        if (null !== $customerId && !$this->validateCustomerForStore($customerId, $storeId, $output)) {
            return 1;
        }
        if (null !== $customerId
            && null !== $hyvaStoreId
            && !$this->validateCustomerForStore($customerId, $hyvaStoreId, $output)
        ) {
            return 1;
        }

        if ($auto) {
            $paths = $this->getAutoPaths($storeId, $productType, $output);
            if (!$paths) {
                $output->writeln('<error>No auto product paths found</error>');
                return 1;
            }

            $this->warnIfStoreHasNoProductRatings($storeId, $output);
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
        // Filesystem is used only during logging or collect
        // pull it from deferred dependencies
        $this->getFilesystem()->clearOrCreateVarDirectory($outputDirectory);
        if ($this->shouldPrepareHyvaOutputDirectory($storeId, $hyvaStoreId)) {
            $this->getFilesystem()->clearOrCreateVarDirectory($hyvaOutputDirectory);
        }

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

        if (null !== $hyvaStoreId) {
            $hyvaResult = $this->handleVariations(
                $output,
                $hyvaStoreId,
                $fullActionName,
                $paths,
                $customerId,
                $excludeColdVariation,
                $excludeGuestVariation,
                $excludeCustomerVariation
            );
            if (0 !== $hyvaResult) {
                $result = $hyvaResult;
            }
        }

        return $result;
    }

    /**
     * @param int $storeId
     * @param int|null $hyvaStoreId
     *
     * @return bool
     */
    private function shouldPrepareHyvaOutputDirectory($storeId, $hyvaStoreId)
    {
        if ($this->getIsHyvaProvider()->provide($storeId)) {
            return true;
        }

        return null !== $hyvaStoreId
            && $this->getIsHyvaProvider()->provide($hyvaStoreId);
    }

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
     * @param OutputInterface $output
     *
     * @return bool
     */
    private function validateCustomerForStore($customerId, $storeId, OutputInterface $output)
    {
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
                    . 'Use a customer from the same website, change --store-id, or omit --customer-id.</error>',
                    $customerId,
                    $customerWebsiteId,
                    $storeId,
                    $storeWebsiteId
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
     *
     * @return array
     */
    private function getAutoPaths($storeId, $productType, OutputInterface $output)
    {
        // TODO: when --hyva-store-id is used with --auto, consider selecting paths per store,
        // because URL rewrites, visibility, reviews and theme-specific blocks may differ.
        $result = [];
        $productTypes = $productType
            ? [$productType]
            : CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES;

        foreach ($productTypes as $oneProductType) {
            $product = $this->findAutoProduct($storeId, $oneProductType);
            if (!$product) {
                $output->writeln(
                    '<comment>No auto product found for type: ' . $oneProductType . '</comment>'
                );
                continue;
            }

            $path = '/' . ltrim($product['request_path'], '/');
            $result[] = $path;
            $output->writeln(
                sprintf(
                    '<info>Auto selected %s product: #%d %s '
                    . '(reviews=%d, rating_votes=%d, related=%d, upsell=%d, crosssell=%d)</info>',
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

        return $result;
    }

    /**
     * @param int $storeId
     * @param string $productType
     *
     * @return array|null
     */
    private function findAutoProduct($storeId, $productType)
    {
        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
        $productIdentifierField = $metadata->getIdentifierField();
        $productIdentifierExpression = 'e.' . $productIdentifierField;

        $linkCountsSelect = $connection->select()
            ->from(
                $this->resourceConnection->getTableName('catalog_product_link'),
                [
                    'product_id',
                    'related_count' => new Zend_Db_Expr(
                        'SUM(CASE WHEN link_type_id = :related_link_type THEN 1 ELSE 0 END)'
                    ),
                    'upsell_count' => new Zend_Db_Expr(
                        'SUM(CASE WHEN link_type_id = :upsell_link_type THEN 1 ELSE 0 END)'
                    ),
                    'crosssell_count' => new Zend_Db_Expr(
                        'SUM(CASE WHEN link_type_id = :crosssell_link_type THEN 1 ELSE 0 END)'
                    ),
                ]
            )
            ->group('product_id');

        $reviewCountsSelect = $connection->select()
            ->from(
                ['review' => $this->resourceConnection->getTableName('review')],
                [
                    'product_id' => 'review.entity_pk_value',
                    'approved_review_count' => new Zend_Db_Expr('COUNT(DISTINCT review.review_id)'),
                    'rating_vote_count' => new Zend_Db_Expr('COUNT(DISTINCT rating_option_vote.vote_id)'),
                ]
            )
            ->join(
                ['review_status' => $this->resourceConnection->getTableName('review_status')],
                'review.status_id = review_status.status_id'
                . ' AND review_status.status_code = :approved_status_code',
                []
            )
            ->join(
                ['review_store' => $this->resourceConnection->getTableName('review_store')],
                'review.review_id = review_store.review_id'
                . ' AND review_store.store_id = :review_store_id',
                []
            )
            ->joinLeft(
                ['rating_option_vote' => $this->resourceConnection->getTableName('rating_option_vote')],
                'review.review_id = rating_option_vote.review_id'
                . ' AND review.entity_pk_value = rating_option_vote.entity_pk_value',
                []
            )
            ->group('review.entity_pk_value');

        $reviewDataScoreExpression = <<<'SQL'
CASE
    WHEN COALESCE(review_counts.approved_review_count, 0) > 0
        AND COALESCE(review_counts.rating_vote_count, 0) > 0 THEN 2
    WHEN COALESCE(review_counts.approved_review_count, 0) > 0 THEN 1
    ELSE 0
END
SQL;
        $autoScoreExpression = sprintf(
            'COALESCE(review_counts.approved_review_count, 0) * 10000000'
            . ' + COALESCE(review_counts.rating_vote_count, 0) * 1000000'
            . ' + COALESCE(link_counts.related_count, 0) * 100000'
            . ' + COALESCE(link_counts.upsell_count, 0) * 10000'
            . ' + COALESCE(link_counts.crosssell_count, 0) * 1000'
            . ' + %s',
            $productIdentifierExpression
        );

        $select = $connection->select()
            ->from(
                ['e' => $metadata->getEntityTable()],
                [
                    'entity_id' => $productIdentifierExpression,
                    'type_id' => 'e.' . ProductInterface::TYPE_ID,
                ]
            )
            ->join(
                ['ur' => $this->resourceConnection->getTableName('url_rewrite')],
                sprintf(
                    'ur.entity_id = %s'
                    . ' AND ur.entity_type = :url_rewrite_entity_type'
                    . ' AND ur.store_id = :store_id'
                    . ' AND ur.redirect_type = :redirect_type',
                    $productIdentifierExpression
                ),
                ['request_path' => 'ur.request_path']
            )
            ->joinLeft(
                ['link_counts' => $linkCountsSelect],
                sprintf('link_counts.product_id = %s', $productIdentifierExpression),
                [
                    'related_count' => new Zend_Db_Expr('COALESCE(link_counts.related_count, 0)'),
                    'upsell_count' => new Zend_Db_Expr('COALESCE(link_counts.upsell_count, 0)'),
                    'crosssell_count' => new Zend_Db_Expr('COALESCE(link_counts.crosssell_count, 0)'),
                ]
            )
            ->joinLeft(
                ['review_counts' => $reviewCountsSelect],
                sprintf('review_counts.product_id = %s', $productIdentifierExpression),
                [
                    'approved_review_count' => new Zend_Db_Expr(
                        'COALESCE(review_counts.approved_review_count, 0)'
                    ),
                    'rating_vote_count' => new Zend_Db_Expr(
                        'COALESCE(review_counts.rating_vote_count, 0)'
                    ),
                    'review_data_score' => new Zend_Db_Expr($reviewDataScoreExpression),
                    'auto_score' => new Zend_Db_Expr($autoScoreExpression),
                ]
            )
            ->where('e.' . ProductInterface::TYPE_ID . ' = :product_type')
            ->where('ur.request_path IS NOT NULL')
            ->where('ur.request_path <> :empty_request_path')
            ->order(
                [
                    'review_data_score DESC',
                    'auto_score DESC',
                    $productIdentifierExpression . ' DESC',
                    new Zend_Db_Expr('CHAR_LENGTH(ur.request_path) ASC'),
                ]
            )
            ->limit(1);

        $row = $connection->fetchRow(
            (string) $select,
            [
                ':store_id' => (int) $storeId,
                ':review_store_id' => (int) $storeId,
                ':product_type' => $productType,
                ':url_rewrite_entity_type' => 'product',
                ':redirect_type' => 0,
                ':empty_request_path' => '',
                ':approved_status_code' => 'Approved',
                ':related_link_type' => self::PRODUCT_LINK_TYPE_RELATED,
                ':upsell_link_type' => self::PRODUCT_LINK_TYPE_UPSELL,
                ':crosssell_link_type' => self::PRODUCT_LINK_TYPE_CROSSSELL,
            ]
        );

        return $row ?: null;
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
