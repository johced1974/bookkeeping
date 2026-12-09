<?php
declare(strict_types=1);

namespace App\Core;

use Auth0\SDK\Auth0;
use Auth0\SDK\Configuration\SdkConfiguration;

/**
 * Authentication. Production uses Auth0 Universal Login (OIDC authorization code flow).
 * In env=dev with auth0 not configured, a local dev login is available instead.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $loaded = false;

    public static function auth0Enabled(): bool
    {
        return (string) App::config('auth0.domain', '') !== '' && (string) App::config('auth0.client_id', '') !== '';
    }

    public static function devLoginEnabled(): bool
    {
        return App::isDev() && (bool) App::config('dev_login', false);
    }

    public static function auth0(): Auth0
    {
        $cfg = new SdkConfiguration(
            domain: App::config('auth0.domain'),
            clientId: App::config('auth0.client_id'),
            clientSecret: App::config('auth0.client_secret'),
            cookieSecret: App::config('auth0.cookie_secret'),
            redirectUri: self::callbackUrl(),
            scope: ['openid', 'profile', 'email'],
            cookiePath: rtrim((string) App::config('base_path', ''), '/') ?: '/',
            cookieSecure: !App::isDev(),
            httpClient: new \GuzzleHttp\Client(['timeout' => 15]),
            httpRequestFactory: $f = new \GuzzleHttp\Psr7\HttpFactory(),
            httpResponseFactory: $f,
            httpStreamFactory: $f,
        );
        return new Auth0($cfg);
    }

    public static function callbackUrl(): string
    {
        return rtrim((string) App::config('app_url'), '/') . '/callback';
    }

    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = $_SESSION['user_id'] ?? null;
            if ($id) {
                self::$user = Db::one('SELECT * FROM bookkeeping_users WHERE id = ? AND is_active = 1', [$id]);
                if (!self::$user) {
                    unset($_SESSION['user_id']);
                }
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function isSuperAdmin(): bool
    {
        return (bool) (self::user()['is_super_admin'] ?? false);
    }

    /** For tests and CLI: act as a given user without a session login. */
    public static function actAs(?array $user): void
    {
        self::$user = $user;
        self::$loaded = true;
    }

    /**
     * Find or create the local user for an identity-provider profile, attach pending
     * invitations by e-mail, and start the session.
     */
    public static function loginWithProfile(string $subject, string $email, string $name): array
    {
        $email = mb_strtolower(trim($email));
        $user = Db::one('SELECT * FROM bookkeeping_users WHERE auth_subject = ?', [$subject]);
        $superAdmins = array_map('mb_strtolower', (array) App::config('super_admin_emails', []));
        $isFirst = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_users') === 0;
        if (!$user) {
            $id = Db::insert('bookkeeping_users', [
                'auth_subject' => $subject,
                'email' => $email,
                'name' => $name ?: $email,
                'is_super_admin' => ($isFirst || in_array($email, $superAdmins, true)) ? 1 : 0,
                'locale' => I18n::locale(),
            ]);
            $user = Db::one('SELECT * FROM bookkeeping_users WHERE id = ?', [$id]);
            self::$user = $user;
            Audit::log(null, 'user', $id, 'created', null, ['email' => $email]);
        } elseif (!$user['is_active']) {
            throw new HttpException(403, 'Account disabled');
        }
        Db::run('UPDATE bookkeeping_users SET email = ?, last_login_at = UTC_TIMESTAMP(), is_super_admin = GREATEST(is_super_admin, ?) WHERE id = ?', [
            $email, in_array($email, $superAdmins, true) ? 1 : 0, $user['id'],
        ]);
        // Claim invitations sent to this e-mail address.
        if ($email !== '') {
            $pending = Db::all('SELECT id, tenant_id FROM bookkeeping_memberships WHERE user_id IS NULL AND invited_email = ?', [$email]);
            foreach ($pending as $p) {
                $exists = Db::value('SELECT id FROM bookkeeping_memberships WHERE tenant_id = ? AND user_id = ?', [$p['tenant_id'], $user['id']]);
                if ($exists) {
                    Db::run('DELETE FROM bookkeeping_memberships WHERE id = ?', [$p['id']]);
                } else {
                    Db::update('bookkeeping_memberships', ['user_id' => $user['id']], ['id' => $p['id']]);
                }
            }
        }
        if ($email !== '') {
            \App\Services\ClientService::claimInvites((int) $user['id'], $email);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['locale'] = $user['locale'];
        self::$loaded = false;
        return self::user();
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        self::$user = null;
        self::$loaded = true;
    }

    public static function require(): array
    {
        $u = self::user();
        if (!$u) {
            throw new HttpException(401);
        }
        return $u;
    }

    public static function requireSuperAdmin(): void
    {
        self::require();
        if (!self::isSuperAdmin()) {
            throw new HttpException(403);
        }
    }
}
