<?php
$title = t('nav.vouchers');
// Sortable column header: click to sort, click again to reverse.
$sortTh = function (string $key, string $label, string $cls = '') use ($filter): string {
    $on = $filter['sort'] === $key;
    $dir = $on && $filter['dir'] === 'asc' ? 'desc' : 'asc';
    $href = url('vouchers', array_filter(['status' => $filter['status'], 'q' => $filter['q'], 'sort' => $key, 'dir' => $dir]));
    $arrow = $on ? ($filter['dir'] === 'asc' ? '▲' : '▼') : '↕';
    return '<th class="' . $cls . '"><a class="sort-link' . ($on ? ' on' : '') . '" href="' . e($href) . '">' . e($label) . ' <span class="sort-arrow">' . $arrow . '</span></a></th>';
};
$keep = array_filter(['sort' => $filter['sort'] !== 'number' ? $filter['sort'] : null, 'dir' => $filter['dir'] !== 'asc' ? $filter['dir'] : null]);
?>
<div class="page-head">
  <div><h1><?= e(t('nav.vouchers')) ?></h1><p class="muted"><?= e($year['start_date']) ?> – <?= e($year['end_date']) ?></p></div>
</div>
<section class="card">
  <form method="get" class="toolbar">
    <?php foreach ($keep as $hk => $hv): ?><input type="hidden" name="<?= e($hk) ?>" value="<?= e($hv) ?>"><?php endforeach; ?>
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('vouchers.search')) ?>" class="input-search">
    <div class="seg">
      <?php foreach (['' => t('common.all'), 'draft' => t('vouchers.drafts'), 'posted' => t('vouchers.posted')] as $k => $label): ?>
        <a class="seg-item<?= (string) $filter['status'] === $k ? ' on' : '' ?>" href="<?= e(url('vouchers', array_filter(['status' => $k, 'q' => $filter['q']]) + $keep)) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </div>
  </form>
  <?php if (!$vouchers): ?>
    <div class="empty"><div class="empty-ico">🧾</div><p class="muted"><?= e(t('vouchers.none')) ?></p><?php if (App\Core\Tenant::canWrite()): ?><a class="btn btn-primary" href="<?= e(url('vouchers/new')) ?>"><?= e(t('vouchers.new')) ?></a><?php endif; ?></div>
  <?php else: ?>
  <table class="table table-hover">
    <thead><tr><?= $sortTh('number', t('vouchers.number')) ?><?= $sortTh('date', t('common.date'), 'col-date') ?><?= $sortTh('description', t('common.description')) ?><?= $sortTh('amount', t('common.amount'), 'right') ?><th></th></tr></thead>
    <tbody>
    <?php foreach ($vouchers as $v): ?>
      <tr class="clickable" data-href="<?= e(url('vouchers/' . $v['id'])) ?>">
        <td><?php if ($v['status'] === 'draft'): ?><span class="badge badge-draft"><?= e(t('vouchers.status_draft')) ?></span><?php else: ?><span class="vnum"><?= e($v['series'] . $v['number']) ?></span><?php endif; ?></td>
        <td class="nowrap col-date"><?= e($v['voucher_date']) ?></td>
        <td><a href="<?= e(url('vouchers/' . $v['id'])) ?>"><?= e($v['description'] ?: t('vouchers.untitled')) ?></a><small class="m-only muted"><?= e($v['voucher_date']) ?></small>
          <?php if ($v['source'] !== 'manual'): ?><span class="badge badge-blue small"><?= e(t('vouchers.source_' . $v['source'])) ?></span><?php endif; ?>
          <?php if ($v['reversed_by_voucher_id']): ?><span class="badge badge-warn small"><?= e(t('vouchers.reversed')) ?></span><?php endif; ?></td>
        <td class="right mono"><?= e(money((int) $v['total_debit'])) ?><?php if ((int) $v['total_debit'] !== (int) $v['total_credit']): ?> <span class="badge badge-danger small">≠</span><?php endif; ?></td>
        <td class="right muted nowrap"><?= (int) $v['attachments'] ? '📎 ' . (int) $v['attachments'] : '' ?>
          <?php if ($v['status'] === 'draft' && App\Core\Tenant::canWrite()): ?>
            <form method="post" action="<?= e(url('vouchers/' . $v['id'] . '/delete')) ?>" class="row-delete" data-confirm="<?= e(t('vouchers.confirm_delete_named', ['name' => $v['description'] ?: t('vouchers.untitled')])) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="1"><button class="icon-btn icon-btn-danger" title="<?= e(t('vouchers.delete_draft')) ?>" aria-label="<?= e(t('vouchers.delete_draft')) ?>"><i class="ico ico-trash"></i></button></form>
          <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
