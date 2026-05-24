<?php

declare(strict_types=1);

// phpcs:disable Magento2.Functions.DiscouragedFunction.DiscouragedWithAlternative
// phpcs:disable Magento2.Functions.DiscouragedFunction.Discouraged

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

trait LoggerTrait
{
    use DeferredAssertTrait;
    use DeferredDependenciesTrait;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        ConfigProvider $configProvider,
        Registry $energeticRegistry
    ) {
        $this->energeticConfigProvider = $configProvider;
        $this->energeticRegistry = $energeticRegistry;

        assert(
            $this->isLogging(),
            'Should only be used when logging'
        );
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

    /**
     * @param string $logFileTemplate
     *
     * @return void
     */
    private function createLogDirectory($logFileTemplate)
    {
        // TODO: rewrite using Filesystem
        $logFileName = $this->getLogFileName($logFileTemplate);
        if (!file_exists(dirname($logFileName))) {
            // create directory structure down to the log file
            mkdir(dirname($logFileName), 0777, true);
        }
    }
}
