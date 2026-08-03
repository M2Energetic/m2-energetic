<?php

declare(strict_types=1);

namespace PCODE\M2Energetic\Api;

interface ConceptDTOInterface
{
    public const RESULT_TYPE_SINGLE = 'single';
    public const RESULT_TYPE_MULTIPLE = 'multiple';

    public function __construct(
        string $tableName,
        string $columnName,
        string $sqlTemplate,
        array $bindVariables,
        string $resultType
    );

    /**
     * @return string
     */
    public function getTableName();

    /**
     * @return string
     */
    public function getColumnName();

    /**
     * @return string
     */
    public function getSqlTemplate();

    /**
     * @return array
     */
    public function getBindVariables();

    /**
     * @return string
     */
    public function getResultType();

    /**
     * @param mixed $value
     */
    public function setValue($value);

    /**
     * @return mixed
     */
    public function getValue();

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
