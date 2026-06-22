<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;

class ProductsDataByPathsProvider
{
    use DeferredAssertTrait;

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
     * @param string[] $paths
     * @param string $dataKey
     *
     * @return string[]
     */
    public function provide(
        $storeId,
        $paths,
        $dataKey
    ) {
        if (!in_array($dataKey, ['type_id', 'request_path', 'entity_id'])) {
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
            $fromColumns = [];
            if ('type_id' === $dataKey) {
                // pass
            } elseif ('request_path' === $dataKey) {
                $fromColumns = ['request_path'];
            } elseif ('entity_id' === $dataKey) {
                $fromColumns = ['entity_id'];
            }

            $joinColumns = [];
            if ('type_id' === $dataKey) {
                $joinColumns = ['type_id' => 'e.' . ProductInterface::TYPE_ID];
            } elseif ('request_path' === $dataKey) {
                // pass
            } elseif ('entity_id' === $dataKey) {
                // pass
            }

            $select = $connection->select()
                ->from(
                    ['ur' => $urlRewriteTable],
                    $fromColumns
                )
                ->join(
                    ['e' => $metadata->getEntityTable()],
                    sprintf('e.%s = ur.entity_id', $productIdentifierField),
                    $joinColumns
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

        if ('entity_id' !== $dataKey) {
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
        } else {
            $result = array_merge(
                $result,
                $productIds
            );
        }

        if ('type_id' === $dataKey) {
            return array_values(array_intersect(
                CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES,
                array_values(array_unique($result))
            ));
        }
        if (in_array($dataKey, ['request_path', 'entity_id'])) {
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
}
