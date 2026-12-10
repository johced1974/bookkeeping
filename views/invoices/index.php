<?php
$title = t('inv.title');
$w = App\Core\Tenant::canWrite();
$statusBadge = function (array $i): string {
    if ($i['status'] === 'draft') return '<span class="badge badge-draft">' . e(t('inv.status_draft')) . '</span>';
    if ($i['status'] === 'paid') return '<span class="badge badge-ok">' . e(t('inv.status_paid')) . '</span>';
    if (App\Services\InvoiceService::isOverdue($i)) return '<span class="badge badge-danger">' . e(t('inv.status_overdue')) . '</span>';
    return '<span class="badge badge-warn">' . e(t('inv.status_issued')) . '</span>';
};
?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="page-head">
  <div><h1><?= e(t('inv.title')) ?></h1><p class="muted"><?= e($customer ? $customer['name'] : t('inv.sub')) ?></p></div>
  <div class="actions">
    <a class="btn btn-ghost" href="<?= e(url('customers')) ?>"><i class="ico ico-users"></i><?= e(t('nav.customers')) ?></a>
    <a class="btn btn-ghost" href="<?= e(url('products')) ?>"><i class="ico ico-list"></i><?= e(t('nav.products')) ?></a>
    <?php if ($w): ?><a class="btn btn-primary" href="<?= e(url('invoices/new', $customer ? ['customer_id' => $customer['id']] : [])) ?>"><i class="ico ico-plus"></i><?= e(t('inv.new')) ?></a><?php endif; ?>
  </div>
</div>
<div class="inv-kpis">
  <a class="kpi kpi-blue" href="<?= e(url('invoices', ['status' => 'unpaid'])) ?>"><div class="kpi-label"><?= e(t('inv.kpi_unpaid')) ?></div><div class="kpi-value"><?= e(money($summary['unpaid'])) ?> <small>kr</small></div><div class="kpi-sub"><?= e(t('inv.kpi_count', ['n' => $summary['n_unpaid']])) ?></div></a>
  <a class="kpi <?= $summary['overdue'] ? 'kpi-amber' : 'kpi-teal' ?>" href="<?= e(url('invoices', ['status' => 'overdue'])) ?>"><div class="kpi-label"><?= e(t('inv.kpi_overdue')) ?></div><div class="kpi-value"><?= e(money($summary['overdue'])) ?> <small>kr</small></div><div class="kpi-sub"><?= e(t('inv.kpi_count', ['n' => $summary['n_overdue']])) ?></div></a>
</div>
<section class="card">
  <form method="get" class="toolbar">
    <?php if ($filter['customer_id']): ?><input type="hidden" name="customer_id" value="<?= (int) $filter['customer_id'] ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('inv.search')) ?>" class="input-search">
    <div class="seg">
      <?php foreach (['' => 'f_all', 'draft' => 'f_draft', 'unpaid' => 'f_unpaid', 'overdue' => 'f_overdue', 'paid' => 'f_paid'] as $k => $label): ?>
        <a class="seg-item<?= $filter['status'] === $k ? ' on' : '' ?>" href="<?= e(url('invoices', array_filter(['status' => $k, 'q' => $filter['q'], 'customer_id' => $filter['customer_id'] ?: null]))) ?>"><?= e(t('inv.' . $label)) ?></a>
      <?php endforeach; ?>
    </div>
  </form>
  <?php if (!$invoices): ?>
    <div class="empty"><div class="empty-ico">🧾</div><p class="muted"><?= e(t($filter['status'] || $filter['q'] ? 'inv.none_filter' : 'inv.none')) ?></p><?php if ($w && !$filter['status']): ?><a class="btn btn-primary" href="<?= e(url('invoices/new')) ?>"><?= e(t('inv.new')) ?></a><?php endif; ?></div>
  <?php else: ?>
  <div class="table-scroll"><table class="table table-hover">
    <thead><tr><th><?= e(t('inv.number')) ?></th><th><?= e(t('inv.customer')) ?></th><th class="col-date"><?= e(t('inv.date')) ?></th><th class="col-date"><?= e(t('inv.due')) ?></th><th class="right"><?= e(t('inv.total')) ?></th><th class="right"><?= e(t('inv.remaining')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $i): ?>
      <tr class="clickable" data-href="<?= e(url('invoices/' . $i['id'])) ?>">
        <td class="nowrap"><span class="vnum"><?= e($i['number'] ?: '—') ?></span><?php if ($i['kind'] === 'credit'): ?> <span class="badge badge-violet small"><?= e(t('inv.credit')) ?></span><?php endif; ?></td>
        <td><a href="<?= e(url('invoices/' . $i['id'])) ?>"><?= e($i['customer_name'] ?: ($i['customer_id'] ? (App\Services\CustomerService::find(App\Core\Tenant::id(), (int) $i['customer_id'])['name'] ?? '') : '—')) ?></a><small class="m-only muted"><?= e($i['invoice_date']) ?></small></td>
        <td class="nowrap col-date"><?= e($i['invoice_date']) ?></td>
        <td class="nowrap col-date"><?= $i['status'] === 'draft' ? '' : e($i['due_date']) ?></td>
        <td class="right mono"><?= e(money((int) $i['total_ore'])) ?></td>
        <td class="right mono"><?= $i['status'] === 'issued' ? e(money((int) $i['total_ore'] - (int) $i['paid_ore'])) : '' ?></td>
        <td class="right nowrap"><?= $statusBadge($i) ?><?php if ($i['viewed_at']): ?> <span class="deliv deliv-ok" title="<?= e(t('inv.ev_viewed') . ' ' . $i['viewed_at']) ?>">👁</span><?php elseif ($i['opened_at']): ?> <span class="deliv deliv-open" title="<?= e(t('inv.ev_email_opened') . ' ' . $i['opened_at']) ?>">✉✓</span><?php elseif ($i['sent_at']): ?> <span class="deliv" title="<?= e(t('inv.sent') . ' ' . $i['sent_at'] . ' ' . $i['sent_to']) ?>">✉</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
