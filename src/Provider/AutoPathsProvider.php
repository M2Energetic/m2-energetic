<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Provider\ProductLinkProductIdsProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use Symfony\Component\Console\Output\OutputInterface;

class AutoPathsProvider
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var ProductLinkProductIdsProvider
     */
    private $productLinkProductIdsProvider;

    public function __construct(
        EnergeticRegistry $energeticRegistry,
        ProductLinkProductIdsProvider $productLinkProductIdsProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->productLinkProductIdsProvider = $productLinkProductIdsProvider;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param int $storeId
     * @param string|null $productType
     * @param int|null $seed
     * @param OutputInterface|null $output
     *
     * @return array{0: string[], 1: string[]} tuple of [paths, collected product types]
     */
    public function provide(
        $storeId,
        $productType,
        ?int $seed = null,
        ?OutputInterface $output = null
    ) {
        $homepageProductIds = $this->getHomepageProductIdsProvider()->provide($storeId);
        if ($homepageProductIds
            && $output
        ) {
            $output->writeln(
                '<info>Homepage product IDs to exclude: '
                . implode(', ', $homepageProductIds) . '</info>'
            );
        }

        $paths = [];
        $collectedProductTypes = [];
        $collectedProductIds = [];
        $collectedProductLinkProductIds = [];

        $productTypes = $productType
            ? [$productType]
            : CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES;

        foreach ($productTypes as $oneProductType) {
            $product = $this->findAutoProduct(
                $storeId,
                $oneProductType,
                $homepageProductIds,
                $collectedProductIds,
                $collectedProductLinkProductIds,
                $seed
            );
            if (!$product) {
                if ($output) {
                    $output->writeln(
                        '<comment>No auto product found for type: ' . $oneProductType . '</comment>'
                    );
                }
                continue;
            }

            $path = '/' . ltrim($product['request_path'], '/');
            $paths[] = $path;
            $collectedProductTypes[] = $oneProductType;

            $productId = $product['entity_id'];
            $collectedProductIds[] = $productId;

            $productLinkProductIds = $this->productLinkProductIdsProvider->provide($productId);

            $collectedProductLinkProductIds = array_values(
                array_unique(
                    array_merge(
                        $collectedProductLinkProductIds,
                        $productLinkProductIds
                    )
                )
            );

            if ($output) {
                $output->writeln(
                    sprintf(
                        '<info>In store %d auto selected %s product: #%d %s</info>',
                        $storeId,
                        $oneProductType,
                        $product['entity_id'],
                        $path
                    )
                );
            }
        }

        return [
            $paths,
            $collectedProductTypes,
            array_unique(
                array_merge(
                    $homepageProductIds,
                    $collectedProductIds
                    // TODO: remove
                    // $collectedProductLinkProductIds
                )
            ),
        ];
    }

    /**
     * @param int $storeId
     * @param string $productType
     * @param int[] $homepageProductIds
     * @param int[] $collectedProductIds
     * @param int|null $seed
     *
     * @return array|null
     */
    private function findAutoProduct(
        $storeId,
        $productType,
        array $homepageProductIds,
        array $collectedProductIds,
        array $collectedProductLinkProductIds,
        ?int $seed = null
    ) {
        $rows = $this->getAutoProductsProvider()->provide(
            $storeId,
            $productType,
            1,
            $seed,
            array_values(
                array_unique(
                    array_merge(
                        $homepageProductIds,
                        $collectedProductLinkProductIds
                    )
                )
            ),
            array_values(
                array_unique(
                    array_merge(
                        $homepageProductIds,
                        $collectedProductIds
                    )
                )
            )
        );

        if (!$rows) {
            return null;
        }

        return $rows[0];
    }
}
