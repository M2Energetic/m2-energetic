<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Console\Command;

use Magento\Customer\Model\Config\Share as CustomerConfigShare;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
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

    public function __construct(
        StoreManagerInterface $storeManager,
        ScopeConfigInterface $scopeConfig,
        EnergeticRegistry $energeticRegistry,
        EnergeticConfigProvider $energeticConfigProvider,
        ResourceConnection $resourceConnection,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->storeManager = $storeManager;
        $this->scopeConfig = $scopeConfig;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->resourceConnection = $resourceConnection;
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
        if ($productType) {
            $outputDirectory .= '/' . $productType;
        }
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
            $excludeGuestVariation,
            $excludeCustomerVariation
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
     * @param bool $excludeCustomerVariation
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
                    }
                    $output->writeln('');
                }
            }
        }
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
        $customerEntityTable = $this->resourceConnection->getTableName('customer_entity');

        $row = $connection->fetchRow(
            'SELECT entity_id, website_id FROM ' . $customerEntityTable . ' WHERE entity_id = :customer_id',
            [
                'customer_id' => $customerId,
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

        $catalogProductEntityTable = $this->resourceConnection->getTableName('catalog_product_entity');
        $catalogProductLinkTable = $this->resourceConnection->getTableName('catalog_product_link');
        $ratingOptionVoteTable = $this->resourceConnection->getTableName('rating_option_vote');
        $reviewTable = $this->resourceConnection->getTableName('review');
        $reviewStatusTable = $this->resourceConnection->getTableName('review_status');
        $reviewStoreTable = $this->resourceConnection->getTableName('review_store');
        $urlRewriteTable = $this->resourceConnection->getTableName('url_rewrite');

        $sql = strtr(
            <<<SQL
SELECT
    e.entity_id,
    e.type_id,
    ur.request_path,
    COALESCE(link_counts.related_count, 0) AS related_count,
    COALESCE(link_counts.upsell_count, 0) AS upsell_count,
    COALESCE(link_counts.crosssell_count, 0) AS crosssell_count,
    COALESCE(review_counts.approved_review_count, 0) AS approved_review_count,
    COALESCE(review_counts.rating_vote_count, 0) AS rating_vote_count,
    CASE
        WHEN COALESCE(review_counts.approved_review_count, 0) > 0
            AND COALESCE(review_counts.rating_vote_count, 0) > 0 THEN 2
        WHEN COALESCE(review_counts.approved_review_count, 0) > 0 THEN 1
        ELSE 0
    END AS review_data_score,
    (
        COALESCE(review_counts.approved_review_count, 0) * 10000000
        + COALESCE(review_counts.rating_vote_count, 0) * 1000000
        + COALESCE(link_counts.related_count, 0) * 100000
        + COALESCE(link_counts.upsell_count, 0) * 10000
        + COALESCE(link_counts.crosssell_count, 0) * 1000
        + e.entity_id
    ) AS auto_score
FROM {catalog_product_entity_table} AS e
INNER JOIN {url_rewrite_table} AS ur
    ON ur.entity_id = e.entity_id
    AND ur.entity_type = 'product'
    AND ur.store_id = :store_id
    AND ur.redirect_type = 0
LEFT JOIN (
    SELECT
        product_id,
        SUM(CASE WHEN link_type_id = {related_link_type} THEN 1 ELSE 0 END) AS related_count,
        SUM(CASE WHEN link_type_id = {upsell_link_type} THEN 1 ELSE 0 END) AS upsell_count,
        SUM(CASE WHEN link_type_id = {crosssell_link_type} THEN 1 ELSE 0 END) AS crosssell_count
    FROM {catalog_product_link_table}
    GROUP BY product_id
) AS link_counts ON link_counts.product_id = e.entity_id
LEFT JOIN (
    SELECT
        review.entity_pk_value AS product_id,
        COUNT(DISTINCT review.review_id) AS approved_review_count,
        COUNT(DISTINCT rating_option_vote.vote_id) AS rating_vote_count
    FROM {review_table} AS review
    INNER JOIN {review_status_table} AS review_status
        ON review.status_id = review_status.status_id
        AND review_status.status_code = 'Approved'
    INNER JOIN {review_store_table} AS review_store
        ON review.review_id = review_store.review_id
        AND review_store.store_id = :review_store_id
    LEFT JOIN {rating_option_vote_table} AS rating_option_vote
        ON review.review_id = rating_option_vote.review_id
        AND review.entity_pk_value = rating_option_vote.entity_pk_value
    GROUP BY review.entity_pk_value
) AS review_counts ON review_counts.product_id = e.entity_id
WHERE e.type_id = :product_type
    AND ur.request_path IS NOT NULL
    AND ur.request_path <> ''
ORDER BY review_data_score DESC, auto_score DESC, e.entity_id DESC, CHAR_LENGTH(ur.request_path) ASC
LIMIT 1
SQL
            ,
            [
                '{catalog_product_entity_table}' => $catalogProductEntityTable,
                '{catalog_product_link_table}' => $catalogProductLinkTable,
                '{rating_option_vote_table}' => $ratingOptionVoteTable,
                '{review_table}' => $reviewTable,
                '{review_status_table}' => $reviewStatusTable,
                '{review_store_table}' => $reviewStoreTable,
                '{url_rewrite_table}' => $urlRewriteTable,
                '{related_link_type}' => self::PRODUCT_LINK_TYPE_RELATED,
                '{upsell_link_type}' => self::PRODUCT_LINK_TYPE_UPSELL,
                '{crosssell_link_type}' => self::PRODUCT_LINK_TYPE_CROSSSELL,
            ]
        );

        $row = $connection->fetchRow(
            $sql,
            [
                'store_id' => $storeId,
                'review_store_id' => $storeId,
                'product_type' => $productType,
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

        $ratingTable = $this->resourceConnection->getTableName('rating');
        $ratingEntityTable = $this->resourceConnection->getTableName('rating_entity');
        $ratingStoreTable = $this->resourceConnection->getTableName('rating_store');

        $sql = strtr(
            <<<SQL
SELECT COUNT(*)
FROM {rating_table} AS main_table
INNER JOIN {rating_entity_table} AS rating_entity
    ON main_table.entity_id = rating_entity.entity_id
INNER JOIN {rating_store_table} AS rating_store
    ON main_table.rating_id = rating_store.rating_id
WHERE rating_store.store_id = :store_id
    AND main_table.is_active = 1
    AND rating_entity.entity_code = 'product'
SQL
            ,
            [
                '{rating_table}' => $ratingTable,
                '{rating_entity_table}' => $ratingEntityTable,
                '{rating_store_table}' => $ratingStoreTable,
            ]
        );

        if ((int) $connection->fetchOne($sql, ['store_id' => $storeId]) === 0) {
            $output->writeln(
                '<comment>Selected store has no active product ratings; '
                . 'review rating option queries may be absent from samples.</comment>'
            );
        }
    }
}
