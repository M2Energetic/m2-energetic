<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Framework\App\Http as HttpApp;
use Magento\Framework\App\RequestInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\EnergeticHeaderMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Trigger;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\EnergeticHeaderTrait;
use PCODE\M2Energetic\Traits\StatsTrait;

class TriggerPlugin
{
    use CollectTrait;
    use StatsTrait;
    use EnergeticHeaderTrait;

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
                // this is Energic request (possibly mode: collect)
                $data = $this->parseEnergeticHeader($header);
                $mode = $data[EnergeticHeaderMetadataInterface::HEADER_FIELD_MODE];
                if (EnergeticHeaderMetadataInterface::MODE_COLLECT === $mode) {
                    $this->setIsCollect(
                        $data[EnergeticHeaderMetadataInterface::HEADER_FIELD_FULL_ACTION_NAME]
                    );
                    $this->energeticConfigProvider->reconfigureForCollect();

                    // $this->setIsCollect($fullActionName); // TODO: remove
                    if ($data[EnergeticHeaderMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH]) {
                        $this->energeticRegistry->set(RegistryMetadataInterface::IS_INTERNAL_REFRESH, true);
                    }

                    $this->initializeStats();

                    // only for stats purposes
                    $this->energeticRegistry->set(
                        RegistryMetadataInterface::SESSION_ID,
                        $data[EnergeticHeaderMetadataInterface::HEADER_FIELD_SESSION_ID]
                    );
                }
            }
        }
    }
}
