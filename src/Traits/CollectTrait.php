<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\RegistryMetadataInterface;

trait CollectTrait
{
    /**
     * @return bool
     */
    protected function isCollect()
    {
        return $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }

    /**
     * @param string $fullActionName
     *
     * @return void
     */
    private function setIsCollect($fullActionName)
    {
        $this->energeticRegistry->set(
            RegistryMetadataInterface::IS_COLLECT,
            true
        );
        $this->energeticRegistry->set(
            RegistryMetadataInterface::COLLECT_FULL_ACTION_NAME,
            $fullActionName
        );
    }
}
