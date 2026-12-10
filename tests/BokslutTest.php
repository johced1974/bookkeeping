<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\ClosingService;
use App\Services\FiscalYearService;
use App\Services\Ink2Service;
use App\Services\Sie4Service;
use App\Services\VoucherService;
use App\Services\YearCheckService;

function check_level(array $run, string $key): ?string
{
    foreach ($run['checks'] as $c) {
        if ($c['key'] === $key) {
            return $c['level'];
        }
    }
    return null;
}

/** A small AB year: sales 100 000, costs 30 000 incl. 2 000 non-deductible representation. */
function bokslut_year(int $t): array
{
    $y = FiscalYearService::current($t);
    FiscalYearService::setOpeningBalances($t, (int) $y['id'], [1930 => 5000000, 2081 => -2500000, 2091 => -2500000]);
    VoucherService::createPosted($t, v('2026-03-01', 'Försäljning', [[1930, '100000', ''], [3041, '', '100000']]));
    VoucherService::createPosted($t, v('2026-04-01', 'Konsult', [[6550, '28000', ''], [1930, '', '28000']]));
    VoucherService::createPosted($t, v('2026-05-01', 'Representation', [[6072, '2000', ''], [1930, '', '2000']]));
    return FiscalYearService::find($t, (int) $y['id']);
}

test('bokslut: INK2R values, K2 statements balance, tax with non-deductible costs', function () {
    $t = make_company();
    $y = bokslut_year($t);
    $b = Ink2Service::fromBooks($t, $y);
    assert_eq(10000000, $b['values']['7410'], 'net sales');
    assert_eq(3000000, $b['values']['7513'], 'other external');
    assert_eq(12000000, $b['values']['7281'], 'cash');
    assert_eq(2500000, $b['values']['7301'], 'restricted equity');
    assert_eq(9500000, $b['values']['7302'], 'free equity incl. result');
    assert_eq(7000000, $b['values']['7450'], 'profit');
    $st = Ink2Service::statements($b['values']);
    assert_eq($st['assets'], $st['liab'], 'balance sheet balances');
    assert_eq(7000000, $st['result']);
    $tax = Ink2Service::tax($t, $y, []);
    assert_eq(200000, $tax['nondeductible'], '6072 counted');
    assert_eq(7200000, $tax['surplus']);
    assert_eq(1483200, $tax['tax'], '20.6 % of 72 000');
    assert_eq(1800000, $tax['max_allocation'], '25 % of 72 000');
    assert_eq(72000, $tax['ink2']['7104']);
    assert_eq(2000, $tax['ink2s']['7653']);
});

test('bokslut: closing vouchers as drafts, then result moved to 2099', function () {
    $t = make_company();
    $y = bokslut_year($t);
    $id = ClosingService::createVoucher($t, $y, 'allocation', 1000000);
    VoucherService::post($t, $id);
    $tax = Ink2Service::tax($t, $y, ClosingService::find($t, (int) $y['id'])['data']);
    assert_eq(6200000, $tax['surplus'], 'allocation reduces surplus');
    $id = ClosingService::createVoucher($t, $y, 'tax');
    assert_eq('draft', VoucherService::find($t, $id)['status']);
    VoucherService::post($t, $id);
    assert_eq(0, Ink2Service::tax($t, $y, [])['tax_to_book'], 'tax booked');
    $result = Ink2Service::fromBooks($t, $y)['result'];
    assert_eq(6000000 - 1277200, $result, 'result after allocation and tax');
    VoucherService::post($t, ClosingService::createVoucher($t, $y, 'result'));
    $after = Ink2Service::fromBooks($t, $y);
    assert_eq($result, $after['result'], '8999 is not part of the result');
    $st = Ink2Service::statements($after['values']);
    assert_eq($st['assets'], $st['liab']);
    $run = YearCheckService::run($t, $y);
    assert_eq(0, $run['errors'], 'no errors');
    assert_eq('ok', check_level($run, 'tax_booked'));
});

test('bokslut: year check finds an IB gap and fixes it on 2099', function () {
    $t = make_company();
    $y = FiscalYearService::current($t);
    // Like an import from Fortnox where the previous year's result was never booked to equity.
    Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $y['id'], 'tenant_id' => $t, 'account_number' => 1930, 'amount_ore' => 1000000]);
    Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $y['id'], 'tenant_id' => $t, 'account_number' => 2081, 'amount_ore' => -2500000]);
    Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $y['id'], 'tenant_id' => $t, 'account_number' => 1510, 'amount_ore' => 3727562]);
    $y = FiscalYearService::find($t, (int) $y['id']);
    $run = YearCheckService::run($t, $y);
    assert_eq('error', check_level($run, 'ib_unbalanced'));
    assert_eq('error', check_level($run, 'balance_sheet'));
    $fixed = YearCheckService::fixIbGap($t, $y, 2099);
    assert_eq(-2227562, $fixed, 'gap of 22 275,62 credited to 2099');
    $run = YearCheckService::run($t, $y);
    assert_eq('ok', check_level($run, 'ib_balanced'));
    assert_eq('ok', check_level($run, 'balance_sheet'));
    assert_eq('warn', check_level($run, 'prev_result_undisposed'));
});

test('bokslut: IB compared with previous year UB in the system', function () {
    $t = make_company(2025);
    VoucherService::createPosted($t, v('2025-05-01', 'Försäljning', [[1930, '1000', ''], [3041, '', '1000']]));
    $y26 = FiscalYearService::find($t, FiscalYearService::createNext($t));
    assert_eq('ok', check_level(YearCheckService::run($t, $y26), 'ib_vs_prev_ub'));
    $y25 = FiscalYearService::forDate($t, '2025-06-01');
    VoucherService::createPosted($t, v('2025-12-31', 'Sen faktura', [[1510, '500', ''], [3041, '', '500']]));
    $run = YearCheckService::run($t, $y26);
    assert_eq('error', check_level($run, 'ib_vs_prev_ub'));
    FiscalYearService::carryOver($t, (int) $y26['id']);
    assert_eq('ok', check_level(YearCheckService::run($t, $y26), 'ib_vs_prev_ub'));
    assert_true($y25 !== null);
});

test('bokslut: SRU files round-trip and an uploaded SRU feeds comparison and checks', function () {
    $t = make_company();
    $y = bokslut_year($t);
    $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$t]);
    $tax = Ink2Service::tax($t, $y, []);
    $files = Ink2Service::sruFiles($tenant, $y, Ink2Service::fromBooks($t, $y)['values'], $tax, new DateTimeImmutable('2027-03-01 10:00:00'));
    assert_true(str_contains($files['info'], '#ORGNR 165566778899'), 'org nr with 16 prefix');
    assert_true(str_contains($files['blanketter'], "#BLANKETT INK2R-2026P4\r\n"), 'INK2R block');
    assert_true(str_contains($files['blanketter'], "#UPPGIFT 7410 100000\r\n"), 'net sales in kronor');
    assert_true(str_contains($files['blanketter'], "#UPPGIFT 7104 72000\r\n"), 'INK2 surplus');
    assert_true(str_ends_with($files['blanketter'], "#FIL_SLUT\r\n"));
    $p = Ink2Service::parseSru($files['blanketter']);
    assert_eq('2026P4', $p['period']);
    assert_eq('2026-12-31', $p['end']);
    assert_eq(100000, $p['forms']['INK2R']['7410']);

    // Next year: upload this year's SRU as an "earlier bokslut" in a company without 2026 in the books.
    $t2 = \App\Services\TenantService::create(['name' => 'Nästa AB', 'org_nr' => '556677-8899', 'vat_registered' => '1', 'vat_period' => 'quarter'], \App\Core\Auth::id(), 2027);
    $tmp = tempnam(sys_get_temp_dir(), 'sru');
    file_put_contents($tmp, $files['blanketter']);
    $docId = ClosingService::upload($t2, $tmp, 'BLANKETTER.SRU');
    assert_eq('2026-12-31', ClosingService::document($t2, $docId)['period_end']);
    $y27 = FiscalYearService::current($t2);
    FiscalYearService::setOpeningBalances($t2, (int) $y27['id'], [1930 => 12000000, 2081 => -2500000, 2099 => -9500000]);
    $y27 = FiscalYearService::find($t2, (int) $y27['id']);
    $run = YearCheckService::run($t2, $y27);
    assert_eq('ok', check_level($run, 'ib_vs_archive'), 'IB matches uploaded SRU');
    FiscalYearService::setOpeningBalances($t2, (int) $y27['id'], [1930 => 11000000, 2081 => -2500000, 2099 => -8500000]);
    $run = YearCheckService::run($t2, FiscalYearService::find($t2, (int) $y27['id']));
    assert_eq('error', check_level($run, 'ib_vs_archive'), 'mismatch found');

    $ar = ClosingService::annualReport($t2, $y27);
    assert_eq('2026', $ar['prevLabel'], 'comparison year from the uploaded SRU');
    assert_eq(10000000, $ar['prev']['net_sales']);
    @unlink($tmp);
});

test('bokslut: "Skapa bokslut" prefills from an AI-read earlier annual report', function () {
    $t = make_company();
    $y = FiscalYearService::current($t);
    Db::insert('bookkeeping_closing_documents', [
        'tenant_id' => $t, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'kind' => 'annual_report', 'original_name' => 'ar2025.pdf',
        'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'storage_path' => 'x.pdf',
        'extracted_json' => json_encode(['source' => 'ai', 'business_description' => 'Bolaget säljer konsulttjänster.', 'registered_office' => 'Stockholm',
            'accounting_principles' => 'Enligt K2.', 'average_employees' => 1, 'board' => [['name' => 'Anna Andersson', 'role' => 'Styrelseledamot']],
            'values' => [['code' => '7410', 'amount' => 80000], ['code' => '7450', 'amount' => 20000], ['code' => '7281', 'amount' => 45000], ['code' => '7301', 'amount' => 25000], ['code' => '7302', 'amount' => 20000]],
            'previous_values' => [], 'multi_year' => [['year_label' => '2024', 'net_sales' => 60000, 'result_after_financial' => 10000, 'solidity_percent' => 70.5]]]),
    ]);
    $c = ClosingService::create($t, $y);
    assert_eq('Bolaget säljer konsulttjänster.', $c['data']['business_description']);
    assert_eq('Anna Andersson, Styrelseledamot', $c['data']['board']);
    assert_eq('doc:ar2025.pdf', $c['data']['prefilled_from']);
    $ar = ClosingService::annualReport($t, $y);
    assert_eq(8000000, $ar['prev']['net_sales'], 'comparison from the AI-read report');
    assert_eq(['2026', '2025', '2024'], array_column($ar['multi'], 'label'));
});

test('SIE import keeps SRU codes from the old system', function () {
    $t = make_company(2025);
    $sie = "#FLAGGA 0\r\n#SIETYP 4\r\n#ORGNR 556677-8899\r\n#RAR 0 20250101 20251231\r\n#KONTO 1930 \"Bank\"\r\n#SRU 1930 7281\r\n#KONTO 6250 \"Porto\"\r\n#SRU 6250 7513\r\n#KONTO 3041 \"Försäljning\"\r\n#SRU 3041 7410\r\n"
        . "#VER \"A\" 1 20250105 \"Test\"\r\n{\r\n#TRANS 1930 {} 100.00\r\n#TRANS 3041 {} -100.00\r\n}\r\n";
    Sie4Service::import($t, $sie);
    assert_eq('7513', Db::value('SELECT sru_code FROM bookkeeping_accounts WHERE tenant_id = ? AND number = 6250', [$t]));
});

test('bokslut: period guessed from file name, same file uploaded twice is kept once', function () {
    assert_eq('2021-12-31', ClosingService::periodFromName('Cederberg & Associates AB-bokslut-2021-12.pdf'));
    assert_eq('2023-06-30', ClosingService::periodFromName('arsredovisning_202306.pdf'));
    assert_eq('2023-12-31', ClosingService::periodFromName('ÅR 2023.pdf'));
    assert_eq(null, ClosingService::periodFromName('scan.pdf'));
    $t = make_company();
    $tmp = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF");
    $a = ClosingService::upload($t, $tmp, 'bokslut-2024-12.pdf');
    $b = ClosingService::upload($t, $tmp, 'kopia.pdf');
    assert_eq($a, $b);
    assert_eq('2024-12-31', ClosingService::document($t, $a)['period_end']);
    @unlink($tmp);
});

test('bokslut: a document from another company is flagged and not used until accepted', function () {
    $t = make_company(); // Testbolaget AB, 556677-8899
    assert_eq('ok', ClosingService::companyCheck($t, '165566778899', null), 'SRU form of org nr');
    assert_eq('ok', ClosingService::companyCheck($t, 'SE556677889901', null), 'VAT number');
    assert_eq('ok', ClosingService::companyCheck($t, null, 'TESTBOLAGET aktiebolag'), 'name without legal form');
    assert_eq('mismatch', ClosingService::companyCheck($t, '556745-0589', 'Testbolaget AB'), 'org nr wins over name');
    assert_eq('mismatch', ClosingService::companyCheck($t, null, 'Annat Bolag AB'));
    assert_eq('unknown', ClosingService::companyCheck($t, null, null));

    $y = FiscalYearService::current($t);
    $tenant = ['name' => 'Annat Bolag AB', 'org_nr' => '556745-0589', 'address_line1' => '', 'postal_code' => '', 'city' => '', 'email' => ''];
    $files = Ink2Service::sruFiles($tenant, FiscalYearService::find($t, (int) $y['id']), ['7410' => 5000000], ['surplus' => 0, 'deficit' => 0, 'values' => []] + Ink2Service::tax($t, $y, []), new DateTimeImmutable('2026-03-01'));
    $tmp = tempnam(sys_get_temp_dir(), 'sru');
    file_put_contents($tmp, str_replace('2026P4', '2025P4', $files['blanketter']));
    $id = ClosingService::upload($t, $tmp, 'BLANKETTER.SRU');
    $d = ClosingService::document($t, $id);
    assert_eq('mismatch', $d['extracted']['company_check']);
    assert_true(!$d['usable'], 'not usable');
    assert_eq(null, ClosingService::previousFromArchive($t, $y), 'ignored for comparison');
    ClosingService::acceptCompany($t, $id);
    assert_true(ClosingService::document($t, $id)['usable'], 'usable after accept');
    @unlink($tmp);
});

test('bokslut: "Hämta IB från bokslutet" fills an empty IB from the uploaded previous bokslut', function () {
    $t = make_company();
    $y = FiscalYearService::current($t);
    Db::insert('bookkeeping_closing_documents', [
        'tenant_id' => $t, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'kind' => 'annual_report', 'original_name' => 'ar2025.pdf',
        'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('b', 64), 'storage_path' => 'x.pdf',
        'extracted_json' => json_encode(['source' => 'ai', 'org_nr' => '556677-8899', 'values' => [
            ['code' => '7281', 'amount' => 2001], ['code' => '7301', 'amount' => 100000], ['code' => '7302', 'amount' => -202575],
            ['code' => '7369', 'amount' => 89575], ['code' => '7370', 'amount' => 15001], ['code' => '7550', 'amount' => 30000],
        ]]),
    ]);
    $run = YearCheckService::run($t, $y);
    assert_eq('error', check_level($run, 'ib_vs_archive'));
    $plan = ClosingService::openingFromArchive($t, $y);
    $byAcc = array_column($plan['rows'], 'kr', 'account');
    assert_eq(['1930' => 2001, '2081' => 100000, '2099' => -30000, '2091' => -172575, '2890' => 89575, '2990' => 15001], array_map('intval', $byAcc) + [], 'suggested accounts');
    $lines = array_map(fn ($r) => ['account' => $r['account'], 'side' => $r['side'], 'amount' => number_format($r['kr'], 0, ',', "\u{00A0}")], $plan['rows']);
    assert_eq(6, ClosingService::applyOpening($t, $y, $lines));
    $ib = FiscalYearService::openingBalances($t, (int) $y['id']);
    assert_eq(200100, $ib[1930]);
    assert_eq(3000000, $ib[2099], 'loss is a debit on 2099');
    assert_eq('ok', check_level(YearCheckService::run($t, $y), 'ib_vs_archive'), 'check passes after');
    $bad = $lines; $bad[0]['amount'] = '1';
    try { ClosingService::applyOpening($t, $y, $bad); assert_true(false, 'unbalanced accepted'); } catch (\App\Core\ValidationException $e) { assert_true(true); }
});
