<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class CurrentProductProvider
{
    use DeferredAssertTrait;
    use DeferredDependenciesTrait;

    private const ENTITY_TYPE_ID_PRODUCT = 4;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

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
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        Util $energeticUtil
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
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
     * @param int $productId
     *
     * @return array
     */
    public function provide($storeId, $productId)
    {
        if (null === $this->cache) {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
            try {
                $baseData = $this->getBaseData($productId);
                $categoriesPaths = $this->getCategoriesPaths($storeId, $productId);
                $this->cache = [
                    'entity_id' => $productId,
                    'product_type' => $baseData['type_id'],
                    'sku' => $baseData['sku'],
                    'attributes_ids_per_backend' => $this->getAttributesIdsPerBackend(
                        $baseData['attribute_set_id']
                    ),
                    'attribute_option_ids' => $this->getFrontendAttributeOptionIds(
                        $storeId,
                        $productId,
                        $baseData['attribute_set_id']
                    ),
                    'configurable_swatch_option_ids' => $this->getConfigurableSwatchOptionIds(
                        $storeId,
                        $productId
                    ),
                    'manufacturer_attribute_option_id' => $this->getProductAttributeOptionId(
                        0,
                        SystemEntitiesProvider::PRODUCT_ATTRIBUTE_CODE_MANUFACTURER,
                        $productId
                    ),
                    'categories_ids' => array_keys($categoriesPaths),
                    'categories_paths' => $categoriesPaths,
                ];

            } finally {
                $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
            }
        }

        return $this->cache;
    }

    /**
     * @param int $productId
     *
     * @return array
     */
    private function getBaseData($productId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    attribute_set_id,
                    type_id,
                    sku
                FROM {catalog_product_entity_table}
                WHERE entity_id = {entity_id}
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{catalog_product_entity_table}' => $this->resourceConnection->getTableName('catalog_product_entity'),
                '{entity_id}' => $productId,
            ]
        );

        $result = $connection->fetchRow(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );

        return $result;
    }

    /**
     * @param int $attributeSetId
     *
     * @return array
     */
    private function getAttributesIdsPerBackend($attributeSetId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    ea.backend_type,
                    GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids
                FROM {eav_entity_attribute_table} AS eea
                JOIN {eav_attribute_table} AS ea
                    ON ea.attribute_id = eea.attribute_id
                WHERE eea.attribute_set_id = {attribute_set_id}
                    AND ea.entity_type_id = {entity_type_id_product}
                    AND ea.backend_type <> 'static'
                GROUP BY ea.backend_type
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{eav_entity_attribute_table}' => $this->resourceConnection->getTableName('eav_entity_attribute'),
                '{eav_attribute_table}' => $this->resourceConnection->getTableName('eav_attribute'),
                '{attribute_set_id}' => $attributeSetId,
                '{entity_type_id_product}' => self::ENTITY_TYPE_ID_PRODUCT,
            ]
        );
        $data = $connection->fetchAll(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );
        $result = [];
        foreach ($data as $row) {
            $result[$row['backend_type']] = array_filter(
                explode(',', $row['attribute_ids'])
            );
        }

        return $result;
    }

    /**
     * @param int $storeId
     * @param int $productId
     * @param int $attributeSetId
     *
     * @return array
     */
    private function getFrontendAttributeOptionIds($storeId, $productId, $attributeSetId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    ea.attribute_id,
                    values_by_attribute.value
                FROM {eav_entity_attribute_table} AS eea
                JOIN {eav_attribute_table} AS ea
                    ON ea.attribute_id = eea.attribute_id
                JOIN {catalog_eav_attribute_table} AS cea
                    ON cea.attribute_id = ea.attribute_id
                LEFT JOIN (
                    SELECT
                        attribute_id,
                        COALESCE(
                            MAX(CASE WHEN store_id = {store_id} THEN value END),
                            MAX(CASE WHEN store_id = 0 THEN value END)
                        ) AS value
                    FROM {catalog_product_entity_int_table}
                    WHERE entity_id = {entity_id}
                        AND store_id IN (0, {store_id})
                    GROUP BY attribute_id
                    UNION ALL
                    SELECT
                        attribute_id,
                        COALESCE(
                            MAX(CASE WHEN store_id = {store_id} THEN value END),
                            MAX(CASE WHEN store_id = 0 THEN value END)
                        ) AS value
                    FROM {catalog_product_entity_text_table}
                    WHERE entity_id = {entity_id}
                        AND store_id IN (0, {store_id})
                    GROUP BY attribute_id
                    UNION ALL
                    SELECT
                        attribute_id,
                        COALESCE(
                            MAX(CASE WHEN store_id = {store_id} THEN value END),
                            MAX(CASE WHEN store_id = 0 THEN value END)
                        ) AS value
                    FROM {catalog_product_entity_varchar_table}
                    WHERE entity_id = {entity_id}
                        AND store_id IN (0, {store_id})
                    GROUP BY attribute_id
                ) AS values_by_attribute
                    ON values_by_attribute.attribute_id = ea.attribute_id
                WHERE eea.attribute_set_id = {attribute_set_id}
                    AND ea.entity_type_id = {entity_type_id_product}
                    AND cea.is_visible_on_front = 1
                    AND ea.frontend_input IN ('select', 'multiselect')
                ORDER BY ea.attribute_id
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{eav_entity_attribute_table}' => $this->resourceConnection->getTableName('eav_entity_attribute'),
                '{eav_attribute_table}' => $this->resourceConnection->getTableName('eav_attribute'),
                '{catalog_eav_attribute_table}' => $this->resourceConnection->getTableName('catalog_eav_attribute'),
                '{catalog_product_entity_int_table}' => $this->resourceConnection->getTableName('catalog_product_entity_int'),
                '{catalog_product_entity_text_table}' => $this->resourceConnection->getTableName('catalog_product_entity_text'),
                '{catalog_product_entity_varchar_table}' => $this->resourceConnection->getTableName('catalog_product_entity_varchar'),
                '{store_id}' => $storeId,
                '{entity_id}' => $productId,
                '{attribute_set_id}' => $attributeSetId,
                '{entity_type_id_product}' => self::ENTITY_TYPE_ID_PRODUCT,
            ]
        );

        $data = $connection->fetchAll(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );

        $result = [];
        foreach ($data as $row) {
            $value = (string) ($row['value'] ?? '');
            $optionIds = '' === $value
                ? ['']
                : array_filter(explode(',', $value), 'strlen');
            $result[(string) $row['attribute_id']] = $optionIds;
        }

        return $result;
    }

    /**
     * @param int $storeId
     * @param int $productId
     *
     * @return array
     */
    private function getConfigurableSwatchOptionIds($storeId, $productId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    COALESCE(store_value.value, default_value.value) AS option_id
                FROM {catalog_product_super_attribute_table} AS super_attribute
                INNER JOIN {catalog_product_super_link_table} AS product_link
                    ON product_link.parent_id = super_attribute.product_id
                LEFT JOIN {catalog_product_entity_int_table} AS default_value
                    ON default_value.entity_id = product_link.product_id
                    AND default_value.attribute_id = super_attribute.attribute_id
                    AND default_value.store_id = 0
                LEFT JOIN {catalog_product_entity_int_table} AS store_value
                    ON store_value.entity_id = product_link.product_id
                    AND store_value.attribute_id = super_attribute.attribute_id
                    AND store_value.store_id = {store_id}
                WHERE super_attribute.product_id = {product_id}
                    AND COALESCE(store_value.value, default_value.value) IS NOT NULL
                ORDER BY
                    product_link.product_id ASC,
                    super_attribute.position ASC,
                    super_attribute.product_super_attribute_id ASC
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{catalog_product_super_attribute_table}' => $this->resourceConnection->getTableName(
                    'catalog_product_super_attribute'
                ),
                '{catalog_product_super_link_table}' => $this->resourceConnection->getTableName(
                    'catalog_product_super_link'
                ),
                '{catalog_product_entity_int_table}' => $this->resourceConnection->getTableName(
                    'catalog_product_entity_int'
                ),
                '{store_id}' => (int) $storeId,
                '{product_id}' => (int) $productId,
            ]
        );

        $data = $connection->fetchAll(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );

        $result = [];
        $seen = [];
        foreach ($data as $row) {
            $optionId = (string) ($row['option_id'] ?? '');
            if ('' === $optionId || isset($seen[$optionId])) {
                continue;
            }
            $seen[$optionId] = true;
            $result[] = $optionId;
        }

        return $result;
    }

    /**
     * @param int $storeId
     * @param string $attributeCode
     * @param int $productId
     *
     * @return int
     */
    private function getProductAttributeOptionId(
        $storeId,
        $attributeCode,
        $productId
    ) {
        $connection = $this->resourceConnection->getConnection();

        // SystemEntitiesProvider is used only during logging or collect
        // pull it from deferred dependencies
        $systemEntities = $this->getSystemEntitiesProvider()->provide($storeId);
        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT value
                FROM {catalog_product_entity_int_table}
                WHERE store_id = {store_id}
                    AND attribute_id = {attribute_id}
                    AND entity_id = {entity_id}
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{catalog_product_entity_int_table}' => $this->resourceConnection->getTableName('catalog_product_entity_int'),
                '{store_id}' => $storeId,
                '{attribute_id}' => $systemEntities['attributes']['product'][$attributeCode],
                '{entity_id}' => $productId,
            ]
        );

        return (int) $connection->fetchOne(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );
    }

    /**
     * @param int $storeId
     * @param int $productId
     *
     * @return array
     */
    private function getCategoriesPaths($storeId, $productId)
    {
        $connection = $this->resourceConnection->getConnection();

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT GROUP_CONCAT(category_id SEPARATOR ',') AS category_ids
                FROM {catalog_category_product_table}
                WHERE product_id = {product_id}
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{catalog_category_product_table}' => $this->resourceConnection->getTableName('catalog_category_product'),
                '{product_id}' => $productId,
            ]
        );

        $categoryIds = array_filter(
            explode(
                ',',
                $connection->fetchOne(
                    $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
                )
            )
        );

        $sql = strtr(
            // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
            <<<SQL
                SELECT
                    entity_id,
                    path
                FROM {catalog_category_entity_table}
                WHERE entity_id IN (?)
SQL
            // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
            ,
            [
                '{catalog_category_entity_table}' => $this->resourceConnection->getTableName('catalog_category_entity'),
            ]
        );
        $sql = $connection->quoteInto(
            $sql,
            $categoryIds
        );
        $data = $connection->fetchAssoc(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );

        // SystemEntitiesProvider is used only during logging or collect
        // pull it from deferred dependencies
        $systemEntities = $this->getSystemEntitiesProvider()->provide($storeId);
        $rootCategoryId = $systemEntities['root_category_id'];

        $result = [];
        foreach ($data as $categoryId => $row) {
            $path = $row['path'];

            $paths = explode('/', $path);

            // remove from the front up to the root category (including)
            while (reset($paths) != $rootCategoryId) {
                array_shift($paths);
            }
            array_shift($paths);

            $result[$categoryId] = $paths;
        }

        return $result;
    }
}
