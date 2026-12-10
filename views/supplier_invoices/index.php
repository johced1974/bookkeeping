<?php
use App\Core\Tenant;

$title = t('sinv.title');
$w = Tenant::canWrite();
$base = array_filter(['status' => $filter['status'], 'date_field' => $filter['date_field'] !== 'invoice' ? $filter['date_field'] : null,
    'from' => $filter['from'] ?: null, 'to' => $filter['to'] ?: null, 'q' => $filter['q'] ?: null]);
// Sortable column header: click to sort, click again to reverse.
$sortTh = function (string $key, string $label, string $cls = '') use ($filter, $base): string {
    $on = $filter['sort'] === $key;
    $dir = $on && $filter['dir'] === 'asc' ? 'desc' : 'asc';
    $arrow = $on ? ($filter['dir'] === 'asc' ? '▲' : '▼') : '↕';
    return '<th class="' . $cls . '"><a class="sort-link' . ($on ? ' on' : '') . '" href="' . e(url('supplier-invoices', $base + ['sort' => $key, 'dir' => $dir])) . '">' . e($label) . ' <span class="sort-arrow">' . $arrow . '</span></a></th>';
};
$keepSort = array_filter(['sort' => $filter['sort'] !== 'due_date' ? $filter['sort'] : null, 'dir' => $filter['dir'] !== 'asc' ? $filter['dir'] : null]);
$today = date('Y-m-d');
$badge = function (array $i) use ($today): string {
    $days = $i['due_date'] ? (int) ((strtotime($today) - strtotime($i['due_date'])) / 86400) : 0;
    return match ($i['state']) {
        'paid' => '<span class="badge badge-ok">' . e(t('sinv.state_paid')) . '</span><small class="muted si-sub">' . e($i['paid_date']) . '</small>',
        'cancelled' => '<span class="badge">' . e(t('sinv.state_cancelled')) . '</span>',
        'overdue' => '<span class="badge badge-danger">' . e(t('sinv.state_overdue')) . '</span><small class="si-sub si-late">' . e(t('sinv.days_late', ['n' => $days])) . '</small>',
        'due_soon' => '<span class="badge badge-warn">' . e(t('sinv.state_due_soon')) . '</span><small class="muted si-sub">' . e($days === 0 ? t('sinv.due_today') : t('sinv.due_in', ['n' => -$days])) . '</small>',
        'draft' => '<span class="badge badge-draft">' . e(t('sinv.state_draft')) . '</span>',
        default => '<span class="badge badge-blue">' . e(t('sinv.state_unpaid')) . '</span>',
    };
};
?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<div class="page-head">
  <div><h1><?= e(t('sinv.title')) ?></h1><p class="muted"><?= e(t($cash ? 'sinv.sub_cash' : 'sinv.sub')) ?></p></div>
  <?php if ($w): ?><div class="actions"><a class="btn btn-primary" href="<?= e(url('vouchers/new', ['type' => 'supplier_invoice'])) ?>"><i class="ico ico-plus"></i><?= e(t('sinv.new')) ?></a></div><?php endif; ?>
</div>

<div class="si-kpis">
  <a class="kpi kpi-blue" href="<?= e(url('supplier-invoices', ['status' => 'unpaid'])) ?>"><div class="kpi-label"><?= e(t('sinv.kpi_unpaid')) ?></div><div class="kpi-value"><?= e(money($totals['unpaid_ore'])) ?> <small>kr</small></div><div class="kpi-sub"><?= e(t('sinv.kpi_count', ['n' => $totals['unpaid']])) ?></div></a>
  <a class="kpi <?= $totals['overdue'] ? 'kpi-amber' : 'kpi-teal' ?>" href="<?= e(url('supplier-invoices', ['status' => 'overdue'])) ?>"><div class="kpi-label"><?= e(t('sinv.kpi_overdue')) ?></div><div class="kpi-value"><?= e(money($totals['overdue_ore'])) ?> <small>kr</small></div><div class="kpi-sub"><?= e(t('sinv.kpi_count', ['n' => $totals['overdue']])) ?></div></a>
</div>

<section class="card">
  <form method="get" class="toolbar si-toolbar">
    <?php foreach ($keepSort as $hk => $hv): ?><input type="hidden" name="<?= e($hk) ?>" value="<?= e($hv) ?>"><?php endforeach; ?>
    <input type="hidden" name="status" value="<?= e($filter['status']) ?>">
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('sinv.search')) ?>" class="input-search">
    <div class="si-dates">
      <select name="date_field" class="input-sm" aria-label="<?= e(t('sinv.date_field')) ?>">
        <option value="invoice"<?= $filter['date_field'] === 'invoice' ? ' selected' : '' ?>><?= e(t('sinv.invoice_date')) ?></option>
        <option value="due"<?= $filter['date_field'] === 'due' ? ' selected' : '' ?>><?= e(t('sinv.due_date')) ?></option>
      </select>
      <input type="date" name="from" value="<?= e($filter['from']) ?>" class="input-sm" aria-label="<?= e(t('sinv.from')) ?>">
      <span class="muted">–</span>
      <input type="date" name="to" value="<?= e($filter['to']) ?>" class="input-sm" aria-label="<?= e(t('sinv.to')) ?>">
      <button class="btn btn-ghost btn-sm"><?= e(t('sinv.filter')) ?></button>
      <?php if ($filter['from'] || $filter['to'] || $filter['q']): ?><a class="link small" href="<?= e(url('supplier-invoices', ['status' => $filter['status']] + $keepSort)) ?>"><?= e(t('sinv.clear')) ?></a><?php endif; ?>
    </div>
    <div class="seg">
      <?php foreach (['unpaid' => 'f_unpaid', 'overdue' => 'f_overdue', 'due_soon' => 'f_due_soon', 'paid' => 'f_paid', 'all' => 'f_all'] as $k => $label): ?>
        <a class="seg-item<?= $filter['status'] === $k ? ' on' : '' ?>" href="<?= e(url('supplier-invoices', ['status' => $k] + array_diff_key($base, ['status' => 1]) + $keepSort)) ?>"><?= e(t('sinv.' . $label)) ?></a>
      <?php endforeach; ?>
    </div>
  </form>

  <?php if (!$invoices): ?>
    <div class="empty"><div class="empty-ico">📥</div><p class="muted"><?= e(t($filter['status'] === 'all' && !$filter['q'] && !$filter['from'] && !$filter['to'] ? 'sinv.none' : 'sinv.none_filter')) ?></p>
      <?php if ($w): ?><p class="muted small"><?= e(t('sinv.none_hint')) ?></p><a class="btn btn-primary" href="<?= e(url('vouchers/new', ['type' => 'supplier_invoice'])) ?>"><?= e(t('sinv.new')) ?></a><?php endif; ?></div>
  <?php else: ?>
  <div class="table-scroll"><table class="table table-hover si-table">
    <thead><tr><?= $sortTh('supplier', t('sinv.supplier')) ?><?= $sortTh('number', t('sinv.number')) ?><?= $sortTh('invoice_date', t('sinv.invoice_date'), 'col-date') ?><?= $sortTh('due_date', t('sinv.due_date'), 'col-date') ?><?= $sortTh('amount', t('sinv.amount'), 'right') ?><?= $sortTh('status', t('sinv.status')) ?><th><?= e(t('sinv.voucher')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $i): ?>
      <tr class="clickable si-<?= e($i['state']) ?>" data-href="<?= e(url('vouchers/' . $i['voucher_id'])) ?>">
        <td><a href="<?= e(url('vouchers/' . $i['voucher_id'])) ?>"><?= e($i['supplier_name'] ?: '—') ?></a><?= $i['attachment_id'] ? ' <a class="muted" href="' . e(url('attachments/' . $i['attachment_id'])) . '" target="_blank" rel="noopener" title="' . e(t('sinv.show_document')) . '">📎</a>' : '' ?>
          <small class="m-only muted"><?= e($i['due_date'] ? t('sinv.due_short', ['date' => $i['due_date']]) : '') ?></small></td>
        <td class="nowrap mono"><?= e($i['invoice_number'] ?: '—') ?><?php if ($i['ocr'] !== ''): ?><small class="muted si-sub">OCR <?= e($i['ocr']) ?></small><?php endif; ?></td>
        <td class="nowrap col-date"><?= e((string) $i['invoice_date']) ?></td>
        <td class="nowrap col-date"><?= e((string) $i['due_date']) ?></td>
        <td class="right mono nowrap"><?= e(money((int) $i['total_ore'])) ?><?= $i['currency'] !== 'SEK' ? ' <small>' . e($i['currency']) . '</small>' : '' ?></td>
        <td class="nowrap"><?= $badge($i) ?></td>
        <td class="nowrap"><?php if ($i['voucher_status'] === 'posted'): ?><span class="vnum"><?= e($i['series'] . $i['voucher_number']) ?></span><?php else: ?><span class="muted small"><?= e(t('vouchers.status_draft')) ?></span><?php endif; ?>
          <?php if ($i['payment_voucher_id'] && (int) $i['payment_voucher_id'] !== (int) $i['voucher_id']): ?> · <a class="vnum" href="<?= e(url('vouchers/' . $i['payment_voucher_id'])) ?>"><?= e($i['pay_series'] . $i['pay_number']) ?></a><?php endif; ?></td>
        <td class="right nowrap">
          <?php if ($w && $i['status'] === 'unpaid' && $i['state'] !== 'cancelled'): ?>
            <button type="button" class="btn btn-primary btn-sm" data-pay="<?= e(url('supplier-invoices/' . $i['id'] . '/pay')) ?>" data-pay-name="<?= e(trim($i['supplier_name'] . ' ' . $i['invoice_number'])) ?>" data-pay-amount="<?= e(money((int) $i['total_ore'])) ?>" data-pay-due="<?= e((string) $i['due_date']) ?>">✓ <?= e(t('sinv.mark_paid')) ?></button>
            <button type="button" class="btn btn-ghost btn-sm" data-link-sinv="<?= (int) $i['id'] ?>" data-link-label="<?= e(trim($i['supplier_name'] . ' ' . $i['invoice_number']) . ' · ' . money((int) $i['total_ore']) . ' kr') ?>" title="<?= e(t('link.btn_link_booked')) ?>">🔗</button>
          <?php elseif ($w && $i['status'] === 'paid'): ?>
            <form method="post" action="<?= e(url('supplier-invoices/' . $i['id'] . '/undo')) ?>" data-confirm="<?= e(t('sinv.undo_confirm')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= e(t('sinv.undo')) ?></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<p class="muted small si-foot"><?= e(t('sinv.foot')) ?></p>

<?php if ($w): ?>
<dialog id="pay-dialog" class="dialog">
  <form method="post" class="stack" data-pay-form>
    <?= csrf_field() ?>
    <h2><?= e(t('sinv.pay_title')) ?></h2>
    <p class="muted" data-pay-label></p>
    <div class="row-2">
      <label class="field"><span><?= e(t('sinv.pay_date')) ?></span><input type="date" name="date" value="<?= e($today) ?>" required></label>
      <label class="field"><span><?= e(t('sinv.pay_account')) ?></span><input name="account" value="<?= (int) $bank ?>" inputmode="numeric" pattern="[1-9][0-9]{3}" required></label>
    </div>
    <p class="muted small"><?= e(t($cash ? 'sinv.pay_hint_cash' : 'sinv.pay_hint')) ?></p>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('editor.cancel')) ?></button><button class="btn btn-primary">✓ <?= e(t('sinv.pay_btn')) ?></button></div>
  </form>
</dialog>
<script>
(function () {
  const dlg = document.getElementById('pay-dialog'), form = dlg.querySelector('[data-pay-form]');
  document.querySelectorAll('[data-pay]').forEach((b) => b.addEventListener('click', (e) => {
    e.stopPropagation();
    form.action = b.dataset.pay;
    dlg.querySelector('[data-pay-label]').textContent = b.dataset.payName + ' · ' + b.dataset.payAmount + ' kr';
    dlg.showModal();
  }));
  dlg.querySelector('[data-close]').addEventListener('click', () => dlg.close());
  document.querySelectorAll('.si-table form, .si-table a').forEach((el) => el.addEventListener('click', (e) => e.stopPropagation()));
})();
</script>
<?php endif; ?>
<?php require dirname(__DIR__) . '/links/_dialog.php'; ?>
