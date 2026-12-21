<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\StoreManagerInterface;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Model\Util\Sql as SqlUtil;
use Zend_Db_Expr;

class SystemEntitiesProvider
{
    use DeferredAssertTrait;

    private const ENTITY_TYPE_ID_CATEGORY = 3;
    private const ENTITY_TYPE_ID_PRODUCT = 4;
    public const PRODUCT_ATTRIBUTE_CODE_MANUFACTURER = 'manufacturer';
    private const PRODUCT_ATTRIBUTE_CODE_PRICE = 'price';
    private const PRODUCT_ATTRIBUTE_CODE_SPECIAL_PRICE = 'special_price';
    private const PRODUCT_ATTRIBUTE_CODE_SPECIAL_FROM_DATE = 'special_from_date';
    private const PRODUCT_ATTRIBUTE_CODE_SPECIAL_TO_DATE = 'special_to_date';
    private const PRODUCT_ATTRIBUTE_CODES = [
        'sku',
        'status',
        'visibility',
        self::PRODUCT_ATTRIBUTE_CODE_MANUFACTURER,
        'media_gallery',
        self::PRODUCT_ATTRIBUTE_CODE_PRICE,
        self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_PRICE,
        self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_FROM_DATE,
        self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_TO_DATE,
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
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var SqlUtil
     */
    private $energeticSqlUtil;

    /**
     * @var array|null
     */
    private $cache = null;

    public function __construct(
        ResourceConnection $resourceConnection,
        StoreManagerInterface $storeManager,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        SqlUtil $energeticSqlUtil
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->storeManager = $storeManager;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->energeticSqlUtil = $energeticSqlUtil;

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

                $entityTypesBind = [
                    ':entity_type_id_category' => self::ENTITY_TYPE_ID_CATEGORY,
                    ':entity_type_id_product' => self::ENTITY_TYPE_ID_PRODUCT,
                ];
                $attributeCodesBind = [];
                foreach (
                    array_merge(self::CATEGORY_ATTRIBUTE_CODES, self::PRODUCT_ATTRIBUTE_CODES)
                    as $index => $attributeCode
                ) {
                    $attributeCodesBind[':attribute_code_' . $index] = $attributeCode;
                }

                $select = $connection->select()
                    ->from(
                        $this->resourceConnection->getTableName('eav_attribute'),
                        [
                            'entity_type_id',
                            'attribute_code',
                            'attribute_id',
                        ]
                    )
                    ->where(
                        'entity_type_id IN (' . implode(', ', array_keys($entityTypesBind)) . ')'
                    )
                    ->where(
                        'attribute_code IN (' . implode(', ', array_keys($attributeCodesBind)) . ')'
                    );

                $data = $connection->fetchAll(
                    $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'SystemEntitiesProvider'),
                    array_merge($entityTypesBind, $attributeCodesBind)
                );

                $productData = [];
                $categoryData = [];
                $priceAndSpecialPriceAttributesIds = [];
                $specialFromDateAndSpecialToDateAttributesIds = [];
                foreach ($data as $row) {
                    $entityTypeId = (int) $row['entity_type_id'];
                    $attributeCode = $row['attribute_code'];
                    $attributeId = (int) $row['attribute_id'];

                    if ($entityTypeId === self::ENTITY_TYPE_ID_CATEGORY) {
                        $categoryData[$attributeCode] = $attributeId;
                    } elseif ($entityTypeId === self::ENTITY_TYPE_ID_PRODUCT) {
                        $productData[$attributeCode] = $attributeId;
                        if (in_array(
                            $attributeCode,
                            [
                                self::PRODUCT_ATTRIBUTE_CODE_PRICE,
                                self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_PRICE,
                            ]
                        )) {
                            $priceAndSpecialPriceAttributesIds[] = $attributeId;
                        }
                        if (in_array(
                            $attributeCode,
                            [
                                self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_FROM_DATE,
                                self::PRODUCT_ATTRIBUTE_CODE_SPECIAL_TO_DATE,
                            ]
                        )) {
                            $specialFromDateAndSpecialToDateAttributesIds[] = $attributeId;
                        }
                    }
                }

                $cacheData = [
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
                        'price_and_special_price_attributes_ids'
                        => $priceAndSpecialPriceAttributesIds,
                        'special_from_date_and_special_to_date_attributes_ids'
                        => $specialFromDateAndSpecialToDateAttributesIds,
                    ],
                    'root_category_id' => $this->getStoreRootCategoryID($storeId),
                ];

                $this->cache = array_merge(
                    $cacheData,
                    $this->getCurrencyData($storeId)
                );

            } finally {
                $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
            }
        }

        return $this->cache;
    }

    public function _resetState(): void
    {
        $this->cache = null;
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

        $select = $connection->select()
            ->from(
                ['ea' => $this->resourceConnection->getTableName('eav_attribute')],
                [
                    'backend_type' => 'ea.backend_type',
                    'attribute_ids' => new Zend_Db_Expr(
                        "GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',')"
                    ),
                ]
            )
            ->join(
                ['cea' => $this->resourceConnection->getTableName('catalog_eav_attribute')],
                'cea.attribute_id = ea.attribute_id',
                []
            )
            ->where('ea.entity_type_id = :entity_type_id_product')
            ->where('cea.used_in_product_listing = :used_in_product_listing')
            ->where('ea.backend_type <> :static_backend_type')
            ->group('ea.backend_type');

        $bind = [
            ':entity_type_id_product' => self::ENTITY_TYPE_ID_PRODUCT,
            ':used_in_product_listing' => 1,
            ':static_backend_type' => 'static',
        ];

        if ($excludeAttributeCode) {
            $select->where('ea.attribute_code <> :exclude_attribute_code');
            $bind[':exclude_attribute_code'] = $excludeAttributeCode;
        }

        $data = $connection->fetchAll(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'SystemEntitiesProvider'),
            $bind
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

        $select = $connection->select()
            ->from(
                ['s' => $this->resourceConnection->getTableName('store')],
                []
            )
            ->join(
                ['sg' => $this->resourceConnection->getTableName('store_group')],
                'sg.group_id = s.group_id',
                ['root_category_id' => 'sg.root_category_id']
            )
            ->where('s.store_id = :store_id');

        return (int) $connection->fetchOne(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'SystemEntitiesProvider'),
            [
                ':store_id' => (int) $storeId,
            ]
        );
    }

    /**
     * @param int $storeId
     *
     * @return array
     */
    private function getCurrencyData($storeId)
    {
        $store = $this->storeManager->getStore($storeId);

        $baseCurrency = $store->getBaseCurrency();
        if ($baseCurrency instanceof Currency) {
            $baseCurrency = $baseCurrency->getCode();
        }
        $availableCurrencyCodes = $store->getAvailableCurrencyCodes(true);

        return [
            'base_currency' => $baseCurrency,
            'available_currency_codes' => $availableCurrencyCodes,
        ];
    }
}
