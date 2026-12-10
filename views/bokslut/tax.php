<?php
use App\Services\YearCheckService;
$title = t('closing.step_entries');
$w = App\Core\Tenant::canWrite() && $year['status'] !== 'closed';
$d = $closing['data'];
$mv = fn ($k) => isset($d[$k]) && (int) $d[$k] !== 0 ? money((int) $d[$k]) : '';
$kr = fn (int $ore) => number_format((int) round($ore / 100), 0, ',', "\u{00A0}");
?>
<div class="page-head">
  <div><h1><?= e(t('closing.tax_title', ['year' => YearCheckService::label($year)])) ?></h1><p class="muted"><?= e(t('closing.tax_sub')) ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('bokslut')) ?>">← <?= e(t('nav.bokslut')) ?></a>
</div>

<div class="grid-2 grid-2-wide">
  <section class="card">
    <h2><?= e(t('closing.tax_calc')) ?></h2>
    <table class="table bk-calc">
      <tr><td><?= e(t('closing.result_before_tax')) ?></td><td class="mono right"><?= e(money($tax['result_before_tax'])) ?></td></tr>
      <tr><td><?= e(t('closing.booked_tax')) ?></td><td class="mono right"><?= e(money(-$tax['booked_tax'])) ?></td></tr>
      <tr class="bk-sub"><td><?= e(t('closing.book_result')) ?> <span class="muted small">(4.1/4.2)</span></td><td class="mono right"><?= e(money($tax['book_result'])) ?></td></tr>
      <tr><td>+ <?= e(t('closing.add_tax')) ?> <span class="muted small">(4.3a)</span></td><td class="mono right"><?= e(money($tax['booked_tax'])) ?></td></tr>
      <tr><td>+ <?= e(t('closing.nondeductible')) ?> <span class="muted small">(4.3c)</span></td><td class="mono right"><?= e(money($tax['nondeductible'])) ?></td></tr>
      <tr><td>− <?= e(t('closing.taxfree')) ?> <span class="muted small">(4.5c)</span></td><td class="mono right"><?= e(money(-$tax['taxfree'])) ?></td></tr>
      <tr><td>+ <?= e(t('closing.schablon')) ?> <span class="muted small">(4.6a)</span><?php if ($tax['tax_allocation_funds'] > 0 && $tax['slr_percent'] === null): ?> <span class="badge badge-warn"><?= e(t('closing.slr_missing')) ?></span><?php endif; ?></td><td class="mono right"><?= e(money($tax['schablon'])) ?></td></tr>
      <tr><td>− <?= e(t('closing.loss_cf')) ?> <span class="muted small">(4.14a)</span></td><td class="mono right"><?= e(money(-$tax['loss_carryforward'])) ?></td></tr>
      <tr class="bk-total"><td><?= e($tax['surplus'] > 0 ? t('closing.surplus') : t('closing.deficit')) ?> <span class="muted small">(<?= $tax['surplus'] > 0 ? '4.15 · 1.1' : '4.16 · 1.2' ?>)</span></td><td class="mono right"><?= e(money($tax['surplus'] > 0 ? $tax['surplus'] : $tax['deficit'])) ?></td></tr>
      <tr class="bk-total"><td><?= e(t('closing.corp_tax')) ?></td><td class="mono right"><?= e(money($tax['tax'])) ?></td></tr>
    </table>

    <h3><?= e(t('closing.entries')) ?></h3>
    <div class="bk-entries">
      <div class="bk-entry">
        <div><strong><?= e(t('closing.e_allocation')) ?></strong><small><?= e(t('closing.e_allocation_sub', ['max' => money($tax['max_allocation'])])) ?></small></div>
        <?php if ($w && $tax['max_allocation'] > 0): ?>
        <form method="post" action="<?= e(url('bokslut/voucher')) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="kind" value="allocation">
          <input name="amount" class="input-sm mono right" value="<?= e(money($tax['max_allocation'])) ?>" size="12"><button class="btn btn-ghost btn-sm"><?= e(t('closing.make_draft')) ?></button></form>
        <?php endif; ?>
      </div>
      <div class="bk-entry">
        <div><strong><?= e(t('closing.e_tax')) ?></strong><small><?= e($tax['tax_to_book'] !== 0 ? t('closing.tax_to_book', ['amount' => money($tax['tax_to_book'])]) : t('closing.tax_booked')) ?></small></div>
        <?php if ($w && $tax['tax_to_book'] !== 0): ?>
        <form method="post" action="<?= e(url('bokslut/voucher')) ?>"><?= csrf_field() ?><input type="hidden" name="kind" value="tax"><button class="btn btn-primary btn-sm"><?= e(t('closing.make_draft')) ?></button></form>
        <?php endif; ?>
      </div>
      <div class="bk-entry">
        <div><strong><?= e(t('closing.e_result')) ?></strong><small><?= e(t('closing.e_result_sub', ['amount' => money($books['result'])])) ?></small></div>
        <?php if ($w && $books['result'] !== 0): ?>
        <form method="post" action="<?= e(url('bokslut/voucher')) ?>"><?= csrf_field() ?><input type="hidden" name="kind" value="result"><button class="btn btn-ghost btn-sm"><?= e(t('closing.make_draft')) ?></button></form>
        <?php endif; ?>
      </div>
    </div>
    <p class="muted small"><?= e(t('closing.entries_note')) ?></p>
  </section>

  <section class="card">
    <h2><?= e(t('closing.adjustments')) ?></h2>
    <form method="post" action="<?= e(url('bokslut/save')) ?>" class="stack">
      <?= csrf_field() ?><input type="hidden" name="back" value="bokslut/tax">
      <label class="field"><span><?= e(t('closing.nondeductible_extra')) ?></span><input name="nondeductible_extra" class="mono" value="<?= e($mv('nondeductible_extra')) ?>" placeholder="0,00"<?= $w ? '' : ' disabled' ?>><small class="muted"><?= e(t('closing.nondeductible_hint', ['amount' => money($tax['nondeductible'] - (int) ($d['nondeductible_extra'] ?? 0))])) ?></small></label>
      <label class="field"><span><?= e(t('closing.taxfree_extra')) ?></span><input name="taxfree_extra" class="mono" value="<?= e($mv('taxfree_extra')) ?>" placeholder="0,00"<?= $w ? '' : ' disabled' ?>></label>
      <label class="field"><span><?= e(t('closing.loss_cf')) ?></span><input name="loss_carryforward" class="mono" value="<?= e($mv('loss_carryforward')) ?>" placeholder="0,00"<?= $w ? '' : ' disabled' ?>><small class="muted"><?= e(t('closing.loss_hint')) ?></small></label>
      <label class="field"><span><?= e(t('closing.slr')) ?></span><input name="slr_percent" class="mono" value="<?= e($d['slr_percent'] ?? '') ?>" placeholder="t.ex. 2,62"<?= $w ? '' : ' disabled' ?>><small class="muted"><?= e(t('closing.slr_hint', ['funds' => money($tax['tax_allocation_funds'])])) ?></small></label>
      <?php if ($w): ?><button class="btn btn-primary"><?= e(t('common.save')) ?></button><?php endif; ?>
    </form>
  </section>
</div>

<section class="card" id="ink2">
  <div class="card-head">
    <h2><?= e(t('closing.ink2_title', ['period' => $period])) ?></h2>
    <div class="head-actions">
      <?php if ($zip): ?><a class="btn btn-primary" href="<?= e(url('bokslut/sru')) ?>">⬇ <?= e(t('closing.download_sru')) ?></a><?php endif; ?>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('bokslut/sru', ['file' => 'info'])) ?>">INFO.SRU</a>
      <a class="btn btn-ghost btn-sm" href="<?= e(url('bokslut/sru', ['file' => 'blanketter'])) ?>">BLANKETTER.SRU</a>
    </div>
  </div>
  <?php if ($tax['tax_to_book'] !== 0): ?><p class="bk-alert warn"><?= e(t('closing.ink2_book_tax_first')) ?></p><?php endif; ?>
  <?php if ($books['unmapped']): ?><p class="bk-alert warn"><?= e(t('closing.unmapped', ['accounts' => implode(', ', array_keys($books['unmapped']))])) ?></p><?php endif; ?>
  <ol class="steps"><li><?= e(t('closing.sru_step1')) ?></li><li><?= e(t('closing.sru_step2')) ?></li><li><?= e(t('closing.sru_step3')) ?></li></ol>
  <p class="muted small"><?= e(t('closing.sru_codes_note')) ?></p>

  <div class="grid-2">
    <div>
      <h3>INK2 · INK2S</h3>
      <table class="table bk-mini">
        <thead><tr><th><?= e(t('closing.col_box')) ?></th><th></th><th class="right">kr</th></tr></thead>
        <?php foreach ($def['ink2'] + $def['ink2s'] as $code => $f): $v = $tax['ink2'][$code] ?? $tax['ink2s'][$code] ?? 0; if (!$v) continue; ?>
          <tr><td class="mono"><?= e($f[0]) ?></td><td><?= e($f[1]) ?> <span class="muted small mono"><?= e($code) ?></span></td><td class="mono right"><?= e(number_format($v, 0, ',', "\u{00A0}")) ?></td></tr>
        <?php endforeach; ?>
      </table>
    </div>
    <div>
      <h3>INK2R</h3>
      <table class="table bk-mini">
        <thead><tr><th><?= e(t('closing.col_box')) ?></th><th></th><th class="right">kr</th></tr></thead>
        <?php foreach ($def['fields'] as $code => $f): $v = $books['values'][$code] ?? 0; if (!$v) continue; ?>
          <tr title="<?= e(implode(', ', array_keys($books['accounts'][$code] ?? []))) ?>"><td class="mono"><?= e($f[0]) ?></td><td><?= e($f[1]) ?> <span class="muted small mono"><?= e($code) ?></span></td><td class="mono right"><?= e($kr($v)) ?></td></tr>
        <?php endforeach; ?>
      </table>
    </div>
  </div>
</section>
