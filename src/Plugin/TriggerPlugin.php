<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use Magento\Framework\Session\SessionManager;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Model\Trigger;
use PCODE\M2Energetic\Provider\ConfigProvider;

class TriggerPlugin
{
    /**
     * @var Registry
     */
    private $energeticRegistry;

    /**
     * @var Trigger
     */
    private $trigger;

    /**
     * @var ConfigProvider
     */
    private $energeticConfigProvider;

    public function __construct(
        Registry $registry,
        Trigger $trigger,
        ConfigProvider $configProvider
    ) {
        $this->energeticRegistry = $registry;
        $this->trigger = $trigger;
        $this->energeticConfigProvider = $configProvider;
    }

    /**
     * @param SessionManager $subject
     *
     * @return void
     */
    public function beforeStart($subject)
    {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            if (!$subject->isSessionExists()) {
                $this->energeticRegistry->set(RegistryMetadataInterface::SHOULD_TRIGGER, true);
            } else {
                $this->energeticRegistry->unset(RegistryMetadataInterface::SHOULD_TRIGGER);
            }
        }
    }

    /**
     * @param SessionManager $subject
     * @param SessionManager $result
     *
     * @return SessionManager
     */
    public function afterStart(
        $subject,
        $result
    ) {
        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            if ($this->energeticRegistry->get(RegistryMetadataInterface::SHOULD_TRIGGER)) {
                $this->trigger->execute();
            }
        }

        return $result;
    }
}
