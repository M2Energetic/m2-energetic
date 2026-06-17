<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\DeferredAssertTrait;
use Zend_Db_Expr;

class SuitableProductsProvider
{
    use DeferredAssertTrait;

    private const PRODUCT_LINK_TYPE_RELATED = 1;
    private const PRODUCT_LINK_TYPE_UPSELL = 4;
    private const PRODUCT_LINK_TYPE_CROSSSELL = 5;

    private const PRODUCT_ENTITY_TYPE_ID = 4;
    private const PRODUCT_STATUS_ATTRIBUTE_CODE = 'status';

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var MetadataPool
     */
    private $metadataPool;

    public function __construct(
        ResourceConnection $resourceConnection,
        MetadataPool $metadataPool,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->metadataPool = $metadataPool;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     * @param string $productType
     * @param int $limit
     * @param bool $preferByLinksCounts
     * @param bool $preferByRatingsAndReviews
     * @param int|null $seed
     *
     * @return array|null
     */
    public function provide(
        $storeId,
        $productType,
        $limit = 1,
        $preferByLinksCounts = true,
        $preferByRatingsAndReviews = true,
        ?int $seed = null
    ) {
        $connection = $this->resourceConnection->getConnection();
        $metadata = $this->metadataPool->getMetadata(ProductInterface::class);
        $productIdentifierField = $metadata->getIdentifierField();
        $productLinkField = $metadata->getLinkField();
        $productIdentifierExpression = 'e.' . $productIdentifierField;
        $productLinkExpression = 'e.' . $productLinkField;

        $useSeed = ($seed !== null);

        // Stable per-row hash that depends only on (seed, entity_id) - independent of the query plan,
        // which makes the result deterministic and cacheable (SqlResultFromRedisProvider).
        $seedHashExpression = $useSeed
            ? sprintf('MD5(CONCAT(:seed, \'#\', %s))', $productIdentifierExpression)
            : null;

        $statusAttributeIdSubselect = new Zend_Db_Expr(
            '('
            . $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('eav_attribute'),
                    ['attribute_id']
                )
                ->where('entity_type_id = :status_entity_type_id')
                ->where('attribute_code = :status_attribute_code')
                ->limit(1)
            . ')'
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
                ['status_default' => $this->resourceConnection->getTableName('catalog_product_entity_int')],
                sprintf(
                    'status_default.%s = %s'
                    . ' AND status_default.attribute_id = %s'
                    . ' AND status_default.store_id = 0',
                    $productLinkField,
                    $productLinkExpression,
                    (string) $statusAttributeIdSubselect
                ),
                []
            )
            ->joinLeft(
                ['status_store' => $this->resourceConnection->getTableName('catalog_product_entity_int')],
                sprintf(
                    'status_store.%s = %s'
                    . ' AND status_store.attribute_id = %s'
                    . ' AND status_store.store_id = :store_id',
                    $productLinkField,
                    $productLinkExpression,
                    (string) $statusAttributeIdSubselect
                ),
                []
            )
            ->where('e.' . ProductInterface::TYPE_ID . ' = :product_type')
            ->where('ur.request_path IS NOT NULL')
            ->where('ur.request_path <> :empty_request_path')
            ->where(
                'COALESCE(status_store.value, status_default.value) = :status_enabled'
            );

        $bind = [
            ':store_id' => (int) $storeId,
            ':product_type' => $productType,
            ':url_rewrite_entity_type' => 'product',
            ':redirect_type' => 0,
            ':empty_request_path' => '',
            ':status_entity_type_id' => self::PRODUCT_ENTITY_TYPE_ID,
            ':status_attribute_code' => self::PRODUCT_STATUS_ATTRIBUTE_CODE,
            ':status_enabled' => ProductStatus::STATUS_ENABLED,
        ];

        if ($useSeed) {
            // bind as string so CONCAT() does not depend on implicit type conversion
            $bind[':seed'] = (string) $seed;
        }

        if ($preferByLinksCounts) {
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

            $select->joinLeft(
                ['link_counts' => $linkCountsSelect],
                sprintf('link_counts.product_id = %s', $productIdentifierExpression),
                [
                    'related_count' => new Zend_Db_Expr('COALESCE(link_counts.related_count, 0)'),
                    'upsell_count' => new Zend_Db_Expr('COALESCE(link_counts.upsell_count, 0)'),
                    'crosssell_count' => new Zend_Db_Expr('COALESCE(link_counts.crosssell_count, 0)'),
                ]
            );

            $bind[':related_link_type'] = self::PRODUCT_LINK_TYPE_RELATED;
            $bind[':upsell_link_type'] = self::PRODUCT_LINK_TYPE_UPSELL;
            $bind[':crosssell_link_type'] = self::PRODUCT_LINK_TYPE_CROSSSELL;
        }

        if ($preferByRatingsAndReviews) {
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

            $autoScoreParts = [
                'COALESCE(review_counts.approved_review_count, 0) * 10000000',
                'COALESCE(review_counts.rating_vote_count, 0) * 1000000',
            ];
            if ($preferByLinksCounts) {
                $autoScoreParts[] = 'COALESCE(link_counts.related_count, 0) * 100000';
                $autoScoreParts[] = 'COALESCE(link_counts.upsell_count, 0) * 10000';
                $autoScoreParts[] = 'COALESCE(link_counts.crosssell_count, 0) * 1000';
            }
            // When a seed is provided, neutralize the "+ entity_id" lowest bit of auto_score
            // so that scoring buckets are not always resolved in favor of the larger entity_id
            // and leave room for randomization via the hash in ORDER BY.
            if (!$useSeed) {
                $autoScoreParts[] = $productIdentifierExpression;
            }
            $autoScoreExpression = implode(' + ', $autoScoreParts);

            $select->joinLeft(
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
            );

            $orderParts = [
                'review_data_score DESC',
                'auto_score DESC',
            ];
            if ($useSeed) {
                $orderParts[] = new Zend_Db_Expr($seedHashExpression . ' ASC');
            }
            $orderParts[] = new Zend_Db_Expr('CHAR_LENGTH(ur.request_path) ASC');
            $orderParts[] = $productIdentifierExpression . ' DESC';
            $select->order($orderParts);

            $bind[':review_store_id'] = (int) $storeId;
            $bind[':approved_status_code'] = 'Approved';
        } elseif ($preferByLinksCounts) {
            $linksScoreParts = [
                'COALESCE(link_counts.related_count, 0) * 100000',
                'COALESCE(link_counts.upsell_count, 0) * 10000',
                'COALESCE(link_counts.crosssell_count, 0) * 1000',
            ];
            // Same idea as above: without a seed we keep entity_id as the in-bucket tiebreaker,
            // and with a seed we hand that role over to randomization.
            if (!$useSeed) {
                $linksScoreParts[] = $productIdentifierExpression;
            }
            $linksScoreExpression = implode(' + ', $linksScoreParts);

            $select->columns(
                [
                    'links_score' => new Zend_Db_Expr($linksScoreExpression),
                ]
            );

            $orderParts = [
                'links_score DESC',
            ];
            if ($useSeed) {
                $orderParts[] = new Zend_Db_Expr($seedHashExpression . ' ASC');
            }
            $orderParts[] = new Zend_Db_Expr('CHAR_LENGTH(ur.request_path) ASC');
            $orderParts[] = $productIdentifierExpression . ' DESC';
            $select->order($orderParts);
        } else {
            $orderParts = [];
            if ($useSeed) {
                $orderParts[] = new Zend_Db_Expr($seedHashExpression . ' ASC');
            }
            $orderParts[] = new Zend_Db_Expr('CHAR_LENGTH(ur.request_path) ASC');
            $orderParts[] = $productIdentifierExpression . ' DESC';
            $select->order($orderParts);
        }

        $select->limit($limit);

        return $connection->fetchAll((string) $select, $bind);
    }
}
