<?php

declare(strict_types=1);

/*
 * This file is part of the worldia/instrumentation-bundle package.
 * (c) Worldia <developers@worldia.com>
 */

namespace Tests\Instrumentation\Tracing\Doctrine\Instrumentation;

use Instrumentation\Tracing\Doctrine\Instrumentation\DBAL\StatementAttributes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementAttributesTest extends TestCase
{
    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('statements')]
    public function testAStatementIsDescribedInTheDatabaseConventions(string $sql, bool $prepared, array $expected): void
    {
        $this->assertEquals($expected, StatementAttributes::of($sql, $prepared));
    }

    /**
     * @return iterable<string, array{string, bool, array<string, string>}>
     */
    public static function statements(): iterable
    {
        yield 'a prepared select' => ['SELECT * FROM places WHERE code = $1', true, [
            'db.query.text' => 'SELECT * FROM places WHERE code = $1',
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 'places',
            'db.query.summary' => 'SELECT places',
        ]];
        yield 'literals masked, the propagation comment gone' => ["SELECT id FROM \"app\".users WHERE email = 'a@b.c' AND id = 7 /*traceparent='00-1-2-01'*/", false, [
            'db.query.text' => "SELECT id FROM \"app\".users WHERE email = '?' AND id = ?",
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 'app.users',
            'db.query.summary' => 'SELECT app.users',
        ]];
        yield 'an insert' => ['INSERT INTO t (a) VALUES ($1)', true, [
            'db.query.text' => 'INSERT INTO t (a) VALUES ($1)',
            'db.operation.name' => 'INSERT',
            'db.collection.name' => 't',
            'db.query.summary' => 'INSERT t',
        ]];
        yield 'an update' => ['UPDATE t SET a = ?', true, [
            'db.query.text' => 'UPDATE t SET a = ?',
            'db.operation.name' => 'UPDATE',
            'db.collection.name' => 't',
            'db.query.summary' => 'UPDATE t',
        ]];
        yield 'a table named inside a function is not the statement\'s' => ['SELECT EXTRACT(year FROM created_at) FROM orders', true, [
            'db.query.text' => 'SELECT EXTRACT(year FROM created_at) FROM orders',
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 'orders',
            'db.query.summary' => 'SELECT orders',
        ]];
        yield 'numbers written into a prepared statement are masked, a bound parameter is not' => ['SELECT a FROM t WHERE b = $1 LIMIT 10', true, [
            'db.query.text' => 'SELECT a FROM t WHERE b = $1 LIMIT ?',
            'db.operation.name' => 'SELECT',
            'db.collection.name' => 't',
            'db.query.summary' => 'SELECT t',
        ]];
        yield 'a statement too long to be read' => ['SELECT '.str_repeat('a', 70000), true, [
            'db.query.text' => '[a statement of 70007 bytes]',
        ]];
        yield 'a statement naming no plain table' => ['WITH x AS (SELECT 1) SELECT * FROM x', true, [
            'db.query.text' => 'WITH x AS (SELECT ?) SELECT * FROM x',
            'db.operation.name' => 'WITH',
            'db.query.summary' => 'WITH',
        ]];
    }
}
