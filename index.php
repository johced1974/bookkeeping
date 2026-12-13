<?php
declare(strict_types=1);

// Front controller. Every request except /assets/* is routed here by .htaccess.

use App\Core\App;
use App\Core\Auth;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\I18n;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\View;

require __DIR__ . '/bootstrap.php';

$req = Request::fromGlobals();
$isApi = str_starts_with($req->path, '/api/v1/');

$secure = !App::isDev();
session_name('bk_session');
session_set_cookie_params([
    'path' => rtrim((string) App::config('base_path', ''), '/') ?: '/',
    'httponly' => true,
    'secure' => $secure,
    'samesite' => 'Lax',
]);
if ($isApi) {
    $_SESSION = []; // stateless API: no browser session
    I18n::setLocale('en');
} else {
    session_start();
    I18n::setLocale($_SESSION['locale'] ?? (string) App::config('default_locale', 'sv'));
}

try {
    if (!$isApi && Auth::user()) {
        I18n::setLocale(Auth::user()['locale'] ?? I18n::locale());
        Tenant::resolve();
    }
    $router = require __DIR__ . '/routes.php';
    if (!$isApi && Tenant::has()) {
        if ($req->path === '/' && !Tenant::hasModule('bookkeeping')) {
            $res = Response::redirect(url(Tenant::homePath() === '/' ? 'company' : Tenant::homePath()));
        } elseif (($mod = Tenant::moduleForPath($req->path)) && !Tenant::hasModule($mod)) {
            throw new HttpException(404, t('module.off', ['module' => t('module.' . $mod)]));
        }
    }
    $res ??= $router->dispatch($req);
} catch (ValidationException $e) {
    if ($req->wantsJson() || str_starts_with($req->path, '/api/')) {
        $res = Response::json(['error' => $e->translated(), 'code' => $e->messageKey], 422);
    } else {
        Flash::add('error', $e->translated());
        $back = $req->header('Referer') ?: url('/');
        $res = Response::redirect($back);
    }
} catch (HttpException $e) {
    if ($e->status === 401 && !$req->wantsJson() && !str_starts_with($req->path, '/api/v1/')) {
        $res = Response::redirect(url('login'));
    } elseif ($e->status === 409 && !$req->wantsJson() && Auth::user()) {
        $res = Response::redirect(url('companies'));
    } elseif ($req->wantsJson() || str_starts_with($req->path, '/api/')) {
        $res = Response::json(['error' => t('http.' . $e->status) . ($e->getMessage() !== (string) $e->status ? ' — ' . $e->getMessage() : '')], $e->status);
    } else {
        $res = new Response(View::render('error', ['status' => $e->status, 'message' => $e->getMessage()], Auth::user() ? 'layout/app' : 'layout/auth'), $e->status);
    }
} catch (Throwable $e) {
    error_log('[bookkeeping] ' . $e);
    @file_put_contents(App::root() . '/storage/logs/error.log', '[' . date('c') . '] ' . $e . "\n\n", FILE_APPEND);
    $msg = App::isDev() ? $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() : '';
    $res = $req->wantsJson()
        ? Response::json(['error' => t('http.500') . ($msg ? " — $msg" : '')], 500)
        : new Response(View::render('error', ['status' => 500, 'message' => $msg], 'layout/auth'), 500);
}

$res->send();

// Webhooks to external systems (e.g. "invoice paid") go out after the visitor has got the page.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
try {
    \App\Services\WebhookService::deliverPending();
} catch (Throwable $e) {
    error_log('[bookkeeping] webhooks: ' . $e->getMessage()); // e.g. before migration 060
}
