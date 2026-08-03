<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Provider\Concepts;

use PCODE\M2Energetic\Api\ConceptDTOInterface;
use PCODE\M2Energetic\Api\ConceptDTOInterfaceFactory;
use PCODE\M2Energetic\Api\ConceptProviderInterface;

class AnyCurrentThemeId implements ConceptProviderInterface
{
    /**
     * @var ConceptDTOInterfaceFactory
     */
    private $conceptDTOInterfaceFactory;

    public function __construct(
        ConceptDTOInterfaceFactory $conceptDTOInterfaceFactory
    ) {
        $this->conceptDTOInterfaceFactory = $conceptDTOInterfaceFactory;
    }

    /**
     * @return ConceptDTOInterface
     */
    public function provide()
    {
        return $this->conceptDTOInterfaceFactory->create(
            [
                'tableName' => 'any',
                'columnName' => 'current_theme_id',
                'sqlTemplate' => <<<SQL
SELECT value
FROM %[table_prefix]core_config_data
WHERE path = 'design/theme/theme_id'
  AND (
       (scope = 'stores'   AND scope_id = :current_store_id)
    OR (scope = 'websites' AND scope_id = :current_website_id)
    OR (scope = 'default'  AND scope_id = 0)
  )
ORDER BY CASE scope
    WHEN 'stores'   THEN 1
    WHEN 'websites' THEN 2
    WHEN 'default'  THEN 3
END
LIMIT 1
SQL
                ,
                'bindVariables' => [
                    'current_website_id',
                    'current_store_id',
                ],
                'resultType' => ConceptDTOInterface::RESULT_TYPE_SINGLE,
            ]
        );
    }
}
