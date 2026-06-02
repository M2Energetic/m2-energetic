<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;

trait HtmlBlockExclusionTrait
{
    /**
     * @return bool
     */
    private function isCurrentHtmlBlockExcluded()
    {
        $htmlBlock = $this->energeticRegistry->get(
            RegistryMetadataInterface::INSIDE_RENDER_HTML_BLOCK
        );
        if (!$htmlBlock) {
            return false;
        }

        $excludeBlocks = $this->energeticConfigProvider->getConfig(
            ConfigMetadataInterface::EXCLUDE_BLOCKS
        );

        return in_array($htmlBlock, $excludeBlocks, true);
    }
}
