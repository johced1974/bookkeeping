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

    public function importBas(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $n = AccountService::importBas(Tenant::id());
        $this->flash('accounts.imported', ['count' => $n]);
        return $this->redirect('accounts');
    }
}
