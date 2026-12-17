<?php
$title = t('nav.vat');
$b = $report['boxes'];
$reportTitle = t('vat.title'); $period = "$from – $to";
$box = function (string $n) use ($b) { return $b[$n] ?? 0; };
?>
<div class="page-head">
  <div><h1><?= e(t('vat.title')) ?></h1><p class="muted"><?= e(t('vat.sub', ['period' => t('vat.period_' . $tenant['vat_period'])])) ?></p></div>
  <button type="button" class="btn btn-ghost no-print" onclick="window.print()">🖨 <?= e(t('common.print')) ?></button>
</div>
<?php require __DIR__ . '/_header.php'; ?>
<div class="toolbar no-print period-tabs">
  <?php foreach ($periods as $i => $p): ?>
    <a class="period-tab<?= $i === $sel ? ' on' : '' ?>" href="<?= e(url('reports/vat', ['p' => $i])) ?>"><?= e(App\Services\VatPeriodLabel::label($p[0], $p[1], $tenant['vat_period'])) ?></a>
  <?php endforeach; ?>
</div>

<div class="vat-layout">
  <section class="card vat-form">
    <div class="vat-summary <?= $box('49') < 0 ? 'refund' : '' ?>">
      <div>
        <div class="muted small"><?= e(t('vat.box')) ?> 49 · <?= e($box('49') < 0 ? t('vat.to_receive') : t('vat.to_pay')) ?></div>
        <div class="vat-big"><?= e(number_format(abs($box('49')), 0, ',', "\u{00A0}")) ?> kr</div>
      </div>
      <div class="right">
        <div class="muted small"><?= e(t('vat.period')) ?></div><div class="strong"><?= e("$from – $to") ?></div>
        <div class="muted small"><?= e(t('vat.due')) ?> ≈ <?= e($dueNote) ?></div>
      </div>
    </div>
    <?php foreach (App\Services\VatReportService::SECTIONS as $sec => $boxes): ?>
      <div class="vat-section">
        <div class="vat-section-title"><span class="sec-letter"><?= $sec ?></span><?= e(t('vat.section_' . $sec)) ?></div>
        <?php foreach ($boxes as $n): ?>
          <div class="vat-line<?= $box($n) !== 0 ? ' has' : '' ?>">
            <span class="vat-no"><?= $n ?></span>
            <span class="vat-text"><?= e(t('vat.box_' . $n)) ?></span>
            <span class="vat-amt mono"><?= e(number_format($box($n), 0, ',', "\u{00A0}")) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </section>

  <aside class="vat-side">
    <section class="card no-print">
      <h3><?= e(t('vat.settlement')) ?></h3>
      <?php if ($existing): ?>
        <p class="muted"><?= e(t('vat.already_settled')) ?></p>
        <a class="btn btn-ghost btn-block" href="<?= e(url('vouchers/' . $existing['settlement_voucher_id'])) ?>"><?= e(t('vat.show_settlement')) ?></a>
      <?php elseif (App\Core\Tenant::canWrite()): ?>
        <p class="muted small"><?= e(t('vat.settlement_desc')) ?></p>
        <form method="post" action="<?= e(url('reports/vat/settle')) ?>" class="stack" data-confirm="<?= e(t('vat.confirm_settle')) ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="from" value="<?= e($from) ?>"><input type="hidden" name="to" value="<?= e($to) ?>">
          <label class="field"><span><?= e(t('common.date')) ?></span><input type="date" name="date" value="<?= e($to) ?>"></label>
          <label class="check"><input type="checkbox" name="lock" value="1" checked><span><?= e(t('vat.lock_period')) ?></span></label>
          <button class="btn btn-primary btn-block"><?= e(t('vat.create_settlement')) ?></button>
        </form>
      <?php endif; ?>
    </section>
    <section class="card no-print">
      <h3><?= e(t('vat.skv_file')) ?></h3>
      <p class="muted small"><?= e(t($existing ? 'vat.skv_file_desc' : 'vat.skv_file_desc_unsettled')) ?></p>
      <a class="btn btn-primary btn-block" href="<?= e(url('reports/vat/file', ['from' => $from, 'to' => $to])) ?>">⬇ <?= e(t('vat.skv_file_download')) ?></a>
      <p class="muted small"><a href="https://www.skatteverket.se/foretag/moms/deklareramoms" target="_blank" rel="noopener"><?= e(t('vat.skv_file_where')) ?></a></p>
    </section>
    <section class="card">
      <h3><?= e(t('vat.accounts')) ?></h3>
      <?php if (!$report['accounts']): ?><p class="muted small"><?= e(t('vat.no_transactions')) ?></p><?php endif; ?>
      <table class="table table-compact">
        <?php foreach ($report['accounts'] as $a): ?>
          <tr><td class="mono"><?= (int) $a['number'] ?></td><td class="small"><?= e(App\Services\AccountService::name($a)) ?></td><td><span class="badge badge-blue"><?= e($a['box']) ?></span></td><td class="right mono"><?= e(money((int) $a['amount'])) ?></td></tr>
        <?php endforeach; ?>
      </table>
    </section>
    <?php if ($returns): ?>
    <section class="card no-print">
      <h3><?= e(t('vat.history')) ?></h3>
      <ul class="list">
        <?php foreach ($returns as $ret): $bx = json_decode($ret['boxes_json'], true); ?>
          <li><a href="<?= e(url('vouchers/' . $ret['settlement_voucher_id'])) ?>"><span class="list-main"><?= e($ret['period_start'] . ' – ' . $ret['period_end']) ?></span><span class="mono"><?= e(number_format((int) ($bx['49'] ?? 0), 0, ',', "\u{00A0}")) ?> kr</span></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
