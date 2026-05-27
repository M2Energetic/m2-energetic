<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;

class SystemEntitiesProvider
{
    use DeferredAssertTrait;

    private const ENTITY_TYPE_ID_CATEGORY = 3;
    private const ENTITY_TYPE_ID_PRODUCT = 4;
    public const PRODUCT_ATTRIBUTE_CODE_MANUFACTURER = 'manufacturer';
    private const PRODUCT_ATTRIBUTE_CODE_PRICE = 'price';
    private const PRODUCT_ATTRIBUTE_CODES = [
        'status',
        'visibility',
        self::PRODUCT_ATTRIBUTE_CODE_MANUFACTURER,
        'media_gallery',
    ];
    private const CATEGORY_ATTRIBUTE_CODES = [
        'is_active',
    ];
    private const BACKEND_TYPE_DECIMAL = 'decimal';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Util
     */
    private $energeticUtil;

    /**
     * @var array|null
     */
    private $cache = null;

    public function __construct(
        ResourceConnection $resourceConnection,
        Registry $registry,
        ConfigProvider $configProvider,
        Util $energeticUtil
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
        $this->energeticUtil = $energeticUtil;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isLogging() || $this->isCollect(),
            'Should only be used when logging or collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     *
     * @return array
     */
    public function provide($storeId)
    {
        if (null === $this->cache) {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
            try {
                $connection = $this->resourceConnection->getConnection();

                $sql = strtr(
                    // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
                    <<<SQL
                        SELECT
                            entity_type_id,
                            attribute_code,
                            attribute_id
                        FROM {eav_attribute_table}
                        WHERE entity_type_id IN ({entity_type_ids}) AND attribute_code IN (?)
SQL
                    // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
                    ,
                    [
                        '{entity_type_ids}' => implode(
                            ', ',
                            [self::ENTITY_TYPE_ID_CATEGORY, self::ENTITY_TYPE_ID_PRODUCT]
                        ),
                        '{eav_attribute_table}' => $connection->getTableName('eav_attribute'),
                    ]
                );
                $sql = $connection->quoteInto(
                    $sql,
                    array_merge(
                        self::CATEGORY_ATTRIBUTE_CODES,
                        self::PRODUCT_ATTRIBUTE_CODES
                    )
                );
                $data = $connection->fetchAll(
                    $this->energeticUtil->normalizeEnergeticSql($sql, 'SystemEntitiesProvider')
                );

                $productData = [];
                $categoryData = [];
                foreach ($data as $row) {
                    $entityTypeId = (int) $row['entity_type_id'];
                    $attributeCode = $row['attribute_code'];
                    $attributeId = (int) $row['attribute_id'];

                    if ($entityTypeId === self::ENTITY_TYPE_ID_CATEGORY) {
                        $categoryData[$attributeCode] = $attributeId;
                    } elseif ($entityTypeId === self::ENTITY_TYPE_ID_PRODUCT) {
                        $productData[$attributeCode] = $attributeId;
                    }
                }

                $this->cache = [
                    'attributes' => [
                        'product' => $productData,
                        'category' => $categoryData,
                        'used_in_product_listing_attributes_ids_per_backend'
                        => $this->getUsedInProductListingAttributesIdsPerBackend(),
                        // add entry with excluded price attribute, as per line
                        // "removeAttributeToSelect('price')"
                        // in \Magento\Catalog\Model\ResourceModel\Product\Collection::_productLimitationPrice()
                        'used_in_product_listing_decimal_attributes_without_price_ids'
                        => $this->getUsedInProductListingAttributesIdsPerBackend(
                            self::BACKEND_TYPE_DECIMAL,
                            self::PRODUCT_ATTRIBUTE_CODE_PRICE
                        ),
                    ],
                    'root_category_id' => $this->getStoreRootCategoryID($storeId),
                ];

            } finally {
                $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
            }
        }

        return $this->cache;
    }

    /**
     * @param string $backendType
     * @param string $excludeAttributeCode
     *
     * @return array
     */
    private function getUsedInProductListingAttributesIdsPerBackend(
        $backendType = null,
        $excludeAttributeCode = null
    ) {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    ea.backend_type,
                    GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids
                FROM {eav_attribute_table} AS ea
                JOIN {catalog_eav_attribute_table} AS cea
                    ON cea.attribute_id = ea.attribute_id
                WHERE ea.entity_type_id = {entity_type_id_product}
                AND cea.used_in_product_listing = 1
                AND ea.backend_type <> 'static'
                {exclude_clause}
                GROUP BY ea.backend_type
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{eav_attribute_table}' => $connection->getTableName('eav_attribute'),
                '{catalog_eav_attribute_table}' => $connection->getTableName('catalog_eav_attribute'),
                '{entity_type_id_product}' => self::ENTITY_TYPE_ID_PRODUCT,
                '{exclude_clause}' => $excludeAttributeCode ? "AND ea.attribute_code <> '$excludeAttributeCode'" : '',
            ]
        );
        $data = $connection->fetchAll(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'SystemEntitiesProvider')
        );
        $result = [];
        foreach ($data as $row) {
            $result[$row['backend_type']] = array_filter(
                explode(',', $row['attribute_ids'])
            );
        }

        if ($backendType) {
            return $result[$backendType] ?? [];
        }

        return $result;
    }

    /**
     * @param int $storeId
     *
     * @return int
     */
    private function getStoreRootCategoryID($storeId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT sg.root_category_id
                FROM {store_table} AS s
                JOIN {store_group_table} AS sg
                    ON sg.group_id = s.group_id
                WHERE s.store_id = {store_id}
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{store_table}' => $connection->getTableName('store'),
                '{store_group_table}' => $connection->getTableName('store_group'),
                '{store_id}' => $storeId,
            ]
        );

        return (int) $connection->fetchOne(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'SystemEntitiesProvider')
        );
    }
}
