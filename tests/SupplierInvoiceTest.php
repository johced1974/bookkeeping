<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\StatementService;
use App\Services\SupplierInvoiceService;
use App\Services\VoucherService;

/** A supplier invoice as the editor saves it: 1 000 + 250 VAT on 2440, with the invoice fields. */
function sinv_make(int $t, array $fields = [], string $total = '1250'): array
{
    $net = (string) round((float) $total / 1.25, 2);
    $vat = (string) round((float) $total - (float) $net, 2);
    $vid = VoucherService::createDraft($t, ['date' => $fields['invoice_date'] ?? '2026-03-01', 'series' => 'D', 'description' => 'Elbolaget AB el mars', 'rows' => [
        ['account' => '5020', 'debit' => $net], ['account' => '2641', 'debit' => $vat], ['account' => '2440', 'credit' => $total],
    ]]);
    $s = SupplierInvoiceService::syncFromEditor($t, $vid, $fields + ['enabled' => true, 'supplier' => 'Elbolaget AB', 'number' => '88123', 'invoice_date' => '2026-03-01', 'due_date' => '2026-03-31', 'ocr' => '4455667788']);
    return [$vid, $s];
}

test('supplier invoices: editor fields are saved, amount taken from 2440, and removed when unticked', function () {
    $t = make_company();
    [$vid, $s] = sinv_make($t);
    assert_eq(125000, (int) $s['total_ore'], 'total from the 2440 row');
    assert_eq('88123', $s['invoice_number']);
    assert_eq('2026-03-31', $s['due_date']);
    SupplierInvoiceService::syncFromEditor($t, $vid, ['enabled' => true, 'supplier' => 'Elbolaget AB', 'due_date' => 'nonsense', 'total' => '1 300,00']);
    $s = SupplierInvoiceService::forVoucher($t, $vid);
    assert_eq(null, $s['due_date'], 'bad date left empty, not rejected');
    assert_eq(130000, (int) $s['total_ore']);
    SupplierInvoiceService::syncFromEditor($t, $vid, null);
    assert_true(SupplierInvoiceService::forVoucher($t, $vid) !== null, 'null input leaves it');
    SupplierInvoiceService::syncFromEditor($t, $vid, ['enabled' => false]);
    assert_eq(null, SupplierInvoiceService::forVoucher($t, $vid));
});

test('supplier invoices: list filters, overdue reminder and payment in series E (faktureringsmetoden)', function () {
    $t = make_company();
    [$vid1, $a] = sinv_make($t, ['due_date' => date('Y-m-d', strtotime('-5 days')), 'invoice_date' => '2026-03-01']);
    [$vid2, $b] = sinv_make($t, ['number' => '99', 'supplier' => 'Hyresvärden AB', 'due_date' => date('Y-m-d', strtotime('+3 days')), 'invoice_date' => '2026-04-01'], '5000');
    VoucherService::post($t, $vid1);
    $r = SupplierInvoiceService::reminders($t);
    assert_eq(1, $r['overdue']);
    assert_eq(125000, $r['overdue_ore']);
    assert_eq(1, $r['due_soon']);
    assert_eq(2, count(SupplierInvoiceService::list($t, ['status' => 'unpaid'])));
    assert_eq('overdue', SupplierInvoiceService::list($t, ['status' => 'overdue'])[0]['state']);
    assert_eq(1, count(SupplierInvoiceService::list($t, ['status' => 'all', 'from' => '2026-03-15'])), 'date filter on invoice date');
    assert_eq('Hyresvärden AB', SupplierInvoiceService::list($t, ['status' => 'all', 'sort' => 'amount', 'dir' => 'desc'])[0]['supplier_name']);

    $pay = SupplierInvoiceService::registerPayment($t, (int) $a['id'], '2026-04-02', 1930);
    $pv = VoucherService::find($t, $pay);
    assert_eq('E', $pv['series']);
    assert_eq('posted', $pv['status']);
    assert_eq([2440, 1930], array_map(fn ($r) => (int) $r['account_number'], $pv['rows']));
    assert_eq('paid', SupplierInvoiceService::find($t, (int) $a['id'])['status']);
    assert_eq(0, SupplierInvoiceService::reminders($t)['overdue']);
    assert_throws('sinv.already_paid', fn () => SupplierInvoiceService::registerPayment($t, (int) $a['id'], '2026-04-02', 1930));

    // The second bill was never booked: paying it books it first (D), then the payment (E).
    SupplierInvoiceService::registerPayment($t, (int) $b['id'], '2026-04-05', 1930);
    assert_eq('posted', VoucherService::find($t, $vid2)['status']);
    assert_eq('D', VoucherService::find($t, $vid2)['series']);
    $debt = (int) Db::value('SELECT SUM(credit_ore - debit_ore) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id WHERE v.tenant_id = ? AND v.status = \'posted\' AND r.account_number = 2440', [$t]);
    assert_eq(0, $debt, '2440 cleared');

    // Undo: the payment is reversed and the bill is open again.
    SupplierInvoiceService::undoPayment($t, (int) $a['id']);
    assert_eq('unpaid', SupplierInvoiceService::find($t, (int) $a['id'])['status']);
    assert_eq($pay, (int) VoucherService::find($t, $pay)['id']);
    assert_true(VoucherService::find($t, $pay)['reversed_by_voucher_id'] !== null, 'payment reversed');
});

test('supplier invoices: kontantmetoden books the bill on the payment day against the bank', function () {
    $t = make_company();
    Db::update('bookkeeping_tenants', ['accounting_method' => 'cash'], ['id' => $t]);
    [$vid, $s] = sinv_make($t);
    $pay = SupplierInvoiceService::registerPayment($t, (int) $s['id'], '2026-03-28', 1930);
    assert_eq($vid, $pay, 'the bill itself becomes the payment voucher');
    $v = VoucherService::find($t, $vid);
    assert_eq('posted', $v['status']);
    assert_eq('E', $v['series']);
    assert_eq('2026-03-28', $v['voucher_date']);
    assert_eq([5020, 2641, 1930], array_map(fn ($r) => (int) $r['account_number'], $v['rows']));

    SupplierInvoiceService::undoPayment($t, (int) $s['id']);
    $s = SupplierInvoiceService::find($t, (int) $s['id']);
    assert_eq('unpaid', $s['status']);
    $draft = VoucherService::find($t, (int) $s['voucher_id']);
    assert_eq('draft', $draft['status'], 'a new draft holds the unpaid bill');
    assert_eq([5020, 2641, 2440], array_map(fn ($r) => (int) $r['account_number'], $draft['rows']));
});

test('supplier invoices: bank withdrawals check off bills by OCR, amount + name, and small rounding', function () {
    $t = make_company();
    [$vid1, $a] = sinv_make($t);
    [$vid2, $b] = sinv_make($t, ['supplier' => 'Telia Sverige AB', 'number' => 'T-1', 'ocr' => ''], '499');
    [$vid3, $c] = sinv_make($t, ['supplier' => 'Okänd Leverantör AB', 'number' => 'X', 'ocr' => ''], '2000');
    foreach ([$vid1, $vid2, $vid3] as $v) {
        VoucherService::post($t, $v);
    }
    $mk = fn ($d, $amt, $txt) => ['date' => $d, 'amount' => $amt, 'text' => $txt, 'counterparty' => '', 'reference' => '', 'balance' => null, 'ref' => ''];
    $imp = StatementService::ingest($t, ['format' => 'csv', 'lines' => [
        $mk('2026-03-30', -125000, 'BG 5555-1234 4455667788'), // OCR
        $mk('2026-03-30', -49900, 'TELIA SVERIGE'),            // exact amount + name
        $mk('2026-03-31', -200000, 'Betalning'),                // exact amount only: proposed, not automatic
    ]], ['kind' => 'bank', 'account' => 1930]);
    assert_eq(2, StatementService::autoPaySupplierInvoices($t, $imp));
    assert_eq('paid', SupplierInvoiceService::find($t, (int) $a['id'])['status']);
    assert_eq('paid', SupplierInvoiceService::find($t, (int) $b['id'])['status']);
    $open = array_values(array_filter(StatementService::lines($t, $imp), fn ($l) => $l['status'] === 'new'));
    assert_eq(1, count($open));
    $p = json_decode((string) $open[0]['proposal_json'], true);
    assert_eq('supplier_invoice', $p['reason']);
    assert_eq(2440, $p['account']);
    // Booking the proposed line marks that bill paid as well.
    $res = StatementService::book($t, [(int) $open[0]['id']], [], true);
    assert_eq(1, $res['posted']);
    assert_eq('paid', SupplierInvoiceService::find($t, (int) $c['id'])['status']);

    // Rounding: 3 kr less than the bill goes to 3740.
    [$vid4, $d] = sinv_make($t, ['supplier' => 'Kontorsvaror AB', 'number' => '7001', 'ocr' => '99887766'], '1003');
    VoucherService::post($t, $vid4);
    $pay = SupplierInvoiceService::registerPayment($t, (int) $d['id'], '2026-04-01', 1930, 100000);
    $rows = VoucherService::find($t, $pay)['rows'];
    assert_eq(3740, (int) $rows[2]['account_number']);
    assert_eq(300, (int) $rows[2]['credit_ore']);
    [$vid5, $e] = sinv_make($t, ['supplier' => 'Stor AB', 'number' => '8001', 'ocr' => ''], '5000');
    assert_throws('sinv.amount_mismatch', fn () => SupplierInvoiceService::registerPayment($t, (int) $e['id'], '2026-04-01', 1930, 400000));
});
