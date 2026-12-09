<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;
use App\Services\FiscalYearService;

abstract class Controller
{
    protected function view(string $view, array $data = []): Response
    {
        return View::page($view, $data);
    }

    protected function redirect(string $path, array $query = []): Response
    {
        return Response::redirect(url($path, $query));
    }

    protected function back(\App\Core\Request $r, string $fallback = '/'): Response
    {
        return Response::redirect($r->header('Referer') ?: url($fallback));
    }

    protected function flash(string $key, array $params = [], string $type = 'success'): void
    {
        Flash::add($type, t($key, $params));
    }

    /** Require login and a selected company. */
    protected function tenant(): array
    {
        Auth::require();
        return Tenant::current();
    }

    /** The fiscal year being worked in (session), defaulting to the current one. */
    protected function year(): array
    {
        $tid = Tenant::id();
        $id = (int) ($_SESSION['year'][$tid] ?? 0);
        $y = $id ? FiscalYearService::find($tid, $id) : null;
        $y ??= FiscalYearService::current($tid);
        if (!$y) {
            throw new HttpException(404, t('error.no_year'));
        }
        return $y;
    }

    protected function intParam(\App\Core\Request $r, string $name): int
    {
        $v = $r->params[$name] ?? '';
        if (!ctype_digit((string) $v)) {
            throw new HttpException(404);
        }
        return (int) $v;
    }

    /** Validate a Y-m-d date query parameter, falling back to a default. */
    protected function date(mixed $v, string $default): string
    {
        $v = (string) $v;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d && $d->format('Y-m-d') === $v ? $v : $default;
    }
}
