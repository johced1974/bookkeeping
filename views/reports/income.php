<?php $title = t('report.income'); $reportTitle = $title; $period = implode(' · ', array_column($cols, 'label')) . ($from !== $year['start_date'] || $to !== $year['end_date'] ? '' : ''); $n = count($cols); ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.income_desc')) ?></p></div></div>
<?php require __DIR__ . '/_compare.php'; require __DIR__ . '/_range.php'; $period = "$from – $to" . ($n > 1 ? ' · ' . t('report.compare') . ' ' . implode(', ', array_column(array_slice($cols, 1), 'label')) : ''); require __DIR__ . '/_header.php'; ?>
<section class="card statement">
  <div class="table-scroll">
  <table class="st-table cols-<?= $n ?>">
    <thead><tr><th></th><?php foreach ($cols as $i => $c): ?><th class="right<?= $i ? ' cmp' : '' ?>"><?= e($c['label']) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php $running = array_fill(0, $n, 0); foreach ($report['groups'] as $g): foreach ($g['sums'] as $i => $v) { $running[$i] += $v; } ?>
      <tr class="st-group-title"><td><?= e(t('report.g.' . $g['key'])) ?></td><?php foreach ($g['sums'] as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= e(money($v)) ?></td><?php endforeach; ?></tr>
      <?php foreach ($g['lines'] as $l): ?>
        <tr class="st-line"><td><span class="mono muted"><?= (int) $l['number'] ?></span> <?= e($l['name']) ?></td><?php foreach ($l['amounts'] as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= $v ? e(money($v)) : '<span class="muted">–</span>' ?></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      <?php if (in_array($g['key'], ['other_operating_expenses', 'financial'], true)): ?>
        <tr class="st-subtotal"><td><?= e(t($g['key'] === 'financial' ? 'report.result_after_financial' : 'report.operating_result')) ?></td><?php foreach ($running as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= e(money($v)) ?></td><?php endforeach; ?></tr>
      <?php endif; ?>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="st-total"><td><?= e(t('report.net_result')) ?></td><?php foreach ($report['result'] as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= e(money($v)) ?></td><?php endforeach; ?></tr></tfoot>
  </table>
  </div>
</section>
