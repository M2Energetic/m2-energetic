<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Framework\App\Http as HttpApp;
use Magento\Framework\App\RequestInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Trigger;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\StatsTrait;
use PCODE\M2Energetic\Traits\UrlRequesterTrait;

class TriggerPlugin
{
    use CollectTrait;
    use StatsTrait;
    use UrlRequesterTrait;

    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    /**
     * @var Trigger
     */
    private $trigger;

    public function __construct(
        RequestInterface $request,
        Registry $energeticRegistry,
        ConfigProvider $energeticConfigProvider,
        Trigger $trigger
    ) {
        $this->request = $request;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticConfigProvider = $energeticConfigProvider;
        $this->trigger = $trigger;
    }

    /**
     * @param HttpApp $subject
     *
     * @return void
     */
    public function beforeLaunch($subject)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            // for convenience we do this in this plugin
            $this->applyUrlRequesterData();
        }

        $this->trigger->execute();
    }

    /**
     * @return void
     */
    private function applyUrlRequesterData()
    {
        $urlRequesterMode = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::URL_REQUESTER_MODE);
        if (ConfigMetadataInterface::URL_REQUESTER_MODE_CURL === $urlRequesterMode) {
            $header = $this->request->getHeader($this->getEnergeticHeaderName());
            if ($header) {
                // this is Energic request (possibly collect)
                $data = $this->parseEnergeticHeader($header);
                $mode = $data[UrlRequesterMetadataInterface::HEADER_FIELD_MODE];
                if (UrlRequesterMetadataInterface::MODE_COLLECT === $mode) {
                    $fullActionName = $data[UrlRequesterMetadataInterface::HEADER_FIELD_FULL_ACTION_NAME];
                    $sessionId = $data[UrlRequesterMetadataInterface::HEADER_FIELD_SESSION_ID];
                    $isInternalRefresh = $data[UrlRequesterMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH];

                    $this->setIsCollect($fullActionName);
                    $this->energeticConfigProvider->reconfigureForCollect();

                    // $this->setIsCollect($fullActionName); // TODO: remove
                    if ($isInternalRefresh) {
                        $this->energeticRegistry->set(RegistryMetadataInterface::IS_INTERNAL_REFRESH, true);
                    }

                    $this->initializeStats();

                    // only for stats purposes
                    $this->energeticRegistry->set(
                        RegistryMetadataInterface::SESSION_ID,
                        $sessionId
                    );
                }
            }
        }
    }
}
