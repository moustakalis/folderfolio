<?php

namespace FolderFolio\Tests\Integration\Security;

/**
 * Reads a query the way MySQL does, far enough to say **where in it** a piece
 * of text ended up: inside a quoted string, inside a backticked name, or in
 * the open — which is where text is SQL.
 *
 * The audit's SQL tests send one marked, hostile value through every door and
 * then ask this of every query that ran. A value that was bound sits wholly
 * inside one string, its quotes and backslashes escaped. A value that was
 * glued in ends its string early, and its tail is found in the open.
 *
 * Not a parser: it knows quotes, backticks, backslash escapes, doubled quotes
 * and the three comment forms, which is everything that decides where a
 * string ends.
 */
final class SqlText
{
    /** A value no sanitiser welcomes: both quotes, a backslash, a backtick, a statement end, a comment, format specifiers, both LIKE wildcards. */
    public const HOSTILE = "zqa'\"\\`;-- %s%1\$s%d zq%l_k zqc";

    /** What stays of it wherever it lands, front and back. */
    public const MARKS = ['zqa', 'zqc'];

    /**
     * @return list<array{0: 'code'|'string'|'name'|'comment', 1: string, 2: bool, 3: bool}> each piece, its text, for a string whether it is a LIKE's pattern, and whether it was closed
     */
    public static function pieces(string $sql): array
    {
        $pieces = [];
        $code = '';
        $length = strlen($sql);
        $i = 0;

        $flush = static function () use (&$pieces, &$code): void {
            if ('' !== $code) {
                $pieces[] = ['code', $code, false, true];
                $code = '';
            }
        };

        while ($i < $length) {
            $char = $sql[$i];

            if ("'" === $char || '"' === $char) {
                $like = 1 === preg_match('/\bLIKE\s*$/i', $code);
                $flush();
                $text = '';
                $i++;

                while ($i < $length) {
                    if ('\\' === $sql[$i] && $i + 1 < $length) {
                        $text .= $sql[$i] . $sql[$i + 1];
                        $i += 2;
                        continue;
                    }

                    if ($sql[$i] === $char) {
                        if ($i + 1 < $length && $sql[$i + 1] === $char) {
                            $text .= $char . $char;
                            $i += 2;
                            continue;
                        }

                        break;
                    }

                    $text .= $sql[$i++];
                }

                $pieces[] = ['string', $text, $like, $i < $length];
                $i++;
                continue;
            }

            if ('`' === $char) {
                $flush();
                $text = '';
                $i++;

                while ($i < $length) {
                    if ('`' === $sql[$i]) {
                        if ($i + 1 < $length && '`' === $sql[$i + 1]) {
                            $text .= '``';
                            $i += 2;
                            continue;
                        }

                        break;
                    }

                    $text .= $sql[$i++];
                }

                $pieces[] = ['name', $text, false, $i < $length];
                $i++;
                continue;
            }

            $two = substr($sql, $i, 2);
            $three = substr($sql, $i, 3);

            if ('/*' === $two) {
                $flush();
                $end = strpos($sql, '*/', $i + 2);
                $end = false === $end ? $length : $end + 2;
                $pieces[] = ['comment', substr($sql, $i, $end - $i), false, true];
                $i = $end;
                continue;
            }

            if ('#' === $char || ('--' === $two && ('' === trim(substr($three, 2)) || 2 === strlen($three)))) {
                $flush();
                $end = strpos($sql, "\n", $i);
                $end = false === $end ? $length : $end;
                $pieces[] = ['comment', substr($sql, $i, $end - $i), false, true];
                $i = $end;
                continue;
            }

            $code .= $char;
            $i++;
        }

        $flush();

        return $pieces;
    }

    /**
     * Everything wrong with where the hostile value is in this query.
     *
     * @return list<string> empty when it is nowhere, or only ever inside a string and escaped
     */
    public static function faults(string $sql): array
    {
        if (!self::mentions($sql)) {
            return [];
        }

        $faults = [];

        // The value is one piece of text with a mark at each end. Where its
        // tail survived the sanitisers at all, a string that holds its head
        // holds its tail: otherwise something between them closed the string.
        $whole = substr_count($sql, self::MARKS[1]) >= substr_count($sql, self::MARKS[0]);

        foreach (self::pieces($sql) as [$kind, $text, $like, $closed]) {
            if (!self::mentions($text)) {
                continue;
            }

            if ('string' !== $kind) {
                $faults[] = "in the open ({$kind}): " . self::excerpt($text);
                continue;
            }

            if (!$closed) {
                $faults[] = 'in a string that never closes: ' . self::excerpt($text);
                continue;
            }

            if ($whole && substr_count($text, self::MARKS[0]) !== substr_count($text, self::MARKS[1])) {
                $faults[] = 'cut in two by its own quote: ' . self::excerpt($text);
                continue;
            }

            // In a LIKE's pattern the wildcards have to be escaped too:
            // esc_like() writes \% and \_, and the driver doubles the
            // backslash on the way in.
            if ($like && str_contains($text, 'zq') && (1 === preg_match('/zq%l|l_k/', $text))) {
                $faults[] = 'a LIKE pattern with the wildcards live: ' . self::excerpt($text);
            }
        }

        return $faults;
    }

    public static function mentions(string $text): bool
    {
        foreach (self::MARKS as $mark) {
            if (str_contains($text, $mark)) {
                return true;
            }
        }

        return false;
    }

    private static function excerpt(string $text): string
    {
        $at = 0;

        foreach (self::MARKS as $mark) {
            $found = strpos($text, $mark);

            if (false !== $found) {
                $at = $found;
                break;
            }
        }

        return '…' . substr($text, max(0, $at - 60), 160) . '…';
    }
}
