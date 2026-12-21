<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Energetic\M2Energetic\Api\RegistryMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Model\Util\Sql as SqlUtil;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;
use Energetic\M2Energetic\Traits\DeferredDependenciesTrait;
use Zend_Db_Expr;
use Zend_Db_Select;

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
     * @var MetadataPool
     */
    private $metadataPool;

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
        MetadataPool $metadataPool,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        SqlUtil $energeticSqlUtil
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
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

    public function _resetState(): void
    {
        $this->cache = null;
    }

    /**
     * @param int $productId
     *
     * @return array
     */
    private function getBaseData($productId)
    {
        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);

        $select = $connection->select()
            ->from(
                $metadata->getEntityTable(),
                [
                    ProductInterface::ATTRIBUTE_SET_ID,
                    ProductInterface::TYPE_ID,
                    ProductInterface::SKU,
                ]
            )
            ->where($metadata->getIdentifierField() . ' = :entity_id');

        $result = $connection->fetchRow(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            [
                ':entity_id' => (int) $productId,
            ]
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

        $select = $connection->select()
            ->from(
                ['eea' => $this->resourceConnection->getTableName('eav_entity_attribute')],
                []
            )
            ->join(
                ['ea' => $this->resourceConnection->getTableName('eav_attribute')],
                'ea.attribute_id = eea.attribute_id',
                [
                    'backend_type' => 'ea.backend_type',
                    'attribute_ids' => new Zend_Db_Expr(
                        "GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',')"
                    ),
                ]
            )
            ->where('eea.attribute_set_id = :attribute_set_id')
            ->where('ea.entity_type_id = :entity_type_id_product')
            ->where('ea.backend_type <> :static_backend_type')
            ->group('ea.backend_type');

        $data = $connection->fetchAll(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            [
                ':attribute_set_id' => (int) $attributeSetId,
                ':entity_type_id_product' => self::ENTITY_TYPE_ID_PRODUCT,
                ':static_backend_type' => 'static',
            ]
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
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);

        $valueTables = [
            'int' => 'catalog_product_entity_int',
            'text' => 'catalog_product_entity_text',
            'varchar' => 'catalog_product_entity_varchar',
        ];
        $valueSelects = [];
        $bind = [
            ':attribute_set_id' => (int) $attributeSetId,
            ':entity_type_id_product' => self::ENTITY_TYPE_ID_PRODUCT,
            ':is_visible_on_front' => 1,
            ':frontend_input_select' => 'select',
            ':frontend_input_multiselect' => 'multiselect',
        ];

        foreach ($valueTables as $bindPrefix => $valueTableName) {
            $valueSelects[] = $this->getFrontendAttributeValueSelect(
                $connection,
                $metadata->getEntityTable(),
                $metadata->getIdentifierField(),
                $metadata->getLinkField(),
                $this->resourceConnection->getTableName($valueTableName),
                $bindPrefix
            );
            $bind[':' . $bindPrefix . '_entity_id'] = (int) $productId;
            $bind[':' . $bindPrefix . '_store_id'] = (int) $storeId;
            $bind[':' . $bindPrefix . '_filter_store_id'] = (int) $storeId;
        }

        $valuesByAttributeSelect = $connection->select()
            ->union($valueSelects, Zend_Db_Select::SQL_UNION_ALL);

        $select = $connection->select()
            ->from(
                ['eea' => $this->resourceConnection->getTableName('eav_entity_attribute')],
                []
            )
            ->join(
                ['ea' => $this->resourceConnection->getTableName('eav_attribute')],
                'ea.attribute_id = eea.attribute_id',
                ['attribute_id' => 'ea.attribute_id']
            )
            ->join(
                ['cea' => $this->resourceConnection->getTableName('catalog_eav_attribute')],
                'cea.attribute_id = ea.attribute_id',
                []
            )
            ->joinLeft(
                ['values_by_attribute' => $valuesByAttributeSelect],
                'values_by_attribute.attribute_id = ea.attribute_id',
                ['value' => 'values_by_attribute.value']
            )
            ->where('eea.attribute_set_id = :attribute_set_id')
            ->where('ea.entity_type_id = :entity_type_id_product')
            ->where('cea.is_visible_on_front = :is_visible_on_front')
            ->where('ea.frontend_input IN (:frontend_input_select, :frontend_input_multiselect)')
            ->order('ea.attribute_id');

        $data = $connection->fetchAll(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            $bind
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
     * @param object $connection
     * @param string $productEntityTable
     * @param string $productIdentifierField
     * @param string $productLinkField
     * @param string $valueTable
     * @param string $bindPrefix
     *
     * @return \Magento\Framework\DB\Select|\Zend_Db_Select
     */
    private function getFrontendAttributeValueSelect(
        $connection,
        $productEntityTable,
        $productIdentifierField,
        $productLinkField,
        $valueTable,
        $bindPrefix
    ) {
        return $connection->select()
            ->from(
                ['product_value' => $valueTable],
                [
                    'attribute_id' => 'product_value.attribute_id',
                    'value' => new Zend_Db_Expr(
                        sprintf(
                            'COALESCE('
                            . 'MAX(CASE WHEN product_value.store_id = :%1$s_store_id THEN product_value.value END), '
                            . 'MAX(CASE WHEN product_value.store_id = 0 THEN product_value.value END)'
                            . ')',
                            $bindPrefix
                        )
                    ),
                ]
            )
            ->join(
                ['product_entity' => $productEntityTable],
                sprintf(
                    'product_entity.%1$s = product_value.%1$s',
                    $productLinkField
                ),
                []
            )
            ->where(sprintf('product_entity.%s = :%s_entity_id', $productIdentifierField, $bindPrefix))
            ->where(sprintf('product_value.store_id IN (0, :%s_filter_store_id)', $bindPrefix))
            ->group('product_value.attribute_id');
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
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
        $productEntityTable = $metadata->getEntityTable();
        $productIdentifierField = $metadata->getIdentifierField();
        $productLinkField = $metadata->getLinkField();

        $optionIdExpression = 'COALESCE(store_value.value, default_value.value)';
        $select = $connection->select()
            ->from(
                ['super_attribute' => $this->resourceConnection->getTableName('catalog_product_super_attribute')],
                []
            )
            ->join(
                ['parent_product' => $productEntityTable],
                sprintf(
                    'parent_product.%1$s = super_attribute.product_id',
                    $productLinkField
                ),
                []
            )
            ->join(
                ['product_link' => $this->resourceConnection->getTableName('catalog_product_super_link')],
                sprintf(
                    'product_link.parent_id = parent_product.%s',
                    $productLinkField
                ),
                []
            )
            ->join(
                ['child_product' => $productEntityTable],
                sprintf(
                    'child_product.%s = product_link.product_id',
                    $productIdentifierField
                ),
                []
            )
            ->joinLeft(
                ['default_value' => $this->resourceConnection->getTableName('catalog_product_entity_int')],
                sprintf(
                    'default_value.%1$s = child_product.%1$s'
                    . ' AND default_value.attribute_id = super_attribute.attribute_id'
                    . ' AND default_value.store_id = 0',
                    $productLinkField
                ),
                []
            )
            ->joinLeft(
                ['store_value' => $this->resourceConnection->getTableName('catalog_product_entity_int')],
                sprintf(
                    'store_value.%1$s = child_product.%1$s'
                    . ' AND store_value.attribute_id = super_attribute.attribute_id'
                    . ' AND store_value.store_id = :store_id',
                    $productLinkField
                ),
                ['option_id' => new Zend_Db_Expr($optionIdExpression)]
            )
            ->where(sprintf('parent_product.%s = :product_id', $productIdentifierField))
            ->where($optionIdExpression . ' IS NOT NULL')
            ->order(
                [
                    'product_link.product_id ASC',
                    'super_attribute.position ASC',
                    'super_attribute.product_super_attribute_id ASC',
                ]
            );

        $data = $connection->fetchAll(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            [
                ':store_id' => (int) $storeId,
                ':product_id' => (int) $productId,
            ]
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
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);

        $select = $connection->select()
            ->from(
                ['product_value' => $this->resourceConnection->getTableName('catalog_product_entity_int')],
                ['value' => 'product_value.value']
            )
            ->join(
                ['product_entity' => $metadata->getEntityTable()],
                sprintf(
                    'product_entity.%1$s = product_value.%1$s',
                    $metadata->getLinkField()
                ),
                []
            )
            ->where('product_value.store_id = :store_id')
            ->where('product_value.attribute_id = :attribute_id')
            ->where(sprintf('product_entity.%s = :entity_id', $metadata->getIdentifierField()));

        return (int) $connection->fetchOne(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            [
                ':store_id' => (int) $storeId,
                ':attribute_id' => (int) $systemEntities['attributes']['product'][$attributeCode],
                ':entity_id' => (int) $productId,
            ]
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
        $categoryMetadata = $this->metadataPool->getMetadata(CategoryInterface::class);
        $categoryIdentifierField = $categoryMetadata->getIdentifierField();

        $select = $connection->select()
            ->from(
                ['category_product' => $this->resourceConnection->getTableName('catalog_category_product')],
                []
            )
            ->join(
                ['category_entity' => $categoryMetadata->getEntityTable()],
                sprintf(
                    'category_entity.%s = category_product.category_id',
                    $categoryIdentifierField
                ),
                [
                    'entity_id' => 'category_entity.' . $categoryIdentifierField,
                    'path' => 'category_entity.path',
                ]
            )
            ->where('category_product.product_id = :product_id');

        $data = $connection->fetchAssoc(
            $this->energeticSqlUtil->normalizeEnergeticSql((string) $select, 'CurrentProductProvider'),
            [
                ':product_id' => (int) $productId,
            ]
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
