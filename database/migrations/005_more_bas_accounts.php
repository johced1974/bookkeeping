<?php
// Add the extended set of common BAS accounts (e.g. 3041) to every existing company. Existing accounts are untouched.
return static function (): void {
    foreach (App\Core\Db::all('SELECT id FROM bookkeeping_tenants') as $t) {
        App\Services\AccountService::importBas((int) $t['id']);
    }
};
