<?php $title = t('report.balance'); $reportTitle = $title; $period = t('report.as_of') . ' ' . $to; $noFrom = true; $from = $year['start_date']; ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.balance_desc')) ?></p></div></div>
<?php require __DIR__ . '/_range.php'; require __DIR__ . '/_header.php'; ?>
<div class="grid-2">
<?php foreach (['assets', 'liabilities'] as $side): ?>
  <section class="card statement">
    <h2><?= e(t('report.side_' . $side)) ?></h2>
    <?php foreach ($report['groups'] as $g): if ($g['side'] !== $side || !$g['lines']) continue; ?>
      <div class="st-group">
        <div class="st-row st-group-title"><span><?= e(t('report.g.' . $g['key'])) ?></span><span class="mono"><?= e(money($g['sum'])) ?></span></div>
        <?php foreach ($g['lines'] as $l): ?>
          <div class="st-row st-line"><span><?php if ($l['number']): ?><span class="mono muted"><?= (int) $l['number'] ?></span> <?php endif; ?><?= e($l['name']) ?></span><span class="mono"><?= e(money($l['amount'])) ?></span></div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <div class="st-row st-total"><span><?= e(t('report.total_' . $side)) ?></span><span class="mono"><?= e(money($report['totals'][$side])) ?></span></div>
  </section>
<?php endforeach; ?>
</div>
<?php if ($report['totals']['assets'] !== $report['totals']['liabilities']): ?>
  <div class="flash flash-error"><?= e(t('report.balance_mismatch', ['diff' => money($report['totals']['assets'] - $report['totals']['liabilities'])])) ?></div>
<?php endif; ?>
