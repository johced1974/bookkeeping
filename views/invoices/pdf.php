<?php
/** Invoice PDF (dompdf). Plain tables and inline-friendly CSS: dompdf has no flexbox/grid. */
use App\Core\Money;
$isCredit = $inv['kind'] === 'credit';
$m = fn (int $o) => Money::format($o);
$qty = fn (int $c): string => App\Services\InvoiceService::formatQty($c);
$addrLines = $inv['status'] === 'draft' && $customer ? App\Services\CustomerService::address($customer) : (string) $inv['customer_address'];
$custName = $inv['status'] === 'draft' && $customer ? $customer['name'] : $inv['customer_name'];
$custOrg = $inv['status'] === 'draft' && $customer ? $customer['org_nr'] : $inv['customer_org_nr'];
$custVat = $inv['status'] === 'draft' && $customer ? $customer['vat_number'] : $inv['customer_vat_number'];
$addr = array_filter([$tenant['address_line1'], $tenant['address_line2'], trim($tenant['postal_code'] . ' ' . $tenant['city'])]);
?><!DOCTYPE html>
<html><head><meta charset="utf-8"><?php if (!empty($screen)): ?><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title><?= e(t($isCredit ? "inv.pdf_credit_title" : "inv.pdf_title") . " " . $inv["number"] . " – " . $tenant["name"]) ?></title><?php endif; ?>
<style>
  @page { margin: 34px 40px 120px 40px; }
  body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5pt; color: #1e293b; }
  .band { position: fixed; top: -34px; left: -40px; right: -40px; height: 8px; background: #6366f1; }
  table { border-collapse: collapse; width: 100%; }
  .head td { vertical-align: top; }
  .logo { max-height: 60px; max-width: 220px; }
  .company { font-size: 15pt; font-weight: bold; color: #0f172a; }
  .doc-title { font-size: 22pt; font-weight: bold; color: #4f46e5; text-align: right; letter-spacing: 1px; }
  .doc-sub { text-align: right; color: #64748b; margin-top: 2px; }
  .draft { color: #b45309; font-weight: bold; text-align: right; }
  .test-mark { position: fixed; top: 300px; left: 0; right: 0; text-align: center; font-size: 64pt; font-weight: bold; color: rgba(245,158,11,.14); transform: rotate(-28deg); }
  .box { border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px 12px; background: #f8fafc; }
  .lbl { color: #64748b; font-size: 7.5pt; text-transform: uppercase; letter-spacing: .5px; }
  .meta td { padding: 2px 0; }
  .meta td.v { text-align: right; font-weight: bold; }
  .rows { margin-top: 18px; }
  .rows th { background: #eef2ff; color: #3730a3; font-size: 7.5pt; text-transform: uppercase; letter-spacing: .4px; text-align: left; padding: 7px 8px; border-bottom: 1px solid #c7d2fe; }
  .rows td { padding: 7px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
  .r { text-align: right; white-space: nowrap; }
  .item { font-weight: bold; color: #0f172a; }
  .item-desc { font-style: italic; color: #64748b; font-size: 8.5pt; margin-top: 2px; }
  .sum td { padding: 3px 8px; }
  .sum .total td { border-top: 2px solid #4f46e5; font-size: 13pt; font-weight: bold; color: #0f172a; padding-top: 8px; }
  .pay { margin-top: 18px; }
  .pay td { padding: 2px 8px; }
  .pay .big { font-size: 12pt; font-weight: bold; }
  .notes { margin-top: 14px; white-space: pre-line; }
  .rc { margin-top: 10px; font-weight: bold; }
  .foot { position: fixed; bottom: -95px; left: 0; right: 0; border-top: 1px solid #e2e8f0; padding-top: 8px; font-size: 7.5pt; color: #475569; }
  .foot td { vertical-align: top; padding-right: 10px; }
  .foot b { color: #0f172a; }
<?php if (!empty($screen)): ?>
  .dl-bar { position: fixed; top: 0; left: 0; right: 0; z-index: 5; display: flex; justify-content: center; align-items: center; gap: 16px; padding: 12px; background: linear-gradient(135deg, #312e81, #6d28d9); color: #fff; box-shadow: 0 6px 20px rgba(49,46,129,.35); font-size: 14px; }
  .dl-bar a { background: #fff; color: #4338ca; text-decoration: none; font-weight: bold; padding: 9px 18px; border-radius: 999px; box-shadow: 0 4px 12px rgba(0,0,0,.2); }
  body.has-bar { margin-top: 90px; }
  @media (max-width: 820px) { body { margin: 0 auto; padding: 28px 20px; box-shadow: none; border-radius: 0; } }
  @media (max-width: 560px) {
    body { font-size: 9pt; padding: 22px 14px; }
    .head > tbody > tr > td, .foot > table > tbody > tr > td { display: block; width: auto !important; padding: 0 0 12px !important; }
    .doc-title, .doc-sub, .draft { text-align: left; }
    .rows th, .rows td { padding: 6px 3px; font-size: 8pt; }
    .rows th:nth-child(3), .rows td:nth-child(3) { display: none; }
    .pay td { display: block; padding: 4px 8px; }
    .dl-bar { flex-direction: column; gap: 8px; padding: 10px; }
    body.has-bar { margin-top: 96px; }
  }
  html { background: #e2e8f0; overflow-y: auto; }
  /* Screen view = one A4 sheet (210 x 297 mm at 96 dpi), footer at the bottom */
  body { box-sizing: border-box; max-width: 794px; min-height: 1123px; display: flex; flex-direction: column; margin: 24px auto; background: #fff; padding: 48px 40px 30px; box-shadow: 0 10px 40px rgba(15,23,42,.18); border-radius: 4px; position: relative; overflow: hidden; }
  body > * { flex-shrink: 0; }
  .band { position: absolute; top: 0; left: 0; right: 0; }
  .test-mark { position: absolute; top: 40%; }
  .foot { position: static; margin-top: auto; padding-top: 8px; }
  .foot-gap { height: 48px; }
  @media (max-width: 820px) { body { min-height: 0; margin: 0 auto; padding: 28px 20px; box-shadow: none; border-radius: 0; } .foot-gap { height: 40px; } }
  @media print { html { background: #fff; } body { margin: 0 auto; box-shadow: none; min-height: 0; } .dl-bar { display: none; } body.has-bar { margin-top: 0; } }
<?php endif; ?>
</style></head>
<body<?= !empty($downloadUrl) ? ' class="has-bar"' : '' ?>>
<?php if (!empty($downloadUrl)): ?><div class="dl-bar"><span><?= e($tenant['name']) ?> · <?= e(t($isCredit ? 'inv.pdf_credit_title' : 'inv.pdf_title')) ?> <?= e($inv['number']) ?></span><a href="<?= e($downloadUrl) ?>">⬇ <?= e(t('inv.download_pdf')) ?></a></div><?php endif; ?>
<div class="band"></div>
<?php if (!empty($tenant['is_test'])): ?><div class="test-mark">TEST</div><?php endif; ?>
<?php if (empty($screen)): ?><div class="foot">
  <table><tr>
    <td style="width:30%"><b><?= e($tenant['name']) ?></b><br><?= nl2br(e(implode("\n", $addr))) ?></td>
    <td style="width:24%"><?php if ($tenant['org_nr']): ?><?= e(t('inv.pdf_org_nr')) ?> <?= e($tenant['org_nr']) ?><br><?php endif; ?><?php if ($tenant['vat_number']): ?><?= e(t('inv.pdf_vat_no')) ?> <?= e($tenant['vat_number']) ?><br><?php endif; ?><?php if ($tenant['f_skatt']): ?><?= e(t('inv.pdf_f_skatt')) ?><?php endif; ?></td>
    <td style="width:24%"><?php if ($tenant['phone']): ?><?= e($tenant['phone']) ?><br><?php endif; ?><?php if ($tenant['email']): ?><?= e($tenant['email']) ?><br><?php endif; ?><?= e($tenant['website']) ?></td>
    <td style="width:22%"><?php if ($tenant['bankgiro']): ?>Bankgiro <?= e($tenant['bankgiro']) ?><br><?php endif; ?><?php if ($tenant['plusgiro']): ?>Plusgiro <?= e($tenant['plusgiro']) ?><br><?php endif; ?><?php if ($tenant['iban']): ?>IBAN <?= e($tenant['iban']) ?><br><?php endif; ?><?php if ($tenant['bic']): ?>BIC <?= e($tenant['bic']) ?><?php endif; ?></td>
  </tr></table>
  <?php if ($settings['footer_text'] !== ''): ?><div style="margin-top:6px"><?= e($settings['footer_text']) ?></div><?php endif; ?>
</div>
<?php endif; ?>

<table class="head"><tr>
  <td style="width:55%"><?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>"><?php else: ?><div class="company"><?= e($tenant['name']) ?></div><?php endif; ?></td>
  <td style="width:45%">
    <div class="doc-title"><?= e(t($isCredit ? 'inv.pdf_credit_title' : 'inv.pdf_title')) ?></div>
    <div class="doc-sub"><?= e(t('inv.pdf_number')) ?> <b><?= e($inv['number'] ?: '—') ?></b></div>
    <?php if ($inv['status'] === 'draft'): ?><div class="draft"><?= e(t('inv.pdf_draft')) ?></div><?php endif; ?>
    <?php if (!empty($tenant['is_test'])): ?><div class="draft"><?= e(t('inv.pdf_test')) ?></div><?php endif; ?>
  </td>
</tr></table>

<table class="head" style="margin-top:22px"><tr>
  <td style="width:52%; padding-right:16px">
    <div class="lbl"><?= e(t('inv.pdf_bill_to')) ?></div>
    <div style="font-size:11pt; font-weight:bold; margin-top:3px"><?= e($custName) ?></div>
    <div style="margin-top:2px"><?= nl2br(e($addrLines)) ?></div>
    <?php if ($custOrg): ?><div style="margin-top:4px; color:#64748b"><?= e(t('inv.pdf_org_nr')) ?> <?= e($custOrg) ?></div><?php endif; ?>
    <?php if ($custVat): ?><div style="color:#64748b"><?= e(t('inv.pdf_vat_no')) ?> <?= e($custVat) ?></div><?php endif; ?>
  </td>
  <td style="width:48%">
    <div class="box"><table class="meta">
      <tr><td><?= e(t('inv.pdf_date')) ?></td><td class="v"><?= e($inv['invoice_date']) ?></td></tr>
      <?php if (!$isCredit): ?><tr><td><?= e(t('inv.pdf_due')) ?></td><td class="v"><?= e($inv['due_date']) ?></td></tr>
      <tr><td><?= e(t('inv.pdf_terms')) ?></td><td class="v"><?= (int) $inv['payment_terms'] ?> <?= e(t('inv.pdf_days')) ?></td></tr><?php endif; ?>
      <?php if ($inv['delivery_date']): ?><tr><td><?= e(t('inv.pdf_delivery')) ?></td><td class="v"><?= e($inv['delivery_date']) ?></td></tr><?php endif; ?>
      <?php if ($customer): ?><tr><td><?= e(t('inv.pdf_customer_no')) ?></td><td class="v"><?= (int) $customer['customer_no'] ?></td></tr><?php endif; ?>
      <?php if ($inv['our_reference']): ?><tr><td><?= e(t('inv.pdf_our_ref')) ?></td><td class="v"><?= e($inv['our_reference']) ?></td></tr><?php endif; ?>
      <?php if ($inv['their_reference']): ?><tr><td><?= e(t('inv.pdf_their_ref')) ?></td><td class="v"><?= e($inv['their_reference']) ?></td></tr><?php endif; ?>
    </table></div>
  </td>
</tr></table>

<table class="rows">
  <thead><tr><th style="width:48%"><?= e(t('inv.pdf_description')) ?></th><th class="r"><?= e(t('inv.pdf_qty')) ?></th><th><?= e(t('inv.pdf_unit')) ?></th><th class="r"><?= e(t('inv.pdf_price')) ?></th><th class="r"><?= e(t('inv.pdf_vat')) ?></th><th class="r"><?= e(t('inv.pdf_amount')) ?></th></tr></thead>
  <tbody>
  <?php foreach ($inv['rows'] as $r): ?>
    <?php $lines = preg_split('/\R/', (string) $r['description'], 2); ?>
    <tr><td><span class="item"><?= e($lines[0]) ?></span><?php if (isset($lines[1]) && trim($lines[1]) !== ''): ?><div class="item-desc"><?= nl2br(e(trim($lines[1]))) ?></div><?php endif; ?></td><td class="r"><?= e($qty((int) $r['quantity_centi'])) ?></td><td><?= e($r['unit']) ?></td><td class="r"><?= e($m((int) $r['unit_price_ore'])) ?></td><td class="r"><?= (int) $r['vat_rate'] ?> %</td><td class="r"><?= e($m((int) $r['net_ore'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<table style="margin-top:10px"><tr><td style="width:50%"></td><td style="width:50%">
  <table class="sum">
    <tr><td><?= e(t('inv.pdf_net')) ?></td><td class="r"><?= e($m((int) $inv['net_ore'])) ?></td></tr>
    <?php foreach ($totals['by_rate'] as $rate => $g): if ($rate === 0 && count($totals['by_rate']) === 1 && $inv['vat_type'] === 'se') continue; ?>
      <tr><td><?= e(t('inv.pdf_vat_line', ['rate' => $rate, 'base' => $m($g['net'])])) ?></td><td class="r"><?= e($m($g['vat'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if ((int) $inv['rounding_ore'] !== 0): ?><tr><td><?= e(t('inv.pdf_rounding')) ?></td><td class="r"><?= e($m((int) $inv['rounding_ore'])) ?></td></tr><?php endif; ?>
    <tr class="total"><td><?= e(t($isCredit ? 'inv.pdf_total_credit' : 'inv.pdf_total')) ?></td><td class="r"><?= e($m((int) $inv['total_ore'])) ?> <?= e($inv['currency']) ?></td></tr>
  </table>
</td></tr></table>

<?php if ($inv['vat_type'] === 'eu'): ?><div class="rc"><?= e(t('inv.pdf_reverse_charge')) ?></div><?php endif; ?>
<?php if ($inv['vat_type'] === 'export'): ?><div class="rc"><?= e(t('inv.pdf_export')) ?></div><?php endif; ?>
<?php if (trim((string) $inv['notes']) !== ''): ?><div class="notes"><?= e($inv['notes']) ?></div><?php endif; ?>

<?php if (!$isCredit && ($tenant['bankgiro'] || $tenant['plusgiro'] || $tenant['iban'])): ?>
<div class="box pay"><table><tr>
  <td><div class="lbl"><?= e(t('inv.pdf_to_pay')) ?></div><div class="big"><?= e($m((int) $inv['total_ore'])) ?> <?= e($inv['currency']) ?></div></td>
  <td><div class="lbl"><?= e(t('inv.pdf_due')) ?></div><div class="big"><?= e($inv['due_date']) ?></div></td>
  <td><div class="lbl"><?= e($tenant['bankgiro'] ? 'Bankgiro' : ($tenant['plusgiro'] ? 'Plusgiro' : 'IBAN')) ?></div><div class="big"><?= e($tenant['bankgiro'] ?: ($tenant['plusgiro'] ?: $tenant['iban'])) ?></div></td>
  <td><div class="lbl"><?= e(t('inv.pdf_ocr')) ?></div><div class="big"><?= e($inv['ocr'] ?: '—') ?></div></td>
</tr></table></div>
<?php endif; ?>
<?php if (!$isCredit && $settings['late_interest'] !== ''): ?><div style="margin-top:8px; color:#64748b; font-size:8pt"><?= e($settings['late_interest']) ?></div><?php endif; ?>
<?php if (!empty($screen)): ?><div class="foot-gap"></div><div class="foot">
  <table><tr>
    <td style="width:30%"><b><?= e($tenant['name']) ?></b><br><?= nl2br(e(implode("\n", $addr))) ?></td>
    <td style="width:24%"><?php if ($tenant['org_nr']): ?><?= e(t('inv.pdf_org_nr')) ?> <?= e($tenant['org_nr']) ?><br><?php endif; ?><?php if ($tenant['vat_number']): ?><?= e(t('inv.pdf_vat_no')) ?> <?= e($tenant['vat_number']) ?><br><?php endif; ?><?php if ($tenant['f_skatt']): ?><?= e(t('inv.pdf_f_skatt')) ?><?php endif; ?></td>
    <td style="width:24%"><?php if ($tenant['phone']): ?><?= e($tenant['phone']) ?><br><?php endif; ?><?php if ($tenant['email']): ?><?= e($tenant['email']) ?><br><?php endif; ?><?= e($tenant['website']) ?></td>
    <td style="width:22%"><?php if ($tenant['bankgiro']): ?>Bankgiro <?= e($tenant['bankgiro']) ?><br><?php endif; ?><?php if ($tenant['plusgiro']): ?>Plusgiro <?= e($tenant['plusgiro']) ?><br><?php endif; ?><?php if ($tenant['iban']): ?>IBAN <?= e($tenant['iban']) ?><br><?php endif; ?><?php if ($tenant['bic']): ?>BIC <?= e($tenant['bic']) ?><?php endif; ?></td>
  </tr></table>
  <?php if ($settings['footer_text'] !== ''): ?><div style="margin-top:6px"><?= e($settings['footer_text']) ?></div><?php endif; ?>
</div>
<?php endif; ?>
</body></html>
