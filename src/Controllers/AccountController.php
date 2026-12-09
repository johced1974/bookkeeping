<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\AccountService;

final class AccountController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        $q = trim((string) $r->input('q', ''));
        $accounts = AccountService::all(Tenant::id());
        if ($q !== '') {
            $accounts = array_values(array_filter($accounts, fn ($a) => str_starts_with((string) $a['number'], $q)
                || mb_stripos($a['name_sv'], $q) !== false || mb_stripos($a['name_en'], $q) !== false));
        }
        return $this->view('accounts/index', ['accounts' => $accounts, 'q' => $q, 'boxes' => AccountService::VAT_BOXES]);
    }

    public function save(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        AccountService::save(Tenant::id(), $r->post);
        $this->flash('common.saved');
        return $this->redirect('accounts', ['q' => (string) ($r->post['number'] ?? '')]);
    }

    /** JSON: create an account inline from the voucher editor. Existing accounts are never overwritten here. */
    public function apiCreate(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $tid = Tenant::id();
        $number = (int) ($r->post['number'] ?? 0);
        if (\App\Core\Db::value('SELECT 1 FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tid, $number])) {
            throw new \App\Core\ValidationException('accounts.already_exists', ['number' => $number]);
        }
        AccountService::save($tid, ['number' => $number, 'name_sv' => $r->post['name'] ?? '', 'name_en' => '', 'vat_box' => $r->post['vat_box'] ?? '', 'vat_rate' => $r->post['vat_rate'] ?? '', 'is_active' => 1]);
        $a = \App\Core\Db::one('SELECT * FROM bookkeeping_accounts WHERE tenant_id = ? AND number = ?', [$tid, $number]);
        return Response::json(['n' => (int) $a['number'], 'name' => AccountService::name($a), 'vat' => $a['vat_box'], 'r' => $a['vat_rate'] !== null ? (int) $a['vat_rate'] : null]);
    }

    public function importBas(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $n = AccountService::importBas(Tenant::id());
        $this->flash('accounts.imported', ['count' => $n]);
        return $this->redirect('accounts');
    }
}
