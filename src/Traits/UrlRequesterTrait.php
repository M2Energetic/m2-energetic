<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\EnergeticHeaderMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

trait UrlRequesterTrait
{
    use DeferredDependenciesTrait;
    use EnergeticHeaderTrait;

    /**
     * @param string $mode
     * @param string $fullActionName
     * @param string $sessionId
     * @param bool $isInternalRefresh
     */
    private function generateEnergeticHeader(
        $mode,
        $fullActionName,
        $sessionId,
        $isInternalRefresh
    ) {
        return sprintf(
            '%s: %s: %s; %s: %s; %s: %s; %s: %s;',
            $this->getEnergeticHeaderName(),
            EnergeticHeaderMetadataInterface::HEADER_FIELD_MODE,
            $mode,
            EnergeticHeaderMetadataInterface::HEADER_FIELD_FULL_ACTION_NAME,
            $fullActionName,
            EnergeticHeaderMetadataInterface::HEADER_FIELD_SESSION_ID,
            $sessionId,
            EnergeticHeaderMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH,
            $isInternalRefresh ? 'true' : 'false'
        );
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
     * @param bool $isInternalRefresh
     * @param bool $isDebug
     */
    private function flushAndPrepareCaches(
        $storeId,
        $path,
        $fullActionName,
        $customerId,
        $isColdRequest,
        $isInternalRefresh,
        $isDebug = false
    ) {
        // FlushCachesService is used only during collect
        // pull it from deferred dependencies
        $this->getFlushCachesService()->execute();
        if (!$isInternalRefresh) {
            $this->internalRefresh(
                $storeId,
                $isColdRequest ?
                    // HomePageUrlProvider is used only during collect
                    // pull it from deferred dependencies
                    $this->getHomePageUrlProvider()->provide($storeId)
                    : $path,
                $fullActionName,
                $customerId,
                $isDebug
            );
        }
    }

    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isDebug
     *
     * @return void
     */
    private function internalRefresh(
        $storeId,
        $path,
        $fullActionName,
        $customerId,
        $isDebug = false
    ) {
        // UrlFetcherService is used only during collect
        // pull it from deferred dependencies
        $this->getUrlFetcherService()->execute(
            $storeId,
            $path,
            $fullActionName,
            $customerId,
            false,
            $isDebug,
            UrlRequesterMetadataInterface::INTERNAL_REFRESH_PROCESS_TIMEOUT
            + UrlRequesterMetadataInterface::INTERNAL_REFRESH_PROCESS_TIMEOUT_BUFFER,
            true
        );
    }

    /**
     * @param int $status
     * @param string $html
     *
     * @return array
     */
    private function makeRequestResult($status, $html)
    {
        return [
            'status' => $status,
            'html_length' => strlen($html),
            'html' => substr($html, 0, UrlRequesterMetadataInterface::HTML_MAX_CHARS),
        ];
    }
}
