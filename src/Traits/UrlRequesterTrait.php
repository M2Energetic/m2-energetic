<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Traits;

use PCODE\M2Energetic\Api\ConfigMetadataInterface;
use PCODE\M2Energetic\Api\UrlRequesterMetadataInterface;
use PCODE\M2Energetic\Traits\DeferredDependenciesTrait;

trait UrlRequesterTrait
{
    use DeferredDependenciesTrait;

    /**
     * @var string
     */
    private $cachedHeaderName = null;

    /**
     * @return string
     */
    private function getEnergeticHeaderName()
    {
        if (null === $this->cachedHeaderName) {
            $cryptKey = $this->energeticConfigProvider->getConfig(ConfigMetadataInterface::CRYPT_KEY);

            // md5() here is not for cryptographic use.
            // phpcs:disable Magento2.Security.InsecureFunction
            $this->cachedHeaderName = UrlRequesterMetadataInterface::HEADER_NAME_PREFIX
                . substr(md5($cryptKey), 0, 10);
            // phpcs:enable Magento2.Security.InsecureFunction
        }

        return $this->cachedHeaderName;
    }

    /**
     * @param string $header
     *
     * @return array
     */
    private function parseEnergeticHeader($header)
    {
        $fields = explode(';', $header);

        $result = [];
        foreach ($fields as $field) {
            $fieldParts = explode(':', $field);

            $fieldName = trim($fieldParts[0]);
            if (!in_array($fieldName, UrlRequesterMetadataInterface::HEADER_FIELDS)) {
                continue;
            }
            $fieldValue = substr(trim($fieldParts[1]), 0, 64);

            if (UrlRequesterMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH === $fieldName) {
                $fieldValue = $fieldValue === 'true';
            }
            $result[$fieldName] = $fieldValue;
        }

        return $result;
    }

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
            UrlRequesterMetadataInterface::HEADER_FIELD_MODE,
            $mode,
            UrlRequesterMetadataInterface::HEADER_FIELD_FULL_ACTION_NAME,
            $fullActionName,
            UrlRequesterMetadataInterface::HEADER_FIELD_SESSION_ID,
            $sessionId,
            UrlRequesterMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH,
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
