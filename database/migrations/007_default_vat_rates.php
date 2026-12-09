<?php
// Give existing companies the default VAT rates (only where none is set yet).
return static function (): void {
    foreach (App\Core\Db::all('SELECT id, tenant_id, number, name_sv FROM bookkeeping_accounts WHERE vat_rate IS NULL') as $a) {
        $r = App\Services\AccountService::defaultVatRate((int) $a['number'], (string) $a['name_sv']);
        if ($r !== null) {
            App\Core\Db::run('UPDATE bookkeeping_accounts SET vat_rate = ? WHERE id = ?', [$r, $a['id']]);
        }
    }
};
