<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Traits;

use Energetic\M2Energetic\Api\ConfigMetadataInterface;
use Energetic\M2Energetic\Api\EnergeticHeaderMetadataInterface;

trait EnergeticHeaderTrait
{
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
            $this->cachedHeaderName = EnergeticHeaderMetadataInterface::HEADER_NAME_PREFIX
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
        $allowedFields = $this->getAllowedEnergeticHeaderFields();
        foreach ($fields as $field) {
            $fieldParts = explode(':', $field);

            $fieldName = trim($fieldParts[0]);
            if (!in_array($fieldName, $allowedFields)) {
                continue;
            }
            $fieldValue = substr(trim($fieldParts[1]), 0, 64);

            if (EnergeticHeaderMetadataInterface::HEADER_FIELD_IS_INTERNAL_REFRESH === $fieldName) {
                $fieldValue = $fieldValue === 'true';
            }
            $result[$fieldName] = $fieldValue;
        }

        return $result;
    }

    public function getAllowedEnergeticHeaderFields()
    {
        return EnergeticHeaderMetadataInterface::HEADER_FIELDS;
    }
}
