<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

// use Closure;
use Magento\Framework\View\Layout;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

class RenderNonCachedHtmlBlockPlugin
{
    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $registry,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->energeticConfigProvider = $configProvider;
    }

    // /**
    //  * @param Layout $subject
    //  * @param Closure $proceed
    //  * @param string $name
    //  *
    //  * @return string
    //  */
    // public function aroundRenderNonCachedElement(
    //     $subject,
    //     $proceed,
    //     $name
    // ) {
    //     if (!$this->configProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
    //         return $proceed($name);
    //     }

    //     $this->registry->set(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK, $name);
    //     try {
    //         // debug ZABLOKOWANE PRODUKTY ZLINKOWANE (related crossell itp):
    //         $disabledBlocks = [
    //             "catalog.product.related",
    //             "product.info.upsell",
    //             // "product.info.crosssell",
    //         ];
    //         if (in_array($name, $disabledBlocks)) {
    //             return '';
    //         }
    //         // debug
    //         return $proceed($name);
    //     } finally {
    //         $this->registry->unset(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK);
    //     }
    // }

    /**
     * @param Layout $subject
     * @param string $name
     *
     * @return void
     */
    public function beforeRenderNonCachedElement(
        $subject,
        $name
    ) {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            $this->energeticRegistry->set(
                RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK,
                $name
            );
        }
    }

    /**
     * @param Layout $subject
     * @param string $result
     *
     * @return string
     */
    public function afterRenderNonCachedElement(
        $subject,
        $result
    ) {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            $this->energeticRegistry->unset(RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK);
        }

        return $result;
    }
}
