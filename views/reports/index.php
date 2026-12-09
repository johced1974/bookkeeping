<?php $title = t('nav.reports_all'); ?>
<div class="page-head"><div><h1><?= e(t('nav.reports_all')) ?></h1><p class="muted"><?= e($year['start_date']) ?> – <?= e($year['end_date']) ?></p></div></div>
<div class="report-grid">
  <?php foreach ([
      ['reports/vat', 'ico-pct', 'nav.vat', 'report.vat_desc'],
      ['reports/income', 'ico-chart', 'report.income', 'report.income_desc'],
      ['reports/balance', 'ico-scale', 'report.balance', 'report.balance_desc'],
      ['reports/trial-balance', 'ico-list', 'report.trial_balance', 'report.trial_balance_desc'],
      ['reports/ledger', 'ico-book', 'report.ledger', 'report.ledger_desc'],
      ['reports/journal', 'ico-doc', 'report.journal', 'report.journal_desc'],
  ] as [$href, $ico, $tk, $dk]): ?>
    <a class="report-card" href="<?= e(url($href)) ?>"><i class="ico <?= $ico ?>"></i><strong><?= e(t($tk)) ?></strong><span><?= e(t($dk)) ?></span></a>
  <?php endforeach; ?>
</div>
