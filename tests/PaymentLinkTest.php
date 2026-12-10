<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\InvoiceService;
use App\Services\PaymentLinkService;
use App\Services\SupplierInvoiceService;
use App\Services\VoucherService;

function bal(int $t, int $acc): int
{
    return (int) Db::value("SELECT COALESCE(SUM(r.debit_ore - r.credit_ore), 0) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id WHERE v.tenant_id = ? AND v.status = 'posted' AND r.account_number = ?", [$t, $acc]);
}

test('payment links: unmatched supplier payment on 2999 is linked to a bill and can be unlinked', function () {
    $t = make_company();
    [$dv, $s] = sinv_make($t);
    VoucherService::post($t, $dv);
    $pay = VoucherService::createPosted($t, v('2026-03-29', 'Bankgiro okänd mottagare', [[2999, '1250'], [1930, '', '1250']]));
    $un = PaymentLinkService::unmatched($t);
    assert_eq(1, count($un));
    assert_eq(-125000, $un[0]['amount']);
    $c = PaymentLinkService::invoiceCandidates($t, $pay);
    assert_eq('supplier', $c[0]['type']);
    assert_true($c[0]['exact']);
    assert_eq([], array_filter($c, fn ($x) => $x['type'] === 'customer'), 'money out never offers customer invoices');

    PaymentLinkService::link($t, $pay, 'supplier', (int) $s['id']);
    assert_eq('paid', SupplierInvoiceService::find($t, (int) $s['id'])['status']);
    assert_eq(0, bal($t, 2999), 'OBS-konto cleared');
    assert_eq(0, bal($t, 2440), 'supplier debt cleared');
    assert_eq([], PaymentLinkService::unmatched($t));
    $kinds = array_column(PaymentLinkService::linksFor($t, $pay), 'kind');
    assert_true(in_array('supplier_invoice', $kinds, true) && in_array('clearing', $kinds, true), 'payment shows the bill and the clearing');
    $fromBill = PaymentLinkService::linksFor($t, $dv);
    assert_true(in_array($pay, array_map(fn ($l) => $l['voucher']['id'], $fromBill), true), 'the bill shows the bank payment');
    assert_throws('link.not_linkable', fn () => PaymentLinkService::link($t, $pay, 'supplier', (int) $s['id']));

    $link = (int) Db::value('SELECT id FROM bookkeeping_payment_links WHERE payment_voucher_id = ?', [$pay]);
    PaymentLinkService::unlink($t, $link);
    assert_eq('unpaid', SupplierInvoiceService::find($t, (int) $s['id'])['status']);
    assert_eq(125000, bal($t, 2999), 'clearing reversed: the payment is back on 2999');
    assert_eq(1, count(PaymentLinkService::unmatched($t)), 'back on the list');
});

test('payment links: a payment booked on 2440 by hand is only linked (no new verifikat)', function () {
    $t = make_company();
    [$dv, $s] = sinv_make($t, ['number' => '555', 'ocr' => '']);
    VoucherService::post($t, $dv);
    $pay = VoucherService::createPosted($t, v('2026-03-30', 'Betalning Elbolaget fel nr', [[2440, '1250'], [1930, '', '1250']]));
    $before = (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$t]);
    $cands = PaymentLinkService::paymentCandidates($t, 'supplier', (int) $s['id']);
    assert_eq($pay, $cands[0]['voucher_id']);
    PaymentLinkService::link($t, $pay, 'supplier', (int) $s['id']);
    assert_eq($before, (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ?', [$t]));
    $s = SupplierInvoiceService::find($t, (int) $s['id']);
    assert_eq('paid', $s['status']);
    assert_eq($pay, (int) $s['payment_voucher_id']);
    PaymentLinkService::unlink($t, (int) Db::value('SELECT id FROM bookkeeping_payment_links WHERE payment_voucher_id = ?', [$pay]));
    assert_eq('unpaid', SupplierInvoiceService::find($t, (int) $s['id'])['status']);
    assert_true(VoucherService::find($t, $pay)['reversed_by_voucher_id'] === null, 'the bank verifikat itself is never reversed');
});

test('payment links: deposits on 2999 pay customer invoices, also in part; wrong direction is refused', function () {
    [$t, $c, $consult] = inv_setup('invoice');
    $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['product_id' => $consult, 'description' => 'Konsult', 'quantity' => '2', 'price' => '1000']]]);
    $inv = InvoiceService::issue($t, $id); // 2 500
    $dep = VoucherService::createPosted($t, v('2026-03-20', 'Insättning Swish', [[1930, '1000'], [2999, '', '1000']]));
    assert_throws('link.wrong_direction', fn () => PaymentLinkService::link($t, $dep, 'supplier', 1));
    assert_eq('customer', PaymentLinkService::invoiceCandidates($t, $dep)[0]['type']);
    PaymentLinkService::link($t, $dep, 'customer', (int) $inv['id']);
    $inv2 = InvoiceService::find($t, (int) $inv['id']);
    assert_eq('issued', $inv2['status'], 'part payment keeps it open');
    assert_eq(100000, (int) $inv2['paid_ore']);
    assert_eq(0, bal($t, 2999));
    $dep2 = VoucherService::createPosted($t, v('2026-03-25', 'Insättning rest', [[1930, '1500'], [1510, '', '1500']]));
    PaymentLinkService::link($t, $dep2, 'customer', (int) $inv['id']);
    assert_eq('paid', InvoiceService::find($t, (int) $inv['id'])['status']);
    assert_eq(0, bal($t, 1510));
    $l1 = (int) Db::value('SELECT id FROM bookkeeping_payment_links WHERE payment_voucher_id = ?', [$dep]);
    PaymentLinkService::unlink($t, $l1);
    $inv3 = InvoiceService::find($t, (int) $inv['id']);
    assert_eq('issued', $inv3['status']);
    assert_eq(150000, (int) $inv3['paid_ore']);
    assert_eq(-100000, bal($t, 2999), 'deposit back on the OBS-konto');
});
