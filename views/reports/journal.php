<?php $title = t('report.journal'); $reportTitle = $title; $period = "$from – $to"; ?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('report.journal_desc')) ?></p></div></div>
<?php require __DIR__ . '/_range.php'; require __DIR__ . '/_header.php'; ?>
<?php if (!$vouchers): ?><div class="card empty"><p class="muted"><?= e(t('report.no_data')) ?></p></div><?php endif; ?>
<section class="card">
<?php foreach ($vouchers as $v): ?>
  <div class="journal-v">
    <div class="journal-head"><a class="vnum" href="<?= e(url('vouchers/' . $v['id'])) ?>"><?= e($v['series'] . $v['number']) ?></a><span><?= e($v['voucher_date']) ?></span><strong><?= e($v['description']) ?></strong><span class="muted small"><?= e(t('report.registered')) ?> <?= e(substr((string) $v['posted_at'], 0, 10)) ?></span></div>
    <table class="table table-compact report-table">
      <?php foreach ($v['rows'] as $r): ?>
        <tr><td class="mono" style="width:80px"><?= (int) $r['account_number'] ?></td><td><?= e($r['description']) ?></td><td class="right mono" style="width:140px"><?= e(money((int) $r['debit_ore'], true)) ?></td><td class="right mono" style="width:140px"><?= e(money((int) $r['credit_ore'], true)) ?></td></tr>
      <?php endforeach; ?>
    </table>
  </div>
<?php endforeach; ?>
</section>
