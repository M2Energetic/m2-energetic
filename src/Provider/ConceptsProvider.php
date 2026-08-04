<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PCODE\M2Energetic\Api\ConceptDTOInterface;
use PCODE\M2Energetic\Api\ConceptProviderInterface;
use PCODE\M2Energetic\Api\RegistryMetadataInterface;
use PCODE\M2Energetic\Model\Registry as EnergeticRegistry;
use PCODE\M2Energetic\Model\Util\Sql as EnergeticSqlUtil;
use PCODE\M2Energetic\Traits\CollectTrait;
// use PCODE\M2Energetic\Traits\DeferredDependenciesTrait; // TODO: remove

class ConceptsProvider
{
    use CollectTrait;
    // use DeferredDependenciesTrait; // TODO: remove

    /**
     * @var ResourceConnection
     */
    private $resourceConnection;

    /**
     * @var EnergeticRegistry
     */
    private $energeticRegistry;

    /**
     * @var EnergeticSqlUtil
     */
    private $energeticSqlUtil;

    /**
     * @var ConceptProviderInterface[]
     */
    private $pool;

    public function __construct(
        ResourceConnection $resourceConnection,
        EnergeticRegistry $energeticRegistry,
        EnergeticSqlUtil $energeticSqlUtil,
        array $pool
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->energeticRegistry = $energeticRegistry;
        $this->energeticSqlUtil = $energeticSqlUtil;
        $this->pool = $pool;

        // phpcs:disable Magento2.Security.InsecureFunction.Found
        assert(
            $this->isCollect(),
            'Should only be used when collect'
        );
        // phpcs:enable Magento2.Security.InsecureFunction.Found
    }

    /**
     * @param string $tablePrefix
     * @param int $currentWebsiteId
     * @param int $currentStoreId
     * @param int|null $currentCustomerId
     * @param int|null $currentProductId
     *
     * @return ConceptDTOInterface[]
     */
    public function provide(
        $tablePrefix,
        $currentWebsiteId,
        $currentStoreId,
        $currentCustomerId,
        $currentProductId
    ) {
        $result = [];

        $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, true);
        try {
            $connection = $this->resourceConnection->getConnection();

            foreach ($this->pool as $provider) {
                $concept = $provider->provide();

                $sql = str_replace(
                    '%[table_prefix]',
                    $tablePrefix,
                    $concept->getSqlTemplate()
                );

                $sql = $this->energeticSqlUtil->normalizeEnergeticSql(
                    $sql,
                    'ConceptsProvider'
                );

                $bind = $this->buildBindValues(
                    $concept->getBindVariables(),
                    $currentWebsiteId,
                    $currentStoreId,
                    $currentCustomerId,
                    $currentProductId
                );

                $value = $this->fetchConceptValue(
                    $connection,
                    $sql,
                    $bind,
                    $concept->getResultType()
                );

                $concept->setValue($value);

                $result[] = $concept;
            }
        } finally {
            $this->energeticRegistry->set(RegistryMetadataInterface::INSIDE_ENERGETIC_QUERY, false);
        }

        return $result;
    }

    /**
     * @param string[] $bindVariables
     * @param int $currentWebsiteId
     * @param int $currentStoreId
     * @param int|null $currentCustomerId
     * @param int|null $currentProductId
     *
     * @return array<string, int|null>
     */
    private function buildBindValues(
        $bindVariables,
        $currentWebsiteId,
        $currentStoreId,
        $currentCustomerId,
        $currentProductId
    ): array {
        $contextValues = [
            'current_website_id' => $currentWebsiteId,
            'current_store_id' => $currentStoreId,
            'current_customer_id' => $currentCustomerId,
            'current_product_id' => $currentProductId,
        ];

        $bind = [];
        foreach ($bindVariables as $var) {
            if (array_key_exists($var, $contextValues)) {
                $bind[$var] = $contextValues[$var];
            } else {
                throw new LocalizedException(
                    __('Unknown bind variable: %1', $var)
                );
            }
        }

        return $bind;
    }

    /**
     * @param AdapterInterface $connection
     * @param string $sql
     * @param array<string, int|null> $bind
     * @param string $resultType
     *
     * @return mixed
     */
    private function fetchConceptValue(
        AdapterInterface $connection,
        string $sql,
        array $bind,
        string $resultType
    ) {
        if ($resultType === ConceptDTOInterface::RESULT_TYPE_SINGLE) {
            return $connection->fetchOne($sql, $bind);
        }

        return $connection->fetchAll($sql, $bind);
    }
}
