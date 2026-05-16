<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model\Logger;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

trait LoggerTrait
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

    /**
     * @param string $logFileTemplate
     *
     * @return string
     */
    private function getLogFileName($logFileTemplate)
    {
        $isLogPerSession = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_PER_SESSION);

        $result = sprintf(
            $logFileTemplate,
            $isLogPerSession
                ? $this->energeticRegistry->get(RegistryMetadataInterface::SESSION_ID)
                : ''
        );

        return str_replace('//', '/', $result);
    }
}
