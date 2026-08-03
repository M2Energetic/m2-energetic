<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Model;

use PCODE\M2Energetic\Api\ConceptDTOInterface;

class ConceptDTO implements ConceptDTOInterface
{
    /**
     * @var string
     */
    private $tableName;

    /**
     * @var string
     */
    private $columnName;

    /**
     * @var string
     */
    private $sqlTemplate;

    /**
     * @var array
     */
    private $bindVariables;

    /**
     * @var string
     */
    private $resultType;

    /**
     * @var mixed
     */
    private $value;

    public function __construct(
        string $tableName,
        string $columnName,
        string $sqlTemplate,
        array $bindVariables,
        string $resultType
    ) {
        $this->tableName = $tableName;
        $this->columnName = $columnName;
        $this->sqlTemplate = $sqlTemplate;
        $this->bindVariables = $bindVariables;
        $this->resultType = $resultType;
    }

    /**
     * @return string
     */
    public function getTableName()
    {
        return $this->tableName;
    }

    /**
     * @return string
     */
    public function getColumnName()
    {
        return $this->columnName;
    }

    /**
     * @return string
     */
    public function getSqlTemplate()
    {
        return $this->sqlTemplate;
    }

    /**
     * @return array
     */
    public function getBindVariables()
    {
        return $this->bindVariables;
    }

    /**
     * @return string
     */
    public function getResultType()
    {
        return $this->resultType;
    }

    /**
     * @param mixed $value
     */
    public function setValue($value)
    {
        $this->value = $value;
    }

    /**
     * @return mixed
     */
    public function getValue()
    {
        return $this->value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'table_name' => $this->tableName,
            'column_name' => $this->columnName,
            'sql_template' => $this->sqlTemplate,
            'bind_variables' => $this->bindVariables,
            'result_type' => $this->resultType,
            'value' => $this->value,
        ];
    }
}
