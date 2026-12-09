<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\I18n;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

final class AuthController extends Controller
{
    public function loginPage(Request $r): Response
    {
        if (Auth::user()) {
            return $this->redirect('/');
        }
        return new Response(View::render('auth/login', [
            'auth0' => Auth::auth0Enabled(),
            'dev' => Auth::devLoginEnabled(),
            'devUsers' => Auth::devLoginEnabled() ? Db::all('SELECT id, name, email FROM bookkeeping_users ORDER BY id LIMIT 20') : [],
        ], 'layout/auth'));
    }

    public function auth0Redirect(Request $r): Response
    {
        if (!Auth::auth0Enabled()) {
            throw new HttpException(404);
        }
        $auth0 = Auth::auth0();
        $auth0->clear();
        $params = ['ui_locales' => I18n::locale()];
        if ($r->query['signup'] ?? false) {
            $params['screen_hint'] = 'signup';
        }
        return Response::redirect($auth0->login(Auth::callbackUrl(), $params));
    }

    public function callback(Request $r): Response
    {
        if (!Auth::auth0Enabled()) {
            throw new HttpException(404);
        }
        $auth0 = Auth::auth0();
        if (isset($r->query['error'])) {
            $this->flash('auth.failed', ['detail' => (string) ($r->query['error_description'] ?? $r->query['error'])], 'error');
            return $this->redirect('login');
        }
        try {
            $auth0->exchange(Auth::callbackUrl());
        } catch (\Throwable $e) {
            error_log('[bookkeeping] auth0 exchange failed: ' . $e->getMessage());
            $this->flash('auth.failed', ['detail' => App::isDev() ? $e->getMessage() : ''], 'error');
            return $this->redirect('login');
        }
        $profile = $auth0->getCredentials()?->user ?? [];
        if (empty($profile['sub'])) {
            $this->flash('auth.failed', ['detail' => ''], 'error');
            return $this->redirect('login');
        }
        if (isset($profile['email_verified']) && $profile['email_verified'] === false) {
            $auth0->clear();
            $this->flash('auth.verify_email', [], 'error');
            return $this->redirect('login');
        }
        Auth::loginWithProfile((string) $profile['sub'], (string) ($profile['email'] ?? ''), (string) ($profile['name'] ?? $profile['nickname'] ?? ''));
        return $this->redirect('/');
    }

    public function devLogin(Request $r): Response
    {
        if (!Auth::devLoginEnabled()) {
            throw new HttpException(404);
        }
        $email = trim((string) $r->input('email', ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('error.email', [], 'error');
            return $this->redirect('login');
        }
        Auth::loginWithProfile('dev|' . mb_strtolower($email), $email, trim((string) $r->input('name', '')) ?: $email);
        return $this->redirect('/');
    }

    public function logout(Request $r): Response
    {
        $wasAuth0 = Auth::auth0Enabled();
        Auth::logout();
        if ($wasAuth0) {
            $auth0 = Auth::auth0();
            return Response::redirect($auth0->logout(rtrim((string) App::config('app_url'), '/') . '/'));
        }
        return $this->redirect('login');
    }

    public function setLocale(Request $r): Response
    {
        $loc = (string) $r->input('locale', 'sv');
        I18n::setLocale($loc);
        $_SESSION['locale'] = I18n::locale();
        if ($id = Auth::id()) {
            Db::update('bookkeeping_users', ['locale' => I18n::locale()], ['id' => $id]);
        }
        return $this->back($r);
    }
}
