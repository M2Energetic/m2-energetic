<?php

declare(strict_types=1);

namespace Energetic\M2Energetic\Model;

class MySqlComments
{
    // used in normal flow - not deferrable

    public function stripComments(
        string $sql,
        bool $no_backslash_escapes = false
    ): string {
        if (!$this->mayContainComment($sql)) {
            return $sql;
        }

        $out = [];
        $i = 0;
        $n = strlen($sql);

        // Constants inlined for performance.
        $NORMAL = 0;
        $SINGLE = 1;
        $DOUBLE = 2;
        $BACKTICK = 3;

        $state = $NORMAL;

        while ($i < $n) {
            if ($state === $NORMAL) {
                $next_special = $n;

                $pos = strpos($sql, "'", $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                $pos = strpos($sql, '"', $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                $pos = strpos($sql, "`", $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                $pos = strpos($sql, "#", $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                $pos = strpos($sql, "--", $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                $pos = strpos($sql, "/*", $i);
                if ($pos !== false && $pos < $next_special) {
                    $next_special = $pos;
                }

                if ($next_special > $i) {
                    $out[] = substr($sql, $i, $next_special - $i);
                    $i = $next_special;

                    if ($i >= $n) {
                        break;
                    }
                }

                $c = $sql[$i];

                if ($c === "'") {
                    $state = $SINGLE;
                    $out[] = $c;
                    $i += 1;
                    continue;
                }

                if ($c === '"') {
                    $state = $DOUBLE;
                    $out[] = $c;
                    $i += 1;
                    continue;
                }

                if ($c === "`") {
                    $state = $BACKTICK;
                    $out[] = $c;
                    $i += 1;
                    continue;
                }

                // # comment until line end
                if ($c === "#") {
                    $cr = strpos($sql, "\r", $i);
                    $lf = strpos($sql, "\n", $i);

                    if ($cr === false) {
                        $i = $lf !== false ? $lf : $n;
                    } elseif ($lf === false) {
                        $i = $cr;
                    } else {
                        $i = $cr < $lf ? $cr : $lf;
                    }

                    continue;
                }

                // -- comment until line end, MySQL-style
                if ($c === "-" && $i + 1 < $n && $sql[$i + 1] === "-") {
                    $after_i = $i + 2;

                    if ($after_i >= $n || ctype_space($sql[$after_i])) {
                        $cr = strpos($sql, "\r", $after_i);
                        $lf = strpos($sql, "\n", $after_i);

                        if ($cr === false) {
                            $i = $lf !== false ? $lf : $n;
                        } elseif ($lf === false) {
                            $i = $cr;
                        } else {
                            $i = $cr < $lf ? $cr : $lf;
                        }

                        continue;
                    }
                }

                // /* block comment */
                if ($c === "/" && $i + 1 < $n && $sql[$i + 1] === "*") {
                    $end = strpos($sql, "*/", $i + 2);
                    $i = $end !== false ? $end + 2 : $n;
                    $out[] = " ";
                    continue;
                }

                $out[] = $c;
                $i += 1;
                continue;
            }

            $c = $sql[$i];

            if ($state === $SINGLE) {
                $out[] = $c;

                if (!$no_backslash_escapes && $c === "\\" && $i + 1 < $n) {
                    $out[] = $sql[$i + 1];
                    $i += 2;
                    continue;
                }

                if ($c === "'" && $i + 1 < $n && $sql[$i + 1] === "'") {
                    $out[] = $sql[$i + 1];
                    $i += 2;
                    continue;
                }

                if ($c === "'") {
                    $state = $NORMAL;
                }

                $i += 1;
                continue;
            }

            if ($state === $DOUBLE) {
                $out[] = $c;

                if (!$no_backslash_escapes && $c === "\\" && $i + 1 < $n) {
                    $out[] = $sql[$i + 1];
                    $i += 2;
                    continue;
                }

                if ($c === '"' && $i + 1 < $n && $sql[$i + 1] === '"') {
                    $out[] = $sql[$i + 1];
                    $i += 2;
                    continue;
                }

                if ($c === '"') {
                    $state = $NORMAL;
                }

                $i += 1;
                continue;
            }

            if ($state === $BACKTICK) {
                $out[] = $c;

                if ($c === "`" && $i + 1 < $n && $sql[$i + 1] === "`") {
                    $out[] = $sql[$i + 1];
                    $i += 2;
                    continue;
                }

                if ($c === "`") {
                    $state = $NORMAL;
                }

                $i += 1;
                continue;
            }
        }

        return implode("", $out);
    }

    private function mayContainComment(string $sql): bool
    {
        return strpos($sql, "/*") !== false
            || strpos($sql, "--") !== false
            || strpos($sql, "#") !== false;
    }
}
