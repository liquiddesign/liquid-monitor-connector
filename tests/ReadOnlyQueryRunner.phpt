<?php

declare(strict_types=1);

use LiquidMonitorConnector\DbQuery\ReadOnlyQueryRunner;
use Tester\Assert;

require __DIR__ . '/../vendor/autoload.php';

Tester\Environment::setup();

$connection = [
	'driver' => 'mariadb',
	'host' => '127.0.0.1',
	'port' => 3306,
	'database' => 'test',
	'username' => 'user',
	'password' => 'pass',
];

$assertRejects = static function (string $sql) use ($connection): void {
	$runner = new ReadOnlyQueryRunner($connection);
	Assert::exception(static fn () => $runner->run($sql), InvalidArgumentException::class);
};

// --- Read-only guards ---
$assertRejects('');
$assertRejects('DELETE FROM users');
$assertRejects('SELECT 1; SELECT 2');
$assertRejects('SELECT 1; DROP TABLE users');
$assertRejects('WITH cte AS (INSERT INTO t VALUES (1)) SELECT * FROM cte');
$assertRejects('SELECT 1 /* comment */ ; SELECT 2');

foreach (['insert', 'update', 'delete', 'drop', 'alter', 'create', 'truncate'] as $keyword) {
	$assertRejects("SELECT 1 FROM t WHERE {$keyword} = 1");
}

// A comment marker inside a string literal must not hide the rest of the query from the check
// (before 4.2.0 `#…` / `--…` was stripped even inside literals while the server ran the original).
$assertRejects("select '#' ) as t; drop table x; select * from (select 1");
$assertRejects("select '-- ' ) as t; delete from x; select * from (select 1");
$assertRejects('select "#"; drop table x');
// MySQL / MariaDB run the content of executable comments.
$assertRejects('select 1 /*! ; drop table x */');
$assertRejects('select 1 /*!50000 , (delete from x) */');
$assertRejects('select 1 /*M! ; drop table x */');
// Unterminated literal / comment.
$assertRejects("select 'abc");
$assertRejects('select 1 /* never closed');
// `--x` is not a comment in MySQL (it is minus minus x), so what follows stays checked.
$assertRejects('select 1 --x ; drop table t');

$mask = static fn (string $sql, bool $isMysql = true): string => ReadOnlyQueryRunner::maskLiteralsAndComments($sql, $isMysql);

// Literals and quoted identifiers are masked, so their content neither fails nor fakes the check.
Assert::same("select  qi  from t where status =  q ", $mask("select `delete` from t where status = 'update;'"));
Assert::same('select  q ,  q ', $mask("select 'it''s', 'a\\\\b'"));
Assert::same('select 1  ', $mask('select 1 # trailing'));
Assert::same("select 1  \n", $mask("select 1 -- trailing\n"));
Assert::same('select 1  , 2', $mask('select 1 /* c */, 2'));
// PostgreSQL: `#` is an operator; a backslash before a quote is refused (it escapes only in E'…' and with
// standard_conforming_strings off, which the check cannot see).
Assert::same('select 1 # 2', $mask('select 1 # 2', false));
Assert::exception(static fn () => $mask("select 'a\\' 'b'", false), InvalidArgumentException::class);
Assert::exception(static fn () => $mask("select E'a\\'b'", false), InvalidArgumentException::class);
// PostgreSQL dollar quotes are literals: a quote inside one must not open a literal the server never sees
// and hide the code after it from the check (before 4.2.2 they stayed unmasked).
Assert::same('select  q ,  q ', $mask('select $$it\'s; delete$$, $tag$x$tag$', false));
Assert::same('select price$1', $mask('select price$1', false));
Assert::exception(static fn () => $mask('select $$ never closed', false), InvalidArgumentException::class, 'Unterminated dollar-quoted string.');
$assertRejectsPgsql = static function (string $sql) use ($connection): void {
	$runner = new ReadOnlyQueryRunner(['driver' => 'pgsql'] + $connection);
	Assert::exception(static fn () => $runner->run($sql), InvalidArgumentException::class);
};
$assertRejectsPgsql('select $$"$$ x; delete from users; -- "');
$assertRejectsPgsql("explain analyze with s as (select '--'), d as (delete from users returning 1) select * from d");

// Bypasses found by LQDeck's weekly security review 2026-W49 (DK-2220), each run against a real MySQL 8.4 /
// MariaDB 11.4 / PostgreSQL 17: the server executed what the check had masked as a literal or comment, or
// called a server-side function the check never looked for.
$assertRejects("select load_file('/etc/hostname')");
$assertRejects("select get_lock('cron', 0)");
$assertRejects("select `load_file`('/etc/hostname')");
$assertRejects("select `get_lock`/* x */('cron', 0)");
$assertRejects("select 1.5e-- 1, load_file('/x')");
$assertRejects('select 1.5e+-- 1, 2');
$assertRejects("select '\\', load_file('/x') as f -- '");
$assertRejects("select 1 as \"a\\\", load_file('/x') as f #\"");
$assertRejects('select /*+ MAX_EXECUTION_TIME(0) */ 1');
$assertRejectsPgsql("select pg_read_file('/etc/hostname')");
$assertRejectsPgsql("select \"pg_read_file\"('/etc/hostname')");
$assertRejectsPgsql("select pg_catalog.\"pg_read_file\" ('/etc/hostname')");
$assertRejectsPgsql("select 1 --\r, pg_read_file('/etc/hostname')");
$assertRejectsPgsql("select 1 /* /* */ ' */, pg_read_file('/etc/hostname') -- '");
$assertRejectsPgsql("select name'\\', pg_read_file('/etc/hostname') -- '");
$assertRejectsPgsql("select \$é\$ ' \$é\$ , pg_read_file('/etc/hostname') -- '");
$assertRejectsPgsql("select 1 as é\$\$, pg_read_file('/etc/hostname') -- \$\$");
$assertRejectsPgsql("select query_to_xml('select 1', true, false, '')");
$assertRejectsPgsql("select * from ts_stat('select 1')");
$assertRejectsPgsql("select 'a\\' , \$\$' , pg_read_file('/x') -- \$\$");
$assertRejectsPgsql('select pg_try_advisory_lock(1)');

// What the stricter lexer still lets through.
Assert::same('select 1.5e-5, .5e2, 2e10', $mask('select 1.5e-5, .5e2, 2e10', false));
Assert::same('select 1.5e+3', $mask('select 1.5e+3'));
Assert::same('select  qi ,  qi . qi  from  qi ', $mask('select "order", "users"."id" from "users"', false));
Assert::same('select 1 as  qi , délka', $mask('select 1 as "délka", délka', false));

// Allowed starters.
$wrapLimit = static function (string $sql, int $limit) use ($connection): string {
	$ref = new ReflectionClass(ReadOnlyQueryRunner::class);
	$method = $ref->getMethod('wrapWithLimit');
	// PHP 8.0 refuses to invoke a private method without this; it is a no-op since 8.1
	// and deprecated since 8.5, so only call it where it matters.
	if (\PHP_VERSION_ID < 80100) {
		$method->setAccessible(true);
	}

	/** @var string $wrapped */
	$wrapped = $method->invoke(new ReadOnlyQueryRunner($connection), $sql, $limit);

	return $wrapped;
};

Assert::same("select * from (SELECT 1\n) as triage_readonly_sub limit 50", $wrapLimit('SELECT 1', 50));
Assert::same("select * from (WITH cte AS (SELECT 1 AS n) SELECT n FROM cte\n) as triage_readonly_sub limit 10", $wrapLimit('WITH cte AS (SELECT 1 AS n) SELECT n FROM cte', 10));
Assert::same("select * from (SELECT 1\n) as triage_readonly_sub limit 100", $wrapLimit('SELECT 1;', 100));
// A trailing line comment of the query ends at the newline and cannot swallow the wrapper.
Assert::same("select * from (SELECT 1 -- note\n) as triage_readonly_sub limit 5", $wrapLimit('SELECT 1 -- note', 5));

// --- Statement timeout ---
// MariaDB rejects MySQL's max_execution_time (unknown variable); it has max_statement_time in seconds.
Assert::same('SET SESSION max_statement_time = 7', ReadOnlyQueryRunner::statementTimeoutSql('mysql', '11.4.13-MariaDB-deb12', 7));
Assert::same('SET SESSION max_statement_time = 5', ReadOnlyQueryRunner::statementTimeoutSql('mysql', '5.5.5-10.11.6-MariaDB-0+deb12u1', 5));
Assert::same('SET SESSION max_execution_time = 7000', ReadOnlyQueryRunner::statementTimeoutSql('mysql', '8.0.36', 7));
Assert::same('SET statement_timeout = 7000', ReadOnlyQueryRunner::statementTimeoutSql('pgsql', '16.2', 7));
Assert::same('SET SESSION max_statement_time = 1', ReadOnlyQueryRunner::statementTimeoutSql('mysql', '10.6.0-MariaDB', 0));
Assert::null(ReadOnlyQueryRunner::statementTimeoutSql('sqlite', '3.45', 5));

// --- Bindings ---
Assert::same([], ReadOnlyQueryRunner::normalizeBindings([]));
Assert::same([1, 'a', 1.5, true, null], ReadOnlyQueryRunner::normalizeBindings([1, 'a', 1.5, true, null]));

// A JSON object (named keys) or a sparse list is not a positional list.
Assert::exception(
	static fn () => ReadOnlyQueryRunner::normalizeBindings(['id' => 1]),
	InvalidArgumentException::class,
	'"bindings" must be a list of positional values.',
);
Assert::exception(
	static fn () => ReadOnlyQueryRunner::normalizeBindings([1 => 'a']),
	InvalidArgumentException::class,
	'"bindings" must be a list of positional values.',
);

// Nested arrays / objects are rejected — and before any connection is opened
// (127.0.0.1:3306 with these credentials would otherwise fail with PDOException).
Assert::exception(
	static fn () => (new ReadOnlyQueryRunner($connection))->run('SELECT ?', [[1, 2]]),
	InvalidArgumentException::class,
	'Binding #0 must be a scalar or null.',
);

// Unsupported driver is rejected before connecting.
Assert::exception(
	static fn () => (new ReadOnlyQueryRunner([
		'driver' => 'sqlite',
		'host' => '127.0.0.1',
		'database' => ':memory:',
		'username' => 'u',
	]))->run('SELECT 1'),
	InvalidArgumentException::class,
	'Unsupported database driver.',
);

echo "\nOK " . __FILE__ . "\n";
