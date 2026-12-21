<?php

declare(strict_types=1);

use Energetic\M2Energetic\Model\MySqlComments;
use Energetic\M2Energetic\Traits\SqlTrait;
use PHPUnit\Framework\TestCase;

final class SqlTraitTest extends TestCase
{
    public function testItAllowsRegularSql()
    {
        $subject = $this->createSubject();

        $this->assertTrue($subject->isCacheable('SELECT * FROM catalog_product_entity'));
    }

    public function testItRejectsShowStatements()
    {
        $subject = $this->createSubject();

        $this->assertFalse($subject->isCacheable('SHOW TABLES'));
        $this->assertFalse($subject->isCacheable(" \n\tSHOW VARIABLES"));
        $this->assertFalse($subject->isCacheable('show status'));
    }

    public function testItRejectsUncacheableSubstringsOutsideTestMode()
    {
        $subject = $this->createSubject();

        $cases = [
            'SELECT @@session.sql_mode',
            'SELECT @@GLOBAL.time_zone',
            'SELECT @@version',
            'SELECT `tsv`.`value` FROM `eav_attribute_option`',
        ];

        foreach ($cases as $index => $sql) {
            $this->assertFalse(
                $subject->isCacheable($sql),
                sprintf('SQL with uncacheable substring should be rejected #%d', $index)
            );
        }
    }

    public function testItIgnoresUncacheableSubstringsInTestMode()
    {
        $subject = $this->createSubject();

        $this->assertTrue($subject->isCacheable('SELECT @@session.sql_mode', false, true));
    }

    public function testItAllowsWeeeMinPriceSql()
    {
        $subject = $this->createSubject();

        $this->assertTrue($subject->isCacheable('SELECT weee_min_price FROM catalog_product_index_price'));
    }

    public function testTestModeStillRejectsShowStatements()
    {
        $subject = $this->createSubject();

        $this->assertFalse($subject->isCacheable('SHOW TABLES', false, true));
    }

    public function testItCanStripCommentsBeforeCheckingSql()
    {
        $subject = $this->createSubject();

        $this->assertTrue(
            $subject->isCacheable('/* hidden */ SHOW TABLES', false),
            'without comment stripping, leading block comment hides SHOW'
        );
        $this->assertFalse(
            $subject->isCacheable('/* hidden */ SHOW TABLES', true),
            'with comment stripping, SHOW is rejected'
        );
    }

    public function testItCanStripUncacheableSubstringsFromComments()
    {
        $subject = $this->createSubject();
        $sql = 'SELECT * FROM catalog_product_entity /* @@session in comment */';

        $this->assertFalse($subject->isCacheable($sql, false));
        $this->assertTrue($subject->isCacheable($sql, true));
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

    public function isCacheable($sql, $stripComments = false, $isInTest = false)
    {
        return $this->isCacheableSql($sql, $stripComments, $isInTest);
    }
}
