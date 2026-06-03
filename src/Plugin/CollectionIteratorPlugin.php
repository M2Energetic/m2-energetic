<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use ArrayIterator;
use Magento\Framework\Data\Collection;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class CollectionIteratorPlugin
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    private const FRAMEWORK_DATA_COLLECTION_CLASS = 'Magento\Framework\Data\Collection';

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        Registry $energeticRegistry
    ) {
        $this->energeticRegistry = $energeticRegistry;
    }

    /**
     * @param Collection $subject
     *
     * @return void
     */
    public function beforeGetIterator(Collection $subject)
    {
        if ($this->shouldProcess($subject)) {
            // CollectionIteratorManager is used only during collect
            // pull it from deferred dependencies
            $this->getCollectionIteratorManager()->beforeGetIterator();
        }
    }

    /**
     * @param Collection $subject
     * @param ArrayIterator $result
     *
     * @return ArrayIterator
     */
    public function afterGetIterator(
        Collection $subject,
        ArrayIterator $result
    ) {
        if ($this->shouldProcess($subject)) {
            // CollectionIteratorManager is used only during collect
            // pull it from deferred dependencies
            return $this->getCollectionIteratorManager()->afterGetIterator($result);
        }

        return $result;
    }

    /**
     * @param Collection $subject
     *
     * @return bool
     */
    private function shouldProcess($subject)
    {
        return $this->isCollect()
            && $this->energeticRegistry->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES)
            // exclude artificial collections (they have no SQL select)
            && !(strpos(get_class($subject), self::FRAMEWORK_DATA_COLLECTION_CLASS) === 0);
            // TODO: remove
            // && in_array(
            //     $this->energeticRegistry->get(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK) ?? '',
            //     ['catalog.product.related', 'product.info.upsell', 'product.info.crosssell']
            // )
            // && count($this->energeticRegistry->get(RegistryMetadataInterface::COLLECTED_QUERIES) ?? []) > 100
            // ;
    }
}
