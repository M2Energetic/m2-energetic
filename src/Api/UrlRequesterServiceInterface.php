<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface UrlRequesterServiceInterface
{
    /**
     * @param int $storeId
     * @param string $path
     * @param string $fullActionName
     * @param int|null $customerId
     * @param bool $isColdRequest
     * @param bool $isInternalRefresh
     * @param bool $isDebug
     *
     * @return array
     */
    public function execute(
        $storeId,
        $path,
        $fullActionName,
        $customerId = null,
        $isColdRequest = false,
        $isInternalRefresh = false,
        $isDebug = false
    );
}
