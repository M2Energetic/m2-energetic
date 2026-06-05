<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Framework\View\Layout;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

class RenderNonCachedHtmlBlockPlugin
{
    use CollectTrait;
    use DeferredDependenciesTrait;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider
    ) {
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
    }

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

        if (
            $this->isCollect()
            && $this->energeticRegistry->has(RegistryMetadataInterface::REQUEST_ATTRIBUTES)
        ) {
            // CollectionIteratorManager is used only during collect
            // pull it from deferred dependencies
            $this->getCollectionIteratorManager()->deactivateItemsIteration();
        }

        return $result;
    }
}
