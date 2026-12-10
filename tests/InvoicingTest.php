<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\CustomerService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\VoucherService;

function inv_rows(int $voucherId): array
{
    $out = [];
    foreach (VoucherService::find((int) Db::value('SELECT tenant_id FROM bookkeeping_vouchers WHERE id = ?', [$voucherId]), $voucherId)['rows'] as $r) {
        $out[(int) $r['account_number']] = (int) $r['debit_ore'] - (int) $r['credit_ore'];
    }
    ksort($out);
    return $out;
}

function inv_setup(string $method = 'invoice'): array
{
    $t = make_company();
    Db::update('bookkeeping_tenants', ['accounting_method' => $method], ['id' => $t]);
    $c = CustomerService::save($t, ['name' => 'Kund AB', 'email' => 'kund@example.com', 'address_line1' => 'Gatan 1', 'postal_code' => '111 22', 'city' => 'Stockholm', 'payment_terms' => 30]);
    $consult = ProductService::save($t, ['name' => 'Konsulttimme', 'unit' => 'tim', 'price' => '1 000', 'vat_rate' => 25]);
    $book = ProductService::save($t, ['name' => 'Bok', 'unit' => 'st', 'price' => '99,50', 'vat_rate' => 6, 'kind' => 'goods']);
    return [$t, $c, $consult, $book];
}

test('invoice totals: VAT per rate and rounding to whole kronor', function () {
    [$t, $c, $consult, $book] = inv_setup();
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
        ['product_id' => $consult, 'description' => 'Konsult mars', 'quantity' => '1,5', 'price' => '1000'],
        ['product_id' => $book, 'description' => 'Bok', 'quantity' => '3', 'price' => '99,50'],
    ]]);
    $inv = InvoiceService::find($t, $id);
    assert_eq('2026-03-31', $inv['due_date'], 'due date from payment terms');
    assert_eq(179850, (int) $inv['net_ore']);       // 1500 + 298.50
    assert_eq(37500 + 1791, (int) $inv['vat_ore']); // 375 + 17.91
    assert_eq(-41, (int) $inv['rounding_ore']);     // 2 191.41 -> 2 191
    assert_eq(219100, (int) $inv['total_ore']);
    assert_eq(3001, (int) $inv['rows'][0]['account_number']);
    assert_eq(3003, (int) $inv['rows'][1]['account_number']);
});

test('issue invoice (faktureringsmetoden) books 1510/30xx/26xx, payment books 1930/1510', function () {
    [$t, $c, $consult, $book] = inv_setup('invoice');
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
        ['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1,5', 'price' => '1000'],
        ['product_id' => $book, 'description' => 'Bok', 'quantity' => '3', 'price' => '99,50'],
    ]]);
    InvoiceService::settings($t);
    Db::update('bookkeeping_invoice_settings', ['next_number' => 1001], ['tenant_id' => $t]);
    $inv = InvoiceService::issue($t, $id);
    assert_eq(1001, (int) $inv['number']);
    assert_eq('10017', $inv['ocr'], 'OCR with Luhn digit');
    assert_eq('issued', $inv['status']);
    assert_eq("Gatan 1\n111 22 Stockholm", $inv['customer_address']);
    assert_eq([1510 => 219100, 2611 => -37500, 2631 => -1791, 3001 => -150000, 3003 => -29850, 3740 => 41], inv_rows((int) $inv['voucher_id']));
    assert_throws('inv.error_not_draft', fn () => InvoiceService::saveDraft($t, $id, ['invoice_date' => '2026-03-01']));

    assert_throws('inv.error_payment_amount', fn () => InvoiceService::registerPayment($t, $id, '2026-03-20', 300000));
    InvoiceService::registerPayment($t, $id, '2026-03-20', 100000);
    $inv = InvoiceService::find($t, $id);
    assert_eq('issued', $inv['status']);
    assert_eq([1510 => -100000, 1930 => 100000], inv_rows((int) $inv['payments'][0]['voucher_id']));
    InvoiceService::registerPayment($t, $id, '2026-03-25', 119100);
    assert_eq('paid', InvoiceService::find($t, $id)['status']);
    // next number continues
    $id2 = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-02', 'rows' => [['product_id' => $consult, 'description' => 'x', 'quantity' => '1', 'price' => '1000']]]);
    assert_eq(1002, (int) InvoiceService::issue($t, $id2)['number']);
});

test('kontantmetoden: nothing booked on issue, payments book sales and VAT pro rata', function () {
    [$t, $c, $consult, $book] = inv_setup('cash');
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
        ['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1,5', 'price' => '1000'],
        ['product_id' => $book, 'description' => 'Bok', 'quantity' => '3', 'price' => '99,50'],
    ]]);
    $inv = InvoiceService::issue($t, $id);
    assert_eq(null, $inv['voucher_id']);
    InvoiceService::registerPayment($t, $id, '2026-03-20', 100000);
    InvoiceService::registerPayment($t, $id, '2026-04-02', 119100);
    $inv = InvoiceService::find($t, $id);
    assert_eq('paid', $inv['status']);
    $sum = [];
    foreach ($inv['payments'] as $p) {
        $rows = inv_rows((int) $p['voucher_id']);
        assert_eq(0, array_sum($rows), 'balanced');
        foreach ($rows as $a => $v) { $sum[$a] = ($sum[$a] ?? 0) + $v; }
    }
    ksort($sum);
    assert_eq([1930 => 219100, 2611 => -37500, 2631 => -1791, 3001 => -150000, 3003 => -29850, 3740 => 41], $sum, 'payments add up to the whole invoice');
});

test('credit invoice reverses the booking and is offset against the unpaid invoice', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '2', 'price' => '1000']]]);
    InvoiceService::issue($t, $id);
    $cid = InvoiceService::createCredit($t, $id);
    $credit = InvoiceService::find($t, $cid);
    assert_eq('credit', $credit['kind']);
    assert_eq(-250000, (int) $credit['total_ore']);
    $credit = InvoiceService::issue($t, $cid);
    assert_eq([1510 => -250000, 2611 => 50000, 3001 => 200000], inv_rows((int) $credit['voucher_id']));
    assert_eq('paid', $credit['status']);
    assert_eq('paid', InvoiceService::find($t, $id)['status']);
    assert_eq(0, (int) Db::value('SELECT SUM(r.debit_ore - r.credit_ore) FROM bookkeeping_voucher_rows r WHERE r.tenant_id = ? AND r.account_number = 1510', [$t]), '1510 nets to zero');
});

test('EU customer: reverse charge, no VAT, account 3308', function () {
    [$t, , $consult] = inv_setup('invoice');
    assert_throws('inv.error_eu_vat_number', fn () => CustomerService::save($t, ['name' => 'GmbH', 'vat_type' => 'eu']));
    $c = CustomerService::save($t, ['name' => 'Kunde GmbH', 'vat_type' => 'eu', 'vat_number' => 'DE123456789', 'country' => 'DE', 'language' => 'en']);
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Consulting', 'quantity' => '1', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id);
    assert_eq(0, (int) $inv['vat_ore']);
    assert_eq([1510 => 100000, 3308 => -100000], inv_rows((int) $inv['voucher_id']));
});

test('invoices are scoped to their company and need a customer and rows to issue', function () {
    [$t, $c, $consult] = inv_setup();
    $id = InvoiceService::createDraft($t, ['invoice_date' => '2026-03-01', 'rows' => []]);
    assert_throws('inv.error_customer_required', fn () => InvoiceService::issue($t, $id));
    Db::insert('bookkeeping_users', ['auth_subject' => 'test|2', 'email' => 'x@example.com', 'name' => 'X']);
    $t2 = App\Services\TenantService::create(['name' => 'Annat AB', 'org_nr' => '556677-8899'], null, 2026);
    assert_eq(null, InvoiceService::find($t2, $id));
    assert_throws('inv.error_customer', fn () => InvoiceService::createDraft($t2, ['customer_id' => $c, 'invoice_date' => '2026-03-01']));
});

test('e-mail carries the personal link and read pixel; views and downloads are logged', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id);
    assert_true((bool) preg_match('/^[a-f0-9]{32}$/', $inv['public_token']), 'token');
    $draft = InvoiceService::emailDraft($t, $inv);
    assert_true(str_contains($draft['body'], '/i/' . $inv['public_token']), 'link in default body');
    $dir = sys_get_temp_dir() . '/bookkeeping-test-storage/logs/mail';
    array_map('unlink', glob("$dir/*.eml") ?: []);
    InvoiceService::email($t, $id, 'kund@example.com', 'Faktura', 'Hej utan länk', true);
    $eml = (string) file_get_contents((glob("$dir/*.eml") ?: [''])[0]);
    assert_true(str_contains($eml, 'Content-Type: application/pdf'), 'pdf attached');
    assert_true(str_contains($eml, 'text/html'), 'html part');
    assert_eq('emailed', InvoiceService::events($t, $id)[0]['event']);
    assert_eq(null, InvoiceService::byToken(str_repeat('0', 32)));
    $byToken = InvoiceService::byToken($inv['public_token']);
    assert_eq($id, (int) $byToken['id']);
    InvoiceService::logEvent($byToken, 'downloaded');
    assert_eq('downloaded', InvoiceService::events($t, $id)[0]['event']);
    assert_true(InvoiceService::looksAutomated('Mozilla/5.0 (compatible; Microsoft Office SafeLinks)'));
    assert_true(!InvoiceService::looksAutomated('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0) Safari/604.1'));
});

test('test companies: invoice PDF and e-mail are marked TEST', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    Db::update('bookkeeping_tenants', ['is_test' => 1], ['id' => $t]);
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id);
    assert_true(str_contains(App\Services\InvoicePdfService::html($t, $inv), 'TESTFAKTURA'), 'pdf stamped');
    $dir = sys_get_temp_dir() . '/bookkeeping-test-storage/logs/mail';
    array_map('unlink', glob("$dir/*.eml") ?: []);
    InvoiceService::email($t, $id, 'kund@example.com', 'Faktura 1', 'Hej');
    $eml = (string) file_get_contents((glob("$dir/*.eml") ?: [''])[0]);
    assert_true(str_contains($eml, 'Subject: [TEST] Faktura 1'), 'subject prefixed');
});

test('e-mail: falls back to the customer e-mail added after issue, embeds the logo', function () {
    [$t, , $consult] = inv_setup('invoice');
    $c = CustomerService::save($t, ['name' => 'Utan mejl AB']);
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id);
    assert_eq('', InvoiceService::emailDraft($t, $inv)['to']);
    CustomerService::save($t, ['id' => $c, 'name' => 'Utan mejl AB', 'email' => 'sen@example.com', 'is_active' => 1]);
    assert_eq('sen@example.com', InvoiceService::emailDraft($t, InvoiceService::find($t, $id))['to']);
    $png = tempnam(sys_get_temp_dir(), 'logo');
    $im = imagecreatetruecolor(20, 10); imagepng($im, $png);
    App\Services\InvoicePdfService::storeLogo($t, $png);
    $dir = sys_get_temp_dir() . '/bookkeeping-test-storage/logs/mail';
    array_map('unlink', glob("$dir/*.eml") ?: []);
    InvoiceService::email($t, $id, 'sen@example.com', 'Faktura', 'Hej');
    assert_true(!str_contains((string) file_get_contents((glob("$dir/*.eml") ?: [''])[0]), 'application/pdf'), 'no PDF by default');
    $eml = (string) file_get_contents((glob("$dir/*.eml") ?: [''])[0]);
    assert_true(str_contains($eml, 'Content-ID: <company-logo>'), 'logo embedded');
    assert_true(str_contains(App\Services\InvoicePdfService::html($t, InvoiceService::find($t, $id)), 'data:image/png;base64'), 'logo on invoice');
});

test('e-mail: link only by default, PDF attached for customers who want it', function () {
    [$t, , $consult] = inv_setup('invoice');
    $c = CustomerService::save($t, ['name' => 'Vill ha PDF AB', 'email' => 'pdf@example.com', 'attach_pdf' => '1']);
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id);
    assert_true(InvoiceService::emailDraft($t, $inv)['attach_pdf'], 'customer default');
    [, $c2] = [null, CustomerService::save($t, ['name' => 'Länk AB'])];
    assert_eq(0, (int) CustomerService::find($t, $c2)['attach_pdf']);
});

test('voucher series: new company gets A–E, invoices book to B and payments to C, rows classify D/E', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    assert_eq(['A', 'B', 'C', 'D', 'E'], array_column(Db::all('SELECT code FROM bookkeeping_voucher_series WHERE tenant_id = ? ORDER BY code', [$t]), 'code'));
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [
        ['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '1', 'price' => '1000'],
    ]]);
    $inv = InvoiceService::issue($t, $id);
    $v = Db::one('SELECT series, number FROM bookkeeping_vouchers WHERE id = ?', [$inv['voucher_id']]);
    assert_eq(['B', 1], [$v['series'], (int) $v['number']], 'invoice voucher in B');
    InvoiceService::registerPayment($t, $id, '2026-03-20', 125000, 1930);
    $pv = Db::one('SELECT v.series, v.number FROM bookkeeping_invoice_payments p JOIN bookkeeping_vouchers v ON v.id = p.voucher_id WHERE p.invoice_id = ?', [$id]);
    assert_eq(['C', 1], [$pv['series'], (int) $pv['number']], 'payment voucher in C');

    $cl = fn (array $rows) => App\Services\VoucherSeries::classify(array_map(fn ($r) => ['account' => $r[0], 'debit' => $r[1], 'credit' => $r[2]], $rows));
    assert_eq('D', $cl([['5410', '800', ''], ['2641', '200', ''], ['2440', '', '1000']]), 'supplier invoice');
    assert_eq('E', $cl([['2440', '1000', ''], ['1930', '', '1000']]), 'supplier payment');
    assert_eq('C', $cl([['1930', '1000', ''], ['1510', '', '1000']]), 'customer payment');
    assert_eq('B', $cl([['1510', '1250', ''], ['3001', '', '1000'], ['2611', '', '250']]), 'customer invoice');
    assert_eq('A', $cl([['6570', '50', ''], ['1930', '', '50']]), 'bank fee');
});
