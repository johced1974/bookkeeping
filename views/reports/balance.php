<?php $title = t('report.balance'); $reportTitle = $title; $noFrom = true; $from = $year['start_date']; $n = count($cols);
$raw = ($_GET['signs'] ?? '') === 'raw';
$sg = fn (string $side, int $v) => $raw && $side === 'liabilities' ? -$v : $v; ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.balance_desc')) ?></p></div></div>
<?php require __DIR__ . '/_compare.php'; $extra .= '<label class="cmp-pill sign-pill" title="' . e(t('report.raw_signs_hint')) . '"><input type="checkbox" name="signs" value="raw"' . ($raw ? ' checked' : '') . ' onchange="this.form.submit()"><span>' . e(t('report.raw_signs')) . '</span></label>'; require __DIR__ . '/_range.php'; $period = t('report.as_of') . ' ' . $to . ($n > 1 ? ' · ' . t('report.compare') . ' ' . implode(', ', array_column(array_slice($cols, 1), 'label')) : ''); require __DIR__ . '/_header.php'; ?>
<div class="<?= $n === 1 ? 'grid-2' : 'stack-cards' ?>">
<?php foreach (['assets', 'liabilities'] as $side): ?>
  <section class="card statement">
    <h2><?= e(t('report.side_' . $side)) ?></h2>
    <div class="table-scroll">
    <table class="st-table cols-<?= $n ?>">
      <?php if ($n > 1): ?><thead><tr><th></th><?php foreach ($cols as $i => $c): ?><th class="right<?= $i ? ' cmp' : '' ?>"><?= e($c['label']) ?></th><?php endforeach; ?></tr></thead><?php endif; ?>
      <tbody>
      <?php foreach ($report['groups'] as $g): if ($g['side'] !== $side || !$g['lines']) continue; ?>
        <tr class="st-group-title"><td><?= e(t('report.g.' . $g['key'])) ?></td><?php foreach ($g['sums'] as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= e(money($sg($side, $v))) ?></td><?php endforeach; ?></tr>
        <?php foreach ($g['lines'] as $l): ?>
          <tr class="st-line"><td><?php if ($l['number']): ?><span class="mono muted"><?= (int) $l['number'] ?></span> <?php endif; ?><?= e($l['name']) ?></td><?php foreach ($l['amounts'] as $i => $v): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= $v ? e(money($sg($side, $v))) : '<span class="muted">–</span>' ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="st-total"><td><?= e(t('report.total_' . $side)) ?></td><?php foreach ($report['totals'] as $i => $tt): ?><td class="mono right<?= $i ? ' cmp' : '' ?>"><?= e(money($sg($side, $tt[$side]))) ?></td><?php endforeach; ?></tr></tfoot>
    </table>
    </div>
  </section>
<?php endforeach; ?>
</div>
<?php if ($report['gap'][0] !== 0): ?>
  <div class="flash flash-info"><?= e(t('report.unbooked_prior_note', ['diff' => money($report['gap'][0])])) ?></div>
<?php endif; ?>
<?php if ($raw): ?><p class="muted small"><?= e(t('report.raw_signs_hint')) ?></p><?php endif; ?>
