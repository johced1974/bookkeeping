<?php
declare(strict_types=1);

namespace App\Core;

final class Migrator
{
    /** Apply pending SQL migrations from database/migrations. Returns the names applied. */
    public static function migrate(): array
    {
        Db::pdo()->exec('CREATE TABLE IF NOT EXISTS bookkeeping_migrations (name VARCHAR(191) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $done = array_column(Db::all('SELECT name FROM bookkeeping_migrations'), 'name');
        $files = glob(App::root() . '/database/migrations/*.sql') ?: [];
        sort($files);
        $applied = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $done, true)) {
                continue;
            }
            foreach (self::split((string) file_get_contents($file)) as $stmt) {
                Db::pdo()->exec($stmt);
            }
            Db::insert('bookkeeping_migrations', ['name' => $name]);
            $applied[] = $name;
        }
        return $applied;
    }

    public static function pending(): array
    {
        try {
            $done = array_column(Db::all('SELECT name FROM bookkeeping_migrations'), 'name');
        } catch (\PDOException) {
            $done = [];
        }
        $files = array_map('basename', glob(App::root() . '/database/migrations/*.sql') ?: []);
        return array_values(array_diff($files, $done));
    }

    /** Split a SQL file into statements (no semicolons inside our string literals). */
    private static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', (string) $sql))));
    }
}
