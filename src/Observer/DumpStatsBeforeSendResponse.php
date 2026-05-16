<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Logger\StatsLogger;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

class DumpStatsBeforeSendResponse implements ObserverInterface
{
    const FULL_ACTION_NAME = 'catalog_product_view';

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
     * @param Observer $observer
     *
     * @return void
     */
    public function execute(Observer $observer)
    {
        if (!$this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_ENABLED)) {
            return;
        }

        if ($this->isCollect()) {
            return;
        }

        $requestAttributes = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::REQUEST_ATTRIBUTES) ?? null;

        if (!$requestAttributes
            || $requestAttributes['full_action_name'] !== self::FULL_ACTION_NAME
        ) {
            return;
        }

        // StatsLogger is used only during logging, hence ObjectManager usage
        $statsLogger = ObjectManager::getInstance()->get(StatsLogger::class);
        $statsLogger->log();
    }

    /**
     * @return bool
     */
    private function isCollect()
    {
        return $this->energeticRegistry->get(RegistryMetadataInterface::IS_COLLECT);
    }
}
