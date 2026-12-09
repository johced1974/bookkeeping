<?php $tn = App\Core\Tenant::current(); ?>
<div class="print-header">
  <div><strong><?= e($tn['name']) ?></strong> · <?= e($tn['org_nr']) ?></div>
  <div><?= e($reportTitle) ?> · <?= e($period) ?></div>
  <div class="muted small"><?= e(t('report.printed')) ?> <?= e(date('Y-m-d H:i')) ?></div>
</div>
