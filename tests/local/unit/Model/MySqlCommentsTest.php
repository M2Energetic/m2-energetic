<?php

declare(strict_types=1);

use Energetic\M2Energetic\Model\MySqlComments;
use PHPUnit\Framework\TestCase;

final class MySqlCommentsTest extends TestCase
{
    public function testStripCommentsRemovesMysqlComments()
    {
        $cases = [
            [
                'SELECT 1',
                'SELECT 1',
            ],
            [
                "-- comment at the top\nSELECT 1\nFROM dual",
                "\nSELECT 1\nFROM dual",
            ],
            [
                "SELECT 1\n-- comment in the middle\nFROM dual",
                "SELECT 1\n\nFROM dual",
            ],
            [
                "SELECT 1\nFROM dual\n-- comment at bottom",
                "SELECT 1\nFROM dual\n",
            ],
            [
                "SELECT 1# inline comment\nFROM dual",
                "SELECT 1\nFROM dual",
            ],
            [
                "SELECT 1-- inline comment\nFROM dual",
                "SELECT 1\nFROM dual",
            ],
            [
                "SELECT 1--\nFROM dual",
                "SELECT 1\nFROM dual",
            ],
            [
                'SELECT 1 -- inline comment',
                'SELECT 1 ',
            ],
            [
                'SELECT 1 /* block comment */ FROM dual',
                'SELECT 1   FROM dual',
            ],
            [
                'SELECT /* one */ 1 /* two */',
                'SELECT   1  ',
            ],
            [
                'SELECT 1 /* unterminated',
                'SELECT 1  ',
            ],
        ];

        $this->assertStripCommentsCases($cases, 'strip_comments removes MySQL comments');
    }

    public function testStripCommentsKeepsNonCommentDoubleDash()
    {
        $cases = [
            [
                'SELECT 1--2',
                'SELECT 1--2',
            ],
            [
                'SELECT 1--comment',
                'SELECT 1--comment',
            ],
            [
                'SELECT - - 1',
                'SELECT - - 1',
            ],
        ];

        $this->assertStripCommentsCases($cases, 'strip_comments keeps non-comment double dash');
    }

    public function testStripCommentsIgnoresCommentMarkersInsideQuotes()
    {
        $cases = [
            [
                "SELECT '# not a comment'",
                "SELECT '# not a comment'",
            ],
            [
                'SELECT "-- not a comment"',
                'SELECT "-- not a comment"',
            ],
            [
                "SELECT '/* not a comment */'",
                "SELECT '/* not a comment */'",
            ],
            [
                'SELECT "/* not a comment */"',
                'SELECT "/* not a comment */"',
            ],
            [
                'SELECT `column#name`, `column--name`, `column/*name*/` FROM t',
                'SELECT `column#name`, `column--name`, `column/*name*/` FROM t',
            ],
            [
                "SELECT 'it''s # not a comment'-- real comment\nFROM t",
                "SELECT 'it''s # not a comment'\nFROM t",
            ],
            [
                'SELECT "a ""quoted"" # value"# real comment' . "\nFROM t",
                'SELECT "a ""quoted"" # value"' . "\nFROM t",
            ],
        ];

        $this->assertStripCommentsCases($cases, 'strip_comments ignores comment markers inside quotes');
    }

    public function testStripCommentsHandlesJsonExtract()
    {
        $longJsonDocument = $this->longJsonDocument();
        $cases = [
            [
                "SELECT JSON_EXTRACT('[10, 20, [30, 40]]', '$[2][*]');",
                "SELECT JSON_EXTRACT('[10, 20, [30, 40]]', '$[2][*]');",
            ],
            [
                "SELECT JSON_EXTRACT(\n"
                    . "  '[10, 20, [30, 40]]', -- JSON document\n"
                    . "  '$[2][*]' # wildcard path\n"
                    . ');',
                "SELECT JSON_EXTRACT(\n"
                    . "  '[10, 20, [30, 40]]', \n"
                    . "  '$[2][*]' \n"
                    . ');',
            ],
            [
                "SELECT\n"
                    . "  JSON_EXTRACT(\n"
                    . "    /* JSON document has a nested array */\n"
                    . "    '[10, 20, [30, 40]]',\n"
                    . "    '$[2][*]' /* return every value from the nested array */\n"
                    . '  ) AS extracted_values;',
                "SELECT\n"
                    . "  JSON_EXTRACT(\n"
                    . "     \n"
                    . "    '[10, 20, [30, 40]]',\n"
                    . "    '$[2][*]'  \n"
                    . '  ) AS extracted_values;',
            ],
            [
                'SELECT JSON_EXTRACT(\'["/* not a comment */", "-- not a comment", "# not a comment"]\', '
                    . "'$[2]'"
                    . ');',
                'SELECT JSON_EXTRACT(\'["/* not a comment */", "-- not a comment", "# not a comment"]\', '
                    . "'$[2]'"
                    . ');',
            ],
            [
                'SELECT JSON_EXTRACT(\'{"items--active":[{"kind--suffix":"value--text"}]}\', '
                    . '\'$."items--active"[0]."kind--suffix"\''
                    . ');',
                'SELECT JSON_EXTRACT(\'{"items--active":[{"kind--suffix":"value--text"}]}\', '
                    . '\'$."items--active"[0]."kind--suffix"\''
                    . ');',
            ],
            [
                "SELECT JSON_EXTRACT('{$longJsonDocument}', '$[1].payload.path') /* remove after long JSON */;",
                "SELECT JSON_EXTRACT('{$longJsonDocument}', '$[1].payload.path')  ;",
            ],
        ];

        $this->assertStripCommentsCases($cases, 'strip_comments handles JSON_EXTRACT');
    }

    public function testStripCommentsHandlesJsonBackslashEscapes()
    {
        $subject = $this->createSubject();
        $sql = implode("\n", [
            'SELECT JSON_EXTRACT(\'{"text":"it\\\'# stripped when backslash does not escape quotes"}\', \'$.text\')',
            'FROM dual',
        ]);

        $this->assertSame(
            $sql,
            $subject->stripComments($sql),
            'strip_comments keeps JSON backslash escape by default'
        );

        $this->assertSame(
            implode("\n", [
                'SELECT JSON_EXTRACT(\'{"text":"it\\\'',
                'FROM dual',
            ]),
            $subject->stripComments($sql, true),
            'strip_comments respects no_backslash_escapes with JSON'
        );
    }

    public function testStripCommentsPreservesCrlfAfterLineComments()
    {
        $subject = $this->createSubject();
        $crlf = "\r\n";
        $sql = "SELECT 1# inline comment{$crlf}FROM dual";

        $this->assertSame(
            "SELECT 1{$crlf}FROM dual",
            $subject->stripComments($sql),
            'strip_comments preserves CRLF after line comments'
        );
    }

    public function testStripCommentsHandlesNoBackslashEscapes()
    {
        $subject = $this->createSubject();
        $sql = "SELECT '\\'# stripped when backslash does not escape quotes\nFROM dual";

        $this->assertSame(
            $sql,
            $subject->stripComments($sql),
            'strip_comments keeps backslash escape by default'
        );

        $this->assertSame(
            "SELECT '\\'\nFROM dual",
            $subject->stripComments($sql, true),
            'strip_comments respects no_backslash_escapes'
        );
    }

    private function assertStripCommentsCases(array $cases, string $label)
    {
        $subject = $this->createSubject();

        foreach ($cases as $index => $case) {
            $this->assertSame(
                $case[1],
                $subject->stripComments($case[0]),
                sprintf('%s #%d', $label, $index)
            );
        }
    }

    private function createSubject()
    {
        return new MySqlComments();
    }

    private function longJsonDocument()
    {
        return implode('', [
            '[{"id":1,"slug":"alpha--beta","text":"hash # and block /* stay */"},',
            '{"id":2,"payload":{"items":[10,20,[30,40]],"path":"$[2][*]"}},',
            '{"id":3,"description":"this is a deliberately long JSON string with ',
            'comment-like markers --without-space and /* inside the value */"}]',
        ]);
    }
}
