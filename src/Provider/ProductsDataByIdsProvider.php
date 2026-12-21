<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Provider;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Energetic\M2Energetic\Api\CollectMetadataInterface;
use Energetic\M2Energetic\Model\Registry;
use Energetic\M2Energetic\Traits\DeferredAssertTrait;

class ProductsDataByIdsProvider
{
    use DeferredAssertTrait;

    public const DATA_KEY_TYPE_ID = 'type_id';
    public const DATA_KEY_REQUEST_PATH = 'request_path';
    public const DATA_KEY_ENTITY_ID = 'entity_id';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        Registry $energeticRegistry
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->energeticRegistry = $energeticRegistry;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     * @param int[] $ids
     * @param string $dataKey
     *
     * @return string[]
     */
    public function provide(
        $storeId,
        $ids,
        $dataKey
    ) {
        if (!in_array($dataKey, [self::DATA_KEY_TYPE_ID, self::DATA_KEY_REQUEST_PATH, self::DATA_KEY_ENTITY_ID])) {
            throw new LocalizedException(__('Unknown $dataKey: %1', $dataKey));
        }

        $productIds = $this->normalizeProductIds($ids);
        if (!$productIds) {
            return [];
        }

        if (self::DATA_KEY_ENTITY_ID === $dataKey) {
            return $productIds;
        }

        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
        $productIdentifierField = $metadata->getIdentifierField();
        $result = [];

        if (self::DATA_KEY_TYPE_ID === $dataKey) {
            $select = $connection->select()
                ->from(
                    ['e' => $metadata->getEntityTable()],
                    ['type_id' => 'e.' . ProductInterface::TYPE_ID]
                )
                ->where('e.' . $productIdentifierField . ' IN (?)', $productIds)
                ->group('e.' . ProductInterface::TYPE_ID)
                ->order('e.' . ProductInterface::TYPE_ID . ' ASC');

            $result = $connection->fetchCol((string) $select);
        }

        if (self::DATA_KEY_REQUEST_PATH === $dataKey) {
            $select = $connection->select()
                ->from(
                    ['ur' => $this->resourceConnection->getTableName('url_rewrite')],
                    ['request_path' => 'ur.' . UrlRewrite::REQUEST_PATH]
                )
                ->where('ur.' . UrlRewrite::ENTITY_ID . ' IN (?)', $productIds)
                ->where('ur.entity_type = :url_rewrite_entity_type')
                ->where('ur.store_id = :store_id')
                ->where('ur.redirect_type = :redirect_type');

            $result = $connection->fetchCol(
                (string) $select,
                [
                    ':store_id' => (int) $storeId,
                    ':url_rewrite_entity_type' => 'product',
                    ':redirect_type' => 0,
                ]
            );
        }

        if (self::DATA_KEY_TYPE_ID === $dataKey) {
            return array_values(array_intersect(
                CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES,
                array_values(array_unique($result))
            ));
        }
        if (self::DATA_KEY_REQUEST_PATH === $dataKey) {
            return array_unique($result);
        }

        return [];
    }

    /**
     * @param int[] $ids
     *
     * @return int[]
     */
    private function normalizeProductIds($ids)
    {
        $productIds = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }

            $productIds[] = $id;
        }

        return array_values(array_unique($productIds));
    }
}
