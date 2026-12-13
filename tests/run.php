<?php
declare(strict_types=1);

// Minimal test runner: php tests/run.php [filter]
// Uses the database in BOOKKEEPING_TEST_DB_* env vars (default bookkeeping_test on localhost). All tables are dropped first.

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\App;
use App\Core\Db;

$root = dirname(__DIR__);
App::boot($root, [
    'env' => 'dev',
    'base_path' => '/bookkeeping',
    'app_url' => 'http://localhost/bookkeeping',
    'db' => [
        'host' => getenv('BOOKKEEPING_TEST_DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('BOOKKEEPING_TEST_DB_PORT') ?: 3306),
        'name' => getenv('BOOKKEEPING_TEST_DB_NAME') ?: 'bookkeeping_test',
        'user' => getenv('BOOKKEEPING_TEST_DB_USER') ?: 'bk',
        'pass' => getenv('BOOKKEEPING_TEST_DB_PASS') ?: 'bkdev',
    ],
    'storage_path' => sys_get_temp_dir() . '/bookkeeping-test-storage',
]);
$_SESSION = [];

function reset_db(): void
{
    Db::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (Db::all("SHOW TABLES LIKE 'bookkeeping\\_%'") as $t) {
        Db::pdo()->exec('DROP TABLE `' . array_values($t)[0] . '`');
    }
    Db::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
    \App\Core\Migrator::migrate();
}

final class AssertionFailed extends Exception {}

function assert_eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionFailed(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_true(bool $cond, string $msg = 'expected true'): void
{
    if (!$cond) {
        throw new AssertionFailed($msg);
    }
}

function assert_throws(string $messageKey, callable $fn): void
{
    try {
        $fn();
    } catch (\App\Core\ValidationException $e) {
        assert_eq($messageKey, $e->messageKey, 'validation key');
        return;
    }
    throw new AssertionFailed("expected ValidationException $messageKey");
}

function assert_throws_any(callable $fn): void
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return;
    }
    throw new AssertionFailed('expected an exception');
}

$tests = [];
function test(string $name, callable $fn): void
{
    global $tests;
    $tests[$name] = $fn;
}

foreach (glob(__DIR__ . '/*Test.php') as $f) {
    require $f;
}

$filter = $argv[1] ?? '';
$pass = $fail = 0;
foreach ($tests as $name => $fn) {
    if ($filter && !str_contains($name, $filter)) {
        continue;
    }
    reset_db();
    \App\Core\Auth::actAs(null);
    \App\Core\Tenant::clear();
    \App\Core\I18n::setLocale('sv');
    try {
        $fn();
        $pass++;
        echo "  ✓ $name\n";
    } catch (Throwable $e) {
        $fail++;
        echo "  ✗ $name\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    at " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
