<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model\ResourceModel\Type\Db\Pdo;

use Magento\Framework\Model\ResourceModel\Type\Db\Pdo\Mysql as CoreMysql;
use Energetic\M2Energetic\Model\DB\Adapter\Pdo\Mysql as MysqlAdapter;

class Mysql extends CoreMysql
{
    // used in normal flow - not deferrable

    /**
     * @return string
     */
    protected function getDbConnectionClassName()
    {
        return MysqlAdapter::class;
    }
}
