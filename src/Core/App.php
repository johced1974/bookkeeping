<?php
declare(strict_types=1);

namespace App\Core;

final class App
{
    private static array $config = [];
    private static string $root = '';

    public static function boot(string $root, ?array $config = null): void
    {
        self::$root = $root;
        if ($config === null) {
            $file = getenv('BOOKKEEPING_CONFIG') ?: $root . '/config.php';
            if (!is_file($file)) {
                throw new \RuntimeException('Missing config.php. Copy config.example.php to config.php and fill it in.');
            }
            $config = require $file;
        }
        self::$config = $config;
        date_default_timezone_set(self::config('timezone', 'Europe/Stockholm'));
    }

    public static function config(string $key, mixed $default = null): mixed
    {
        $cur = self::$config;
        foreach (explode('.', $key) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    public static function root(): string
    {
        return self::$root;
    }

    public static function isDev(): bool
    {
        return self::config('env', 'production') === 'dev';
    }
}
