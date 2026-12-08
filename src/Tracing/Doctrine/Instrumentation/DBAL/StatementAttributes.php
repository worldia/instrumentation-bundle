<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Instrumentation\Tracing\Doctrine\Instrumentation\DBAL;

use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\DbIncubatingAttributes;

/**
 * What a statement span says about the statement, in OpenTelemetry's database conventions: the text (`db.query.text`, its
 * literals masked: a prepared statement's values are bound and not in it), the operation (`db.operation.name`), the table it
 * names when it is a plain one (`db.collection.name`) and both together (`db.query.summary`, incubating). Backends read the
 * statement from these: a span with none is a database call with nothing to group it by.
 */
final class StatementAttributes
{
    private const TEXT_MAX = 400;

    /**
     * @return array<string, string>
     */
    public static function of(string $sql, bool $prepared): array
    {
        $masked = self::mask($sql);
        $attributes = [DbAttributes::DB_QUERY_TEXT => null === $masked ? \sprintf('[a statement of %d bytes]', \strlen($sql)) : self::cut($masked)];
        if (null === $masked || 1 !== preg_match('~^\s*\(?\s*([A-Za-z]+)~', $masked, $operation)) {
            return $attributes;
        }
        $name = strtoupper($operation[1]);
        $attributes[DbAttributes::DB_OPERATION_NAME] = $name;

        // The table comes from the whole masked text, not the cut one, and from outside any parenthesis: `EXTRACT(year FROM d)` or a
        // subquery is not the table the statement names.
        $outer = $masked;
        do {
            $outer = (string) preg_replace('~\([^()]*\)~', '', $outer, -1, $replaced);
        } while ($replaced > 0);
        $name_ = '(?:"[^"]+"|[A-Za-z_][\w$]*)';
        $table = match ($name) {
            'SELECT', 'DELETE' => '~\bFROM\s+(?:ONLY\s+)?('.$name_.'(?:\.'.$name_.')?)(?![\w$])~i',
            'INSERT' => '~\bINTO\s+('.$name_.'(?:\.'.$name_.')?)(?![\w$])~i',
            'UPDATE' => '~^\s*UPDATE\s+(?:ONLY\s+)?('.$name_.'(?:\.'.$name_.')?)(?![\w$])~i',
            default => null,
        };
        if (null !== $table && 1 === preg_match($table, $outer, $found)) {
            $attributes[DbIncubatingAttributes::DB_COLLECTION_NAME] = str_replace('"', '', $found[1]);
        }
        $attributes[DbIncubatingAttributes::DB_QUERY_SUMMARY] = trim($name.' '.($attributes[DbIncubatingAttributes::DB_COLLECTION_NAME] ?? ''));

        return $attributes;
    }

    /**
     * The span's name: the summary (`SELECT places`), else the database system.
     *
     * @param array<string, mixed> $described  the statement's attributes, with the connection's
     * @param array<string, mixed> $connection
     *
     * @return non-empty-string
     */
    public static function spanName(array $described, array $connection): string
    {
        $name = $described[DbIncubatingAttributes::DB_QUERY_SUMMARY] ?? $connection[DbAttributes::DB_SYSTEM_NAME] ?? 'db';

        return \is_string($name) && '' !== $name ? $name : 'db';
    }

    /** The statement with its literals masked, as the capture of a request's statements shows it. */
    public static function text(string $sql, bool $prepared): string
    {
        $masked = self::mask($sql);

        return null === $masked ? \sprintf('[a statement of %d bytes]', \strlen($sql)) : self::cut($masked);
    }

    private static function cut(string $text): string
    {
        return mb_strimwidth($text, 0, self::TEXT_MAX, '...');
    }

    /**
     * Null for a statement too long to be read for its literals (its text is not kept). Numbers are masked in a prepared statement too:
     * Doctrine writes some (a limit, an offset) into the SQL, and a bound parameter (`$1`) is never one.
     */
    private static function mask(string $sql): string|null
    {
        if (\strlen($sql) > self::PARSE_MAX) {
            return null;
        }
        // The quoted literals first, before anything else is cut or collapsed: a string with a quote escaped by a backslash, an
        // `E'...'` one, a dollar-quoted one, and a quote that is never closed (all that follows it is the literal). Possessive,
        // so a long literal cannot exhaust the regex engine.
        $masked = preg_replace(
            ["~'(?:[^'\\\\]++|\\\\.|'')*+(?:'|$)~s", '~\$([A-Za-z_]*)\$.*?(?:\$\1\$|$)~s'],
            ["'?'", "'?'"],
            $sql,
        );
        // Comments (the one the trace propagation adds, and any other) are no part of the statement; the numbers, hex included.
        $masked = null === $masked ? null : preg_replace(
            ['~/\*.*?(?:\*/|$)~s', '~--[^\n]*~', '~(?<![\w$.])(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?)(?![\w$])~i', '~\s+~'],
            ['', '', '?', ' '],
            $masked,
        );

        return null === $masked ? '' : trim($masked);
    }

    private const PARSE_MAX = 65536;
}
