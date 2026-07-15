<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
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

    public function __construct(
        EnergeticRegistry $energeticRegistry
    ) {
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
        $productTypes = $productType
            ? [$productType]
            : CollectMetadataInterface::SUPPORTED_PRODUCT_TYPES;

        foreach ($productTypes as $oneProductType) {
            $product = $this->findAutoProduct(
                $storeId,
                $oneProductType,
                $homepageProductIds,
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
            $collectedProductIds[] = $product['entity_id'];
            if ($output) {
                $output->writeln(
                    sprintf(
                        '<info>In store %d auto selected %s product: #%d %s '
                        . '(reviews=%d, rating_votes=%d, related=%d, upsell=%d, crosssell=%d)</info>',
                        $storeId,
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
        }

        return [$paths, $collectedProductTypes, $collectedProductIds];
    }

    /**
     * @param int $storeId
     * @param string $productType
     * @param int[] $homepageProductIds
     * @param int|null $seed
     *
     * @return array|null
     */
    private function findAutoProduct(
        $storeId,
        $productType,
        array $homepageProductIds = [],
        ?int $seed = null
    ) {
        $candidates = $this->getAutoProductsProvider()->provide(
            $storeId,
            $productType,
            1,
            $seed,
            $homepageProductIds
        );

        if (!$candidates) {
            return null;
        }

        return $candidates[0];
    }
}
