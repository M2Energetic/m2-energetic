<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider\Payload;

use Magento\Store\Api\Data\StoreInterface;

class BasePayloadProvider
{
    // used in normal flow - not deferrable

    /**
     * @param array $mysqlConnectionConfig
     * @param StoreInterface $store
     *
     * @return array
     */
    public function provide(
        $mysqlConnectionConfig,
        $store
    ) {
        return [
            'mysql_connection' => sprintf(
                '%s:%s@tcp(%s:%s)/%s',
                $mysqlConnectionConfig['username'],
                $mysqlConnectionConfig['password'],
                $mysqlConnectionConfig['host'],
                $mysqlConnectionConfig['port'],
                $mysqlConnectionConfig['dbname']
            ), // required
            'table_prefix' => $mysqlConnectionConfig['table_prefix'], // required
            'store_id' => (int) $store->getId(), // required
        ];
    }
}
