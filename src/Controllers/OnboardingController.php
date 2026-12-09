<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/** Remembers, per user, that the welcome screen is hidden and which page tours have been seen. */
final class OnboardingController extends Controller
{
    public const PAGES = ['dashboard', 'vouchers', 'editor', 'vat', 'reports', 'accounts', 'sie', 'api', 'years', 'members'];

    public static function state(?array $user): array
    {
        $s = json_decode((string) ($user['onboarding_json'] ?? ''), true);
        return is_array($s) ? $s + ['welcome_hidden' => false, 'tours' => []] : ['welcome_hidden' => false, 'tours' => []];
    }

    public function save(Request $r): Response
    {
        $user = Auth::user();
        if (!$user) {
            throw new HttpException(401);
        }
        $s = self::state($user);
        if (array_key_exists('welcome_hidden', $r->post)) {
            $s['welcome_hidden'] = (bool) $r->post['welcome_hidden'];
        }
        $tour = (string) ($r->post['tour_done'] ?? '');
        if (in_array($tour, self::PAGES, true)) {
            $s['tours'][$tour] = true;
        }
        if (!empty($r->post['reset_tours'])) {
            $s['tours'] = [];
        }
        Db::run('UPDATE bookkeeping_users SET onboarding_json = ? WHERE id = ?', [json_encode($s), $user['id']]);
        return Response::json(['ok' => true]);
    }
}
