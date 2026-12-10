<?php
declare(strict_types=1);

namespace App\Core;

final class I18n
{
    public const LOCALES = ['sv', 'en'];
    private static string $locale = 'sv';
    private static array $cache = [];

    public static function setLocale(string $locale): void
    {
        self::$locale = in_array($locale, self::LOCALES, true) ? $locale : 'sv';
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    public static function get(string $key, array $params = []): string
    {
        $dict = self::dict(self::$locale);
        $s = $dict[$key] ?? self::dict('en')[$key] ?? $key;
        foreach ($params as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }

    public static function dict(string $locale): array
    {
        if (!isset(self::$cache[$locale])) {
            $file = App::root() . "/lang/$locale.php";
            $dict = is_file($file) ? require $file : [];
            // Module dictionaries in lang/{locale}/*.php (e.g. invoicing) are merged on top.
            foreach (glob(App::root() . "/lang/$locale/*.php") ?: [] as $extra) {
                $dict = array_merge($dict, require $extra);
            }
            self::$cache[$locale] = $dict;
        }
        return self::$cache[$locale];
    }
}
