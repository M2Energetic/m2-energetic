<?php

declare(strict_types=1);

namespace Magento\Customer\Api\Data {
    interface CustomerInterface
    {
        public const EMAIL = 'email';
    }
}

namespace Magento\Customer\Model {
    class Session
    {
        /**
         * @var bool
         */
        private $isLoggedIn;

        /**
         * @var int|null
         */
        private $customerId;

        /**
         * @var int|null
         */
        private $customerGroupId;

        public function __construct($isLoggedIn, $customerId, $customerGroupId)
        {
            $this->isLoggedIn = $isLoggedIn;
            $this->customerId = $customerId;
            $this->customerGroupId = $customerGroupId;
        }

        public function isLoggedIn()
        {
            return $this->isLoggedIn;
        }

        public function getCustomerId()
        {
            return $this->customerId;
        }

        public function getCustomerGroupId()
        {
            return $this->customerGroupId;
        }
    }
}

namespace Magento\Framework\App {
    class ResourceConnection
    {
        /**
         * @var object
         */
        private $connection;

        public function __construct($connection)
        {
            $this->connection = $connection;
        }

        public function getConnection()
        {
            return $this->connection;
        }
    }
}

namespace Magento\Framework\EntityManager {
    class MetadataPool
    {
        /**
         * @var object
         */
        private $metadata;

        /**
         * @var string|null
         */
        public $lastEntityType;

        public function __construct($metadata)
        {
            $this->metadata = $metadata;
        }

        public function getMetadata($entityType)
        {
            $this->lastEntityType = $entityType;

            return $this->metadata;
        }
    }
}

namespace {
    use Magento\Customer\Api\Data\CustomerInterface;
    use Magento\Customer\Model\Session as CustomerSession;
    use Magento\Framework\App\ResourceConnection;
    use Magento\Framework\EntityManager\MetadataPool;
    use Energetic\M2Energetic\Api\RegistryMetadataInterface;
    use Energetic\M2Energetic\Model\Registry;
    use Energetic\M2Energetic\Model\Util\Sql as SqlUtil;
    use Energetic\M2Energetic\Provider\ConfigProvider;
    use Energetic\M2EnergeticCollector\Provider\CurrentCustomerProvider;
    use PHPUnit\Framework\TestCase;

    final class CurrentCustomerProviderTest extends TestCase
    {
        public function testProvideReadsCustomerEmailUsingEntityMetadata()
        {
            $registry = $this->createCollectRegistry();
            $metadata = new CurrentCustomerProviderTestMetadata(
                'resolved_customer_entity',
                'resolved_customer_id'
            );
            $metadataPool = new MetadataPool($metadata);
            $connection = new CurrentCustomerProviderTestConnection('customer@example.test');

            $subject = new CurrentCustomerProvider(
                new CustomerSession(true, 123, 7),
                new ResourceConnection($connection),
                $metadataPool,
                $registry,
                $this->createConfigProvider(),
                new SqlUtil()
            );

            $result = $subject->provide();

            $this->assertSame(
                [
                    'entity_id' => 123,
                    'customer_group_id' => 7,
                    'email' => 'customer@example.test',
                ],
                $result
            );
            $this->assertSame(CustomerInterface::class, $metadataPool->lastEntityType);
            $this->assertSame(
                'SELECT email FROM resolved_customer_entity WHERE resolved_customer_id = :entity_id'
                    . ' -- initiator: M2Energetic CurrentCustomerProvider',
                $connection->lastSql
            );
            $this->assertSame([':entity_id' => 123], $connection->lastBind);
            $this->assertFalse($registry->get(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY));
        }

        private function createCollectRegistry()
        {
            $registry = new Registry();
            $registry->set(RegistryMetadataInterface::IS_COLLECT, true);

            return $registry;
        }

        private function createConfigProvider()
        {
            $reflection = new \ReflectionClass(ConfigProvider::class);

            return $reflection->newInstanceWithoutConstructor();
        }
    }

    final class CurrentCustomerProviderTestConnection
    {
        /**
         * @var string|null
         */
        public $lastSql;

        /**
         * @var array|null
         */
        public $lastBind;

        /**
         * @var string|false
         */
        private $fetchOneResult;

        public function __construct($fetchOneResult)
        {
            $this->fetchOneResult = $fetchOneResult;
        }

        public function select()
        {
            return new CurrentCustomerProviderTestSelect();
        }

        public function fetchOne($sql, array $bind = [])
        {
            $this->lastSql = (string) $sql;
            $this->lastBind = $bind;

            return $this->fetchOneResult;
        }
    }

    final class CurrentCustomerProviderTestSelect
    {
        /**
         * @var string|null
         */
        private $table;

        /**
         * @var string[]
         */
        private $columns = [];

        /**
         * @var string|null
         */
        private $where;

        public function from($table, array $columns)
        {
            $this->table = $table;
            $this->columns = array_values($columns);

            return $this;
        }

        public function where($where)
        {
            $this->where = $where;

            return $this;
        }

        public function __toString()
        {
            return sprintf(
                'SELECT %s FROM %s WHERE %s',
                implode(', ', $this->columns),
                $this->table,
                $this->where
            );
        }
    }

    final class CurrentCustomerProviderTestMetadata
    {
        /**
         * @var string
         */
        private $entityTable;

        /**
         * @var string
         */
        private $identifierField;

        public function __construct($entityTable, $identifierField)
        {
            $this->entityTable = $entityTable;
            $this->identifierField = $identifierField;
        }

        public function getEntityTable()
        {
            return $this->entityTable;
        }

        public function getIdentifierField()
        {
            return $this->identifierField;
        }
    }
}
