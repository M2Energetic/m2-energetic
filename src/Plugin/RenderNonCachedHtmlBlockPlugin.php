<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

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

        return $result;
    }
}
