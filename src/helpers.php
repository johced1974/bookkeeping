<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\I18n;

/** Escape for HTML output. */
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Translate a key in the current locale. */
function t(string $key, array $params = []): string
{
    return I18n::get($key, $params);
}

/** Build an absolute app URL under the configured base path (e.g. /bookkeeping). */
function url(string $path = '', array $query = []): string
{
    $base = rtrim((string) App::config('base_path', ''), '/');
    $u = $base . '/' . ltrim($path, '/');
    if ($query) {
        $u .= '?' . http_build_query($query);
    }
    return $u;
}

function asset(string $path): string
{
    $file = App::root() . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

/** Format öre as Swedish/English money, e.g. 123456 -> "1 234,56". */
function money(int $ore, bool $blankZero = false): string
{
    return \App\Core\Money::format($ore, $blankZero);
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(\App\Core\Csrf::token()) . '">';
}

function fmt_date(?string $date): string
{
    return $date ? substr($date, 0, 10) : '';
}
