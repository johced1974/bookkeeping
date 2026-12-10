<?php
$title = t('link.title');
$w = App\Core\Tenant::canWrite();
?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<div class="page-head">
  <div><h1><?= e(t('link.title')) ?></h1><p class="muted"><?= e(t('link.sub')) ?></p></div>
</div>
<div class="si-kpis">
  <div class="kpi <?= $items ? 'kpi-amber' : 'kpi-teal' ?>"><div class="kpi-label"><?= e(t('link.kpi_count')) ?></div><div class="kpi-value"><?= count($items) ?></div><div class="kpi-sub"><?= e(t('link.kpi_balance', ['amount' => money($balance)])) ?></div></div>
  <a class="kpi kpi-blue" href="<?= e(url('statements')) ?>"><div class="kpi-label"><?= e(t('link.kpi_statement')) ?></div><div class="kpi-value"><?= (int) $statementOpen ?></div><div class="kpi-sub"><?= e(t('link.kpi_statement_sub')) ?></div></a>
</div>
<section class="card">
  <?php if (!$items): ?>
    <div class="empty"><div class="empty-ico">✅</div><p class="muted"><?= e(t('link.none')) ?></p><p class="muted small"><?= e(t('link.none_hint')) ?></p></div>
  <?php else: ?>
  <div class="table-scroll"><table class="table table-hover">
    <thead><tr><th><?= e(t('vouchers.number')) ?></th><th class="col-date"><?= e(t('common.date')) ?></th><th><?= e(t('common.description')) ?></th><th class="right"><?= e(t('link.col_in')) ?></th><th class="right"><?= e(t('link.col_out')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr class="clickable" data-href="<?= e(url('vouchers/' . $i['id'])) ?>">
        <td><span class="vnum"><?= e($i['label']) ?></span></td>
        <td class="nowrap col-date"><?= e($i['date']) ?></td>
        <td><a href="<?= e(url('vouchers/' . $i['id'])) ?>"><?= e($i['text'] ?: '—') ?></a><small class="m-only muted"><?= e($i['date']) ?></small></td>
        <td class="right mono kx-pos"><?= $i['amount'] > 0 ? e(money($i['amount'])) : '' ?></td>
        <td class="right mono kx-neg"><?= $i['amount'] < 0 ? e(money(-$i['amount'])) : '' ?></td>
        <td class="right nowrap"><?php if ($w): ?><button type="button" class="btn btn-primary btn-sm" data-link-voucher="<?= (int) $i['id'] ?>" data-link-label="<?= e($i['label'] . ' · ' . $i['date'] . ' · ' . money(abs($i['amount'])) . ' kr · ' . $i['text']) ?>">🔗 <?= e(t('link.btn_link_invoice')) ?></button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<p class="muted small si-foot"><?= e(t('link.foot')) ?></p>
<?php require __DIR__ . '/_dialog.php'; ?>
