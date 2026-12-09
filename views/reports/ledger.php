<?php
$title = t('report.ledger'); $reportTitle = $title; $period = "$from – $to";
$extra = '<label class="field field-inline"><span>' . e(t('report.accounts')) . '</span><input type="number" name="account_from" value="' . e($af ?? '') . '" placeholder="1000" class="input-xs"> – <input type="number" name="account_to" value="' . e($at ?? '') . '" placeholder="8999" class="input-xs"></label>';
?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.ledger_desc')) ?></p></div></div>
<?php require __DIR__ . '/_range.php'; require __DIR__ . '/_header.php'; ?>
<?php if (!$ledger): ?><div class="card empty"><p class="muted"><?= e(t('report.no_data')) ?></p></div><?php endif; ?>
<?php foreach ($ledger as $acc): ?>
<section class="card ledger-card">
  <div class="card-head"><h2><span class="mono"><?= (int) $acc['number'] ?></span> <?= e($acc['name']) ?></h2><span class="muted"><?= e(t('report.closing')) ?>: <strong class="mono"><?= e(money($acc['closing'])) ?></strong></span></div>
  <table class="table table-compact report-table">
    <thead><tr><th><?= e(t('vouchers.number')) ?></th><th><?= e(t('common.date')) ?></th><th><?= e(t('common.description')) ?></th><th class="right"><?= e(t('vouchers.debit')) ?></th><th class="right"><?= e(t('vouchers.credit')) ?></th><th class="right"><?= e(t('report.balance_col')) ?></th></tr></thead>
    <tbody>
      <tr class="muted"><td></td><td><?= e($from) ?></td><td><?= e(t('report.opening')) ?></td><td></td><td></td><td class="right mono"><?= e(money($acc['opening'])) ?></td></tr>
      <?php foreach ($acc['lines'] as $l): ?>
        <tr>
          <td><a class="vnum" href="<?= e(url('vouchers/' . $l['voucher_id'])) ?>"><?= e($l['series'] . $l['number']) ?></a></td>
          <td class="nowrap"><?= e($l['voucher_date']) ?></td>
          <td><?= e($l['description']) ?><?= $l['row_text'] !== '' ? ' <span class="muted">· ' . e($l['row_text']) . '</span>' : '' ?></td>
          <td class="right mono"><?= e(money((int) $l['debit_ore'], true)) ?></td>
          <td class="right mono"><?= e(money((int) $l['credit_ore'], true)) ?></td>
          <td class="right mono"><?= e(money($l['balance'])) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endforeach; ?>
