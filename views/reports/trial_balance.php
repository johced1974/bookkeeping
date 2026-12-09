<?php $title = t('report.trial_balance'); $reportTitle = $title; $period = "$from – $to"; ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.trial_balance_desc')) ?></p></div></div>
<?php require __DIR__ . '/_range.php'; require __DIR__ . '/_header.php'; ?>
<section class="card">
  <table class="table table-compact report-table">
    <thead><tr><th><?= e(t('accounts.number')) ?></th><th><?= e(t('accounts.name')) ?></th><th class="right"><?= e(t('report.opening')) ?></th><th class="right"><?= e(t('vouchers.debit')) ?></th><th class="right"><?= e(t('vouchers.credit')) ?></th><th class="right"><?= e(t('report.closing')) ?></th></tr></thead>
    <tbody>
    <?php $lastClass = null; foreach ($tb['rows'] as $r): $cls = intdiv($r['number'], 1000); if ($cls !== $lastClass): $lastClass = $cls; ?>
      <tr class="group-row"><td colspan="6"><?= e(t('accounts.class_' . $cls)) ?></td></tr>
    <?php endif; ?>
      <tr>
        <td class="mono"><a class="link" href="<?= e(url('reports/ledger', ['from' => $from, 'to' => $to, 'account_from' => $r['number'], 'account_to' => $r['number']])) ?>"><?= (int) $r['number'] ?></a></td>
        <td><?= e($r['name']) ?></td>
        <td class="right mono"><?= e(money($r['opening'], true)) ?></td>
        <td class="right mono"><?= e(money($r['debit'], true)) ?></td>
        <td class="right mono"><?= e(money($r['credit'], true)) ?></td>
        <td class="right mono strong"><?= e(money($r['closing'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="2"><?= e(t('vouchers.total')) ?></td><td class="right mono"><?= e(money($tb['totals']['opening'])) ?></td><td class="right mono"><?= e(money($tb['totals']['debit'])) ?></td><td class="right mono"><?= e(money($tb['totals']['credit'])) ?></td><td class="right mono"><?= e(money($tb['totals']['closing'])) ?></td></tr></tfoot>
  </table>
</section>
