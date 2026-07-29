<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Plugin;

use DateTime;
use DateTimeZone;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Stdlib\DateTime\Timezone;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry;
use PCODE\M2Energetic\Traits\CollectTrait;

class DeterministicScopeDatePlugin
{
    use CollectTrait;

    private const DEFAULT_TIMEZONE_PATH = 'general/locale/timezone';
    private const SCOPE_TYPE = 'store';

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var Registry
     */
    private $energeticRegistry;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        Registry $energeticRegistry
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->energeticRegistry = $energeticRegistry;
    }

    /**
     * @param Timezone $subject
     * @param DateTime $result
     * @param mixed $scope
     * @param string|integer|DateTime|array|null $date
     * @param boolean $includeTime
     *
     * @return DateTime
     */
    public function afterScopeDate(
        $subject,
        $result,
        $scope = null,
        $date = null,
        $includeTime = false
    ) {
        if (!$this->isCollect()) {
            return $result;
        }

        if (null !== $date || false !== $includeTime) {
            return $result;
        }

        $requestAttributes = $this
            ->energeticRegistry
            ->get(RegistryMetadataInterface::REQUEST_ATTRIBUTES) ?? null;
        if (!$requestAttributes) {
            return $result;
        }

        $timezone = $this->scopeConfig->getValue(
            self::DEFAULT_TIMEZONE_PATH,
            self::SCOPE_TYPE,
            $scope
        );
        $date = new DateTime(
            $requestAttributes['date'],
            new DateTimeZone($timezone)
        );
        $date->setTime(0, 0, 0);

        return $date;
    }
}
