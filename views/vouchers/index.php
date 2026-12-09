<?php $title = t('nav.vouchers'); ?>
<div class="page-head">
  <div><h1><?= e(t('nav.vouchers')) ?></h1><p class="muted"><?= e($year['start_date']) ?> – <?= e($year['end_date']) ?></p></div>
</div>
<section class="card">
  <form method="get" class="toolbar">
    <input type="search" name="q" value="<?= e($filter['q']) ?>" placeholder="<?= e(t('vouchers.search')) ?>" class="input-search">
    <div class="seg">
      <?php foreach (['' => t('common.all'), 'draft' => t('vouchers.drafts'), 'posted' => t('vouchers.posted')] as $k => $label): ?>
        <a class="seg-item<?= (string) $filter['status'] === $k ? ' on' : '' ?>" href="<?= e(url('vouchers', array_filter(['status' => $k, 'q' => $filter['q']]))) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </div>
  </form>
  <?php if (!$vouchers): ?>
    <div class="empty"><div class="empty-ico">🧾</div><p class="muted"><?= e(t('vouchers.none')) ?></p><?php if (App\Core\Tenant::canWrite()): ?><a class="btn btn-primary" href="<?= e(url('vouchers/new')) ?>"><?= e(t('vouchers.new')) ?></a><?php endif; ?></div>
  <?php else: ?>
  <table class="table table-hover">
    <thead><tr><th><?= e(t('vouchers.number')) ?></th><th><?= e(t('common.date')) ?></th><th><?= e(t('common.description')) ?></th><th class="right"><?= e(t('common.amount')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($vouchers as $v): ?>
      <tr class="clickable" data-href="<?= e(url('vouchers/' . $v['id'])) ?>">
        <td><?php if ($v['status'] === 'draft'): ?><span class="badge badge-draft"><?= e(t('vouchers.status_draft')) ?></span><?php else: ?><span class="vnum"><?= e($v['series'] . $v['number']) ?></span><?php endif; ?></td>
        <td class="nowrap"><?= e($v['voucher_date']) ?></td>
        <td><a href="<?= e(url('vouchers/' . $v['id'])) ?>"><?= e($v['description'] ?: t('vouchers.untitled')) ?></a>
          <?php if ($v['source'] !== 'manual'): ?><span class="badge badge-blue small"><?= e(t('vouchers.source_' . $v['source'])) ?></span><?php endif; ?>
          <?php if ($v['reversed_by_voucher_id']): ?><span class="badge badge-warn small"><?= e(t('vouchers.reversed')) ?></span><?php endif; ?></td>
        <td class="right mono"><?= e(money((int) $v['total_debit'])) ?><?php if ((int) $v['total_debit'] !== (int) $v['total_credit']): ?> <span class="badge badge-danger small">≠</span><?php endif; ?></td>
        <td class="right muted"><?= (int) $v['attachments'] ? '📎 ' . (int) $v['attachments'] : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
