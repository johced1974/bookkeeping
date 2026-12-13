<?php
use App\Core\Money;
$i = $inv;
$isCredit = ($i['kind'] ?? 'invoice') === 'credit';
$title = $isCredit ? t('inv.new_credit') : ($i ? t('inv.draft') : t('inv.new'));
$customerMap = [];
foreach ($customers as $c) {
    $customerMap[(int) $c['id']] = ['terms' => (int) $c['payment_terms'], 'vat' => $c['vat_type'], 'ref' => $c['their_reference'], 'email' => $c['email']];
}
$state = [
    'id' => $i ? (int) $i['id'] : null,
    'revision' => $i ? (int) $i['revision'] : 0,
    'kind' => $i['kind'] ?? 'invoice',
    'customer_id' => $i ? ($i['customer_id'] ? (int) $i['customer_id'] : null) : ($customerId ?: null),
    'invoice_date' => $i['invoice_date'] ?? date('Y-m-d'),
    'payment_terms' => $i ? (int) $i['payment_terms'] : null,
    'delivery_date' => $i['delivery_date'] ?? '',
    'our_reference' => $i['our_reference'] ?? $defaultRef,
    'their_reference' => $i['their_reference'] ?? '',
    'notes' => $i['notes'] ?? '',
    'rows' => $i ? array_map(fn ($r) => [
        'product_id' => $r['product_id'] ? (int) $r['product_id'] : '',
        'description' => $r['description'],
        'quantity' => App\Services\InvoiceService::formatQty((int) $r['quantity_centi']),
        'unit' => $r['unit'],
        'price' => Money::format((int) $r['unit_price_ore']),
        'vat_rate' => (int) $r['vat_rate'],
        'account' => \App\Services\InvoiceService::customAccount($r),
    ], $i['rows']) : [],
    'customers' => $customerMap,
    'products' => array_map(fn ($p) => App\Controllers\InvoiceController::productJson($p), $products),
    'default_terms' => (int) $settings['payment_terms'],
    'round' => (bool) $settings['round_to_krona'],
    'vat_registered' => $vatRegistered,
    'locale' => App\Core\I18n::locale(),
];
$L = [];
foreach (['saving', 'saved', 'save_failed', 'offline', 'pick_product', 'row_text', 'add_row', 'reverse_charge_hint', 'export_hint', 'not_vat_registered', 'pdf_vat_line'] as $k) {
    $L[$k] = t('inv.' . $k);
}
?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="inv-editor" data-invoice-editor>
  <div class="page-head">
    <div>
      <div class="crumbs"><a href="<?= e(url('invoices')) ?>"><?= e(t('nav.invoices')) ?></a> /</div>
      <h1><?= e($isCredit ? t('inv.credit') : t('inv.invoice')) ?> <span class="badge badge-draft"><?= e(t('inv.status_draft')) ?></span></h1>
    </div>
    <div class="head-actions">
      <div class="save-indicator" data-save-indicator aria-live="polite"><span class="save-dot"></span><span data-save-text><?= e(t('inv.autosave')) ?></span></div>
    </div>
  </div>

  <div class="inv-grid">
    <div class="inv-main">
      <section class="card">
        <div class="inv-head">
          <label class="field inv-customer"><span><?= e(t('inv.customer')) ?></span>
            <div class="inline-pick">
              <select data-f="customer_id">
                <option value=""><?= e(t('inv.choose_customer')) ?></option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) $state['customer_id'] ? 'selected' : '' ?>><?= e($c['name']) ?> (<?= (int) $c['customer_no'] ?>)</option><?php endforeach; ?>
              </select>
              <button type="button" class="btn btn-ghost btn-sm" data-open="#customer-dialog" data-account='{"country":"SE","vat_type":"se","language":"sv","payment_terms":<?= (int) $settings['payment_terms'] ?>}'>+ <?= e(t('inv.new_customer')) ?></button>
            </div>
          </label>
          <label class="field"><span><?= e(t('inv.date')) ?></span><input type="date" data-f="invoice_date" value="<?= e($state['invoice_date']) ?>"></label>
          <?php if (!$isCredit): ?>
          <label class="field field-sm"><span><?= e(t('inv.terms')) ?></span><input type="number" min="0" max="365" data-f="payment_terms" value="<?= e((string) ($state['payment_terms'] ?? '')) ?>"></label>
          <label class="field"><span><?= e(t('inv.due')) ?></span><input type="date" data-f="due_date"></label>
          <?php endif; ?>
          <label class="field"><span><?= e(t('inv.our_ref')) ?></span><input data-f="our_reference" value="<?= e($state['our_reference']) ?>" maxlength="191"></label>
          <label class="field"><span><?= e(t('inv.their_ref')) ?></span><input data-f="their_reference" value="<?= e($state['their_reference']) ?>" maxlength="191"></label>
          <label class="field"><span><?= e(t('inv.delivery')) ?></span><input type="date" data-f="delivery_date" value="<?= e((string) $state['delivery_date']) ?>"></label>
        </div>
        <div class="inv-vat-hint" data-vat-hint hidden></div>
      </section>

      <section class="card">
        <div class="table-scroll"><table class="inv-rows">
          <thead><tr><th class="c-prod"><?= e(t('inv.row_product')) ?></th><th class="c-text"><?= e(t('inv.row_text')) ?></th><th class="c-qty right"><?= e(t('inv.row_qty')) ?></th><th class="c-unit"><?= e(t('inv.row_unit')) ?></th><th class="c-price right"><?= e(t('inv.row_price')) ?></th><th class="c-vat"><?= e(t('inv.row_vat')) ?></th><th class="c-amt right"><?= e(t('inv.row_amount')) ?></th><th class="c-x"></th></tr></thead>
          <tbody data-rows></tbody>
        </table></div>
        <div class="inv-rows-foot">
          <button type="button" class="btn btn-ghost btn-sm" data-add-row>+ <?= e(t('inv.add_row')) ?></button>
          <button type="button" class="btn btn-ghost btn-sm" data-open="#product-dialog" data-account='{"unit":"st","vat_rate":25,"kind":"service"}'>+ <?= e(t('inv.new_product')) ?></button>
        </div>
      </section>

      <section class="card">
        <label class="field"><span><?= e(t('inv.notes')) ?></span><textarea data-f="notes" rows="3" maxlength="2000"><?= e($state['notes']) ?></textarea></label>
      </section>
    </div>

    <aside class="inv-side">
      <section class="card inv-totals">
        <div class="tot-row"><span><?= e(t('inv.net')) ?></span><span class="mono" data-t="net">0,00</span></div>
        <div data-t="vat-lines"></div>
        <div class="tot-row" data-t="rounding-row" hidden><span><?= e(t('inv.rounding')) ?></span><span class="mono" data-t="rounding"></span></div>
        <div class="tot-row tot-total"><span><?= e(t('inv.total')) ?></span><span class="mono" data-t="total">0,00</span></div>
      </section>
      <section class="card inv-actions">
        <div class="editor-errors" data-errors></div>
        <form method="post" data-issue-form data-confirm="<?= e(t($cash ? 'inv.issue_confirm_cash' : 'inv.issue_confirm')) ?>" action="<?= e($i ? url('invoices/' . $i['id'] . '/issue') : '#') ?>">
          <?= csrf_field() ?>
          <button class="btn btn-primary btn-block" data-issue <?= $i ? '' : 'disabled' ?>>✓ <?= e(t($cash ? 'inv.issue_cash' : 'inv.issue')) ?></button>
        </form>
        <a class="btn btn-ghost btn-block" data-preview target="_blank" href="<?= e($i ? url('invoices/' . $i['id'] . '/pdf') : '#') ?>" <?= $i ? '' : 'hidden' ?>>👁 <?= e(t('inv.preview')) ?></a>
        <p class="muted small"><?= e(t($cash ? 'inv.booking_hint_cash' : 'inv.booking_hint')) ?></p>
        <?php if ($i): ?>
        <form method="post" action="<?= e(url('invoices/' . $i['id'] . '/delete')) ?>" data-confirm="<?= e(t('inv.delete_confirm')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('inv.delete_draft')) ?></button></form>
        <?php endif; ?>
      </section>
    </aside>
  </div>
</div>
<?php $inline = true; require dirname(__DIR__) . '/customers/_dialog.php'; require dirname(__DIR__) . '/products/_dialog.php'; ?>
<script type="application/json" id="invoice-state"><?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="invoice-i18n"><?= json_encode($L, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="<?= e(asset('invoicing.js')) ?>" defer></script>
