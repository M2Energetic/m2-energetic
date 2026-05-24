<?php

declare(strict_types=1);

use PCODE\M2Energetic\Model\MySqlComments;
use PCODE\M2Energetic\Traits\SqlTrait;
use PHPUnit\Framework\TestCase;

final class SqlTraitTest extends TestCase
{
    public function testItAllowsRegularSql()
    {
        $subject = $this->createSubject();

        $this->assertTrue($subject->isOptimizable('SELECT * FROM catalog_product_entity'));
    }

    public function testItRejectsShowStatements()
    {
        $subject = $this->createSubject();

        $this->assertFalse($subject->isOptimizable('SHOW TABLES'));
        $this->assertFalse($subject->isOptimizable(" \n\tSHOW VARIABLES"));
        $this->assertFalse($subject->isOptimizable('show status'));
    }

    public function testItRejectsUnoptimizableSubstringsOutsideTestMode()
    {
        $subject = $this->createSubject();

        $cases = [
            'SELECT @@session.sql_mode',
            'SELECT @@GLOBAL.time_zone',
            'SELECT @@version',
            'SELECT `tsv`.`value` FROM `eav_attribute_option`',
            'SELECT weee_min_price FROM catalog_product_index_price',
        ];

        foreach ($cases as $index => $sql) {
            $this->assertFalse(
                $subject->isOptimizable($sql),
                sprintf('SQL with unoptimizable substring should be rejected #%d', $index)
            );
        }
    }

    public function testItIgnoresUnoptimizableSubstringsInTestMode()
    {
        $subject = $this->createSubject();

        $this->assertTrue($subject->isOptimizable('SELECT @@session.sql_mode', false, true));
    }

    public function testTestModeStillRejectsShowStatements()
    {
        $subject = $this->createSubject();

        $this->assertFalse($subject->isOptimizable('SHOW TABLES', false, true));
    }

    public function testItCanStripCommentsBeforeCheckingSql()
    {
        $subject = $this->createSubject();

        $this->assertTrue(
            $subject->isOptimizable('/* hidden */ SHOW TABLES', false),
            'without comment stripping, leading block comment hides SHOW'
        );
        $this->assertFalse(
            $subject->isOptimizable('/* hidden */ SHOW TABLES', true),
            'with comment stripping, SHOW is rejected'
        );
    }

    public function testItCanStripUnoptimizableSubstringsFromComments()
    {
        $subject = $this->createSubject();
        $sql = 'SELECT * FROM catalog_product_entity /* @@session in comment */';

        $this->assertFalse($subject->isOptimizable($sql, false));
        $this->assertTrue($subject->isOptimizable($sql, true));
    }

    private function createSubject()
    {
        return new SqlTraitTestSubject(new MySqlComments());
    }
}

final class SqlTraitTestSubject
{
    use SqlTrait;

    /**
     * @var MySqlComments
     */
    private $mySqlComments;

    public function __construct(MySqlComments $mySqlComments)
    {
        $this->mySqlComments = $mySqlComments;
    }

    public function isOptimizable($sql, $stripComments = false, $isInTest = false)
    {
        return $this->isOptimizableSql($sql, $stripComments, $isInTest);
    }
}
