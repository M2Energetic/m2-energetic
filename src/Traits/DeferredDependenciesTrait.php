<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Magento\Framework\App\ObjectManager;
use Energetic\M2Energetic\Model\CollectSampleProcessor;
use Energetic\M2Energetic\Model\Filesystem;
use Energetic\M2Energetic\Model\Logger\QueryLogger;
use Energetic\M2Energetic\Model\Logger\StatsLogger;
use Energetic\M2Energetic\Model\Logger\TriggerTimeLogger;
use Energetic\M2Energetic\Model\QueryCollector;
use Energetic\M2Energetic\Model\Util\Reflection as ReflectionUtil;
use Energetic\M2Energetic\Provider\AutoProductsProvider;
use Energetic\M2Energetic\Provider\BacktraceProvider;
use Energetic\M2Energetic\Provider\CurrentProductProvider;
use Energetic\M2Energetic\Provider\CustomerCookieProvider;
use Energetic\M2Energetic\Provider\IsColdRequestProvider; // TODO: duplicate and use in scheduler, remove from here
use Energetic\M2Energetic\Provider\SystemEntitiesProvider;
use Energetic\M2EnergeticCollector\Model\CollectionIteratorManager;
use Energetic\M2EnergeticCollector\Provider\AutoPathsProvider;
use Energetic\M2EnergeticCollector\Provider\ConceptsProvider;
use Energetic\M2EnergeticCollector\Provider\CurrentCustomerProvider;
use Energetic\M2EnergeticCollector\Provider\DBSchemaProvider;
use Energetic\M2EnergeticCollector\Provider\HomepageProductIdsProvider;
use Energetic\M2EnergeticCollector\Provider\HomePageUrlProvider;
use Energetic\M2EnergeticCollector\Provider\IsHtmlProvider;
use Energetic\M2EnergeticCollector\Provider\IsHyvaProvider;
use Energetic\M2EnergeticCollector\Provider\MetadataTablesDataProvider;
use Energetic\M2EnergeticCollector\Provider\ProductsDataByPathsProvider;
use Energetic\M2EnergeticCollector\Provider\SystemConfigProvider;
use Energetic\M2EnergeticCollector\Service\FlushCachesService;
use Energetic\M2EnergeticCollector\Service\ProcessCreatorService;
use Energetic\M2EnergeticCollector\Service\UrlFetcherService;
use Energetic\M2EnergeticCollector\Service\UrlRequester\UrlRequesterCurlService;
use Energetic\M2EnergeticCollector\Service\UrlRequester\UrlRequesterNativeService;

trait DeferredDependenciesTrait
{
    /**
     * @var QueryLogger|null
     */
    private $queryLogger = null;

    /**
     * @var StatsLogger|null
     */
    private $statsLogger = null;

    /**
     * @var TriggerTimeLogger|null
     */
    private $triggerTimeLogger = null;

    /**
     * @var QueryCollector|null
     */
    private $queryCollector = null;

    /**
     * @var CollectSampleProcessor|null
     */
    private $collectSampleProcessor = null;

    // TODO: duplicate and use in scheduler, remove from here
    /**
     * @var IsColdRequestProvider
     */
    private $isColdRequestProvider;

    /**
     * @var SystemConfigProvider
     */
    private $systemConfigProvider;

    /**
     * @var SystemEntitiesProvider
     */
    private $systemEntitiesProvider;

    /**
     * @var CurrentCustomerProvider
     */
    private $currentCustomerProvider;

    /**
     * @var CurrentProductProvider
     */
    private $currentProductProvider;

    /**
     * @var IsHtmlProvider
     */
    private $isHtmlProvider;

    /**
     * @var IsHyvaProvider
     */
    private $isHyvaProvider;

    /**
     * @var DBSchemaProvider
     */
    private $dbSchemaProvider;

    /**
     * @var BacktraceProvider
     */
    private $backtraceProvider;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var HomePageUrlProvider
     */
    private $homePageUrlProvider;

    /**
     * @var UrlRequesterCurlService
     */
    private $urlRequesterCurlService;

    /**
     * @var UrlRequesterNativeService
     */
    private $urlRequesterNativeService;

    /**
     * @var UrlFetcherService
     */
    private $urlFetcherService;

    /**
     * @var ProcessCreatorService
     */
    private $processCreatorService;

    /**
     * @var FlushCachesService
     */
    private $flushCachesService;

    /**
     * @var CollectionIteratorManager
     */
    private $collectionIteratorManager;

    /**
     * @var ReflectionUtil
     */
    private $reflectionUtil;

    /**
     * @var AutoProductsProvider
     */
    private $autoProductsProvider;

    /**
     * @var CustomerCookieProvider
     */
    private $customerCookieProvider;

    /**
     * @var ProductsDataByPathsProvider
     */
    private $productsDataByPathsProvider;

    /**
     * @var HomepageProductIdsProvider
     */
    private $homepageProductIdsProvider;

    /**
     * @var AutoPathsProvider
     */
    private $autoPathsProvider;

    /**
     * @var ConceptsProvider
     */
    private $conceptsProvider;

    /**
     * @var MetadataTablesDataProvider
     */
    private $metadataTablesDataProvider;

    /**
     * @return QueryLogger
     */
    private function getQueryLogger()
    {
        if (null === $this->queryLogger) {
            $this->queryLogger = ObjectManager::getInstance()
                ->get(QueryLogger::class);
        }

        return $this->queryLogger;
    }

    /**
     * @return StatsLogger
     */
    private function getStatsLogger()
    {
        if (null === $this->statsLogger) {
            $this->statsLogger = ObjectManager::getInstance()
                ->get(StatsLogger::class);
        }

        return $this->statsLogger;
    }

    /**
     * @return TriggerTimeLogger
     */
    private function getTriggerTimeLogger()
    {
        if (null === $this->triggerTimeLogger) {
            $this->triggerTimeLogger = ObjectManager::getInstance()
                ->get(TriggerTimeLogger::class);
        }

        return $this->triggerTimeLogger;
    }

    /**
     * @return QueryCollector
     */
    private function getQueryCollector()
    {
        if (null === $this->queryCollector) {
            $this->queryCollector = ObjectManager::getInstance()
                ->get(QueryCollector::class);
        }

        return $this->queryCollector;
    }

    /**
     * @return CollectSampleProcessor
     */
    private function getCollectSampleProcessor()
    {
        if (null === $this->collectSampleProcessor) {
            $this->collectSampleProcessor = ObjectManager::getInstance()
                ->get(CollectSampleProcessor::class);
        }

        return $this->collectSampleProcessor;
    }

    // TODO: duplicate and use in scheduler, remove from here
    /**
     * @return IsColdRequestProvider
     */
    private function getIsColdRequestProvider()
    {
        if (null === $this->isColdRequestProvider) {
            $this->isColdRequestProvider = ObjectManager::getInstance()
                ->get(IsColdRequestProvider::class);
        }

        return $this->isColdRequestProvider;
    }

    /**
     * @return SystemConfigProvider
     */
    private function getSystemConfigProvider()
    {
        if (null === $this->systemConfigProvider) {
            $this->systemConfigProvider = ObjectManager::getInstance()
                ->get(SystemConfigProvider::class);
        }

        return $this->systemConfigProvider;
    }

    /**
     * @return SystemEntitiesProvider
     */
    private function getSystemEntitiesProvider()
    {
        if (null === $this->systemEntitiesProvider) {
            $this->systemEntitiesProvider = ObjectManager::getInstance()
                ->get(SystemEntitiesProvider::class);
        }

        return $this->systemEntitiesProvider;
    }

    /**
     * @return CurrentCustomerProvider
     */
    private function getCurrentCustomerProvider()
    {
        if (null === $this->currentCustomerProvider) {
            $this->currentCustomerProvider = ObjectManager::getInstance()
                ->get(CurrentCustomerProvider::class);
        }

        return $this->currentCustomerProvider;
    }

    /**
     * @return CurrentProductProvider
     */
    private function getCurrentProductProvider()
    {
        if (null === $this->currentProductProvider) {
            $this->currentProductProvider = ObjectManager::getInstance()
                ->get(CurrentProductProvider::class);
        }

        return $this->currentProductProvider;
    }

    /**
     * @return IsHtmlProvider
     */
    private function getIsHtmlProvider()
    {
        if (null === $this->isHtmlProvider) {
            $this->isHtmlProvider = ObjectManager::getInstance()
                ->get(IsHtmlProvider::class);
        }

        return $this->isHtmlProvider;
    }

    /**
     * @return IsHyvaProvider
     */
    private function getIsHyvaProvider()
    {
        if (null === $this->isHyvaProvider) {
            $this->isHyvaProvider = ObjectManager::getInstance()
                ->get(IsHyvaProvider::class);
        }

        return $this->isHyvaProvider;
    }

    /**
     * @return DBSchemaProvider
     */
    private function getDBSchemaProvider()
    {
        if (null === $this->dbSchemaProvider) {
            $this->dbSchemaProvider = ObjectManager::getInstance()
                ->get(DBSchemaProvider::class);
        }

        return $this->dbSchemaProvider;
    }

    /**
     * @return BacktraceProvider
     */
    private function getBacktraceProvider()
    {
        if (null === $this->backtraceProvider) {
            $this->backtraceProvider = ObjectManager::getInstance()
                ->get(BacktraceProvider::class);
        }

        return $this->backtraceProvider;
    }

    /**
     * @return Filesystem
     */
    private function getFilesystem()
    {
        if (null === $this->filesystem) {
            $this->filesystem = ObjectManager::getInstance()
                ->get(Filesystem::class);
        }

        return $this->filesystem;
    }

    /**
     * @return HomePageUrlProvider
     */
    private function getHomePageUrlProvider()
    {
        if (null === $this->homePageUrlProvider) {
            $this->homePageUrlProvider = ObjectManager::getInstance()
                ->get(HomePageUrlProvider::class);
        }

        return $this->homePageUrlProvider;
    }

    /**
     * @return UrlRequesterCurlService
     */
    private function getUrlRequesterCurlService()
    {
        if (null === $this->urlRequesterCurlService) {
            $this->urlRequesterCurlService = ObjectManager::getInstance()
                ->get(UrlRequesterCurlService::class);
        }

        return $this->urlRequesterCurlService;
    }

    /**
     * @return UrlRequesterNativeService
     */
    private function getUrlRequesterNativeService()
    {
        if (null === $this->urlRequesterNativeService) {
            $this->urlRequesterNativeService = ObjectManager::getInstance()
                ->get(UrlRequesterNativeService::class);
        }

        return $this->urlRequesterNativeService;
    }

    /**
     * @return UrlFetcherService
     */
    private function getUrlFetcherService()
    {
        if (null === $this->urlFetcherService) {
            $this->urlFetcherService = ObjectManager::getInstance()
                ->get(UrlFetcherService::class);
        }

        return $this->urlFetcherService;
    }

    /**
     * @return ProcessCreatorService
     */
    private function getProcessCreatorService()
    {
        if (null === $this->processCreatorService) {
            $this->processCreatorService = ObjectManager::getInstance()
                ->get(ProcessCreatorService::class);
        }

        return $this->processCreatorService;
    }

    /**
     * @return FlushCachesService
     */
    private function getFlushCachesService()
    {
        if (null === $this->flushCachesService) {
            $this->flushCachesService = ObjectManager::getInstance()
                ->get(FlushCachesService::class);
        }

        return $this->flushCachesService;
    }

    /**
     * @return CollectionIteratorManager
     */
    private function getCollectionIteratorManager()
    {
        if (null === $this->collectionIteratorManager) {
            $this->collectionIteratorManager = ObjectManager::getInstance()
                ->get(CollectionIteratorManager::class);
        }

        return $this->collectionIteratorManager;
    }

    /**
     * @return ReflectionUtil
     */
    private function getReflectionUtil()
    {
        if (null === $this->reflectionUtil) {
            $this->reflectionUtil = ObjectManager::getInstance()
                ->get(ReflectionUtil::class);
        }

        return $this->reflectionUtil;
    }

    /**
     * @return AutoProductsProvider
     */
    private function getAutoProductsProvider()
    {
        if (null === $this->autoProductsProvider) {
            $this->autoProductsProvider = ObjectManager::getInstance()
                ->get(AutoProductsProvider::class);
        }

        return $this->autoProductsProvider;
    }

    /**
     * @return CustomerCookieProvider
     */
    private function getCustomerCookieProvider()
    {
        if (null === $this->customerCookieProvider) {
            $this->customerCookieProvider = ObjectManager::getInstance()
                ->get(CustomerCookieProvider::class);
        }

        return $this->customerCookieProvider;
    }

    /**
     * @return ProductsDataByPathsProvider
     */
    private function getProductsDataByPathsProvider()
    {
        if (null === $this->productsDataByPathsProvider) {
            $this->productsDataByPathsProvider = ObjectManager::getInstance()
                ->get(ProductsDataByPathsProvider::class);
        }

        return $this->productsDataByPathsProvider;
    }

    /**
     * @return HomepageProductIdsProvider
     */
    private function getHomepageProductIdsProvider()
    {
        if (null === $this->homepageProductIdsProvider) {
            $this->homepageProductIdsProvider = ObjectManager::getInstance()
                ->get(HomepageProductIdsProvider::class);
        }

        return $this->homepageProductIdsProvider;
    }

    /**
     * @return AutoPathsProvider
     */
    private function getAutoPathsProvider()
    {
        if (null === $this->autoPathsProvider) {
            $this->autoPathsProvider = ObjectManager::getInstance()
                ->get(AutoPathsProvider::class);
        }

        return $this->autoPathsProvider;
    }

    /**
     * @return ConceptsProvider
     */
    private function getConceptsProvider()
    {
        if (null === $this->conceptsProvider) {
            $this->conceptsProvider = ObjectManager::getInstance()
                ->get(ConceptsProvider::class);
        }

        return $this->conceptsProvider;
    }

    /**
     * @return MetadataTablesDataProvider
     */
    private function getMetadataTablesDataProvider()
    {
        if (null === $this->metadataTablesDataProvider) {
            $this->metadataTablesDataProvider = ObjectManager::getInstance()
                ->get(MetadataTablesDataProvider::class);
        }

        return $this->metadataTablesDataProvider;
    }
}
