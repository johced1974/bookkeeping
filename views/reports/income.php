<?php $title = t('report.income'); $reportTitle = $title; $period = "$from – $to"; ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.income_desc')) ?></p></div></div>
<?php require __DIR__ . '/_range.php'; require __DIR__ . '/_header.php'; ?>
<section class="card statement">
  <?php $running = 0; foreach ($report['groups'] as $i => $g): $running += $g['sum']; ?>
    <div class="st-group">
      <div class="st-row st-group-title"><span><?= e(t('report.g.' . $g['key'])) ?></span><span class="mono"><?= e(money($g['sum'])) ?></span></div>
      <?php foreach ($g['lines'] as $l): ?>
        <div class="st-row st-line"><span><span class="mono muted"><?= (int) $l['number'] ?></span> <?= e($l['name']) ?></span><span class="mono"><?= e(money($l['amount'])) ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php if ($g['key'] === 'other_operating_expenses'): ?><div class="st-row st-subtotal"><span><?= e(t('report.operating_result')) ?></span><span class="mono"><?= e(money($running)) ?></span></div><?php endif; ?>
    <?php if ($g['key'] === 'financial'): ?><div class="st-row st-subtotal"><span><?= e(t('report.result_after_financial')) ?></span><span class="mono"><?= e(money($running)) ?></span></div><?php endif; ?>
  <?php endforeach; ?>
  <div class="st-row st-total"><span><?= e(t('report.net_result')) ?></span><span class="mono"><?= e(money($report['result'])) ?></span></div>
</section>
