<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Util;

class CurrentProductProvider
{
    use DeferredAssertTrait;

    private const ENTITY_TYPE_ID_PRODUCT = 4;

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var SystemEntitiesProvider
     */
    private $systemEntitiesProvider;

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
        SystemEntitiesProvider $systemEntitiesProvider,
        Registry $registry,
        ConfigProvider $configProvider,
        Util $energeticUtil
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->systemEntitiesProvider = $systemEntitiesProvider;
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
                        $productId,
                        $baseData['attribute_set_id']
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
                '{catalog_product_entity_table}' => $connection->getTableName('catalog_product_entity'),
                '{entity_id}' => $productId,
            ]
        );
        // TODO: remove
        // $attributeSetId = (int) $connection->fetchOne(
        //     $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        // );

        $result = $connection->fetchRow(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );
        // TODO: remove
        // $result = [];
        // foreach ($data as $row) {
        //     $result[$row['backend_type']] = array_filter(
        //         explode(',', $row['attribute_ids'])
        //     );
        // }

        // return $result;

        return $result;
    }

    /**
     * @param int $productId
     * @param int $attributeSetId
     *
     * @return array
     */
    private function getAttributesIdsPerBackend($productId, $attributeSetId)
    {
        $connection = $this->resourceConnection->getConnection();

        // TODO: remove
//         $sql = strtr(
//             // phpcs:disable Magento2.SQL.RawQuery.FoundRawSql
//             <<<SQL
//                 SELECT attribute_set_id
//                 FROM {catalog_product_entity_table}
//                 WHERE entity_id = {entity_id}
// SQL
//             // phpcs:enable Magento2.SQL.RawQuery.FoundRawSql
//             ,
//             [
//                 '{catalog_product_entity_table}' => $connection->getTableName('catalog_product_entity'),
//                 '{entity_id}' => $productId,
//             ]
//         );
//         $attributeSetId = (int) $connection->fetchOne(
//             $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
//         );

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
                '{eav_entity_attribute_table}' => $connection->getTableName('eav_entity_attribute'),
                '{eav_attribute_table}' => $connection->getTableName('eav_attribute'),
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

        $systemEntities = $this->systemEntitiesProvider->provide();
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
                '{catalog_product_entity_int_table}' => $connection->getTableName('catalog_product_entity_int'),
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
                '{catalog_category_product_table}' => $connection->getTableName('catalog_category_product'),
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
                '{catalog_category_entity_table}' => $connection->getTableName('catalog_category_entity'),
            ]
        );
        $sql = $connection->quoteInto(
            $sql,
            $categoryIds
        );
        $data = $connection->fetchAssoc(
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );

        $rootCategoryId = $this->getStoreRootCategoryId($storeId);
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

    /**
     * @param int $storeId
     *
     * @return int
     */
    private function getStoreRootCategoryId($storeId)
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
            $this->energeticUtil->normalizeEnergeticSql($sql, 'CurrentProductProvider')
        );
    }
}
