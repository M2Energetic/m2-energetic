<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use PCODE\M2Energetic\Api\CollectMetadataInterface;
use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Traits\CollectTrait;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Provider\ConfigProvider;

class DumpMissedQueriesBeforeSendResponse implements ObserverInterface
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
            || !in_array(
                $requestAttributes['full_action_name'],
                CollectMetadataInterface::SUPPORTED_FULL_ACTION_NAMES,
                true
            )
        ) {
            return;
        }

        if ($this->energeticConfigProvider->getConfig(ConfigMetadataInterface::IS_LOG_MISSED_QUERIES)) {
            // QueryLogger is used only during logging
            // pull it from deferred dependencies
            $this->getQueryLogger()->logMissedQueries();
        }
    }
}
