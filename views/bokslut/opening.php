<?php
use App\Services\YearCheckService;
$title = t('closing.ib_title');
$kr = fn (int $v) => number_format($v, 0, ',', "\u{00A0}");
$groups = ['asset' => t('closing.ib_assets'), 'liab' => t('closing.ib_liabs')];
?>
<div class="page-head">
  <div><h1><?= e(t('closing.ib_title')) ?></h1>
    <p class="muted"><?= e(t('closing.ib_sub', ['source' => $plan['source'], 'label' => $plan['label'], 'year' => YearCheckService::label($year)])) ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('bokslut')) ?>">← <?= e(t('nav.bokslut')) ?></a>
</div>

<form method="post" action="<?= e(url('bokslut/opening')) ?>" class="card bk-ib" id="bk-ib">
  <?= csrf_field() ?>
  <p class="muted"><?= e(t('closing.ib_how')) ?></p>
  <?php if ($plan['existing']): ?><p class="bk-alert warn"><?= e(t('closing.ib_replaces', ['count' => $plan['existing']])) ?></p><?php endif; ?>
  <datalist id="bk-ib-accounts">
    <?php foreach ($accounts as $n => $a): if ($n >= 1000 && $n <= 2999): ?><option value="<?= (int) $n ?>"><?= e($n . ' ' . App\Services\AccountService::name($a)) ?></option><?php endif; endforeach; ?>
  </datalist>
  <?php foreach ($groups as $side => $heading): ?>
    <h2><?= e($heading) ?></h2>
    <table class="table">
      <thead><tr><th><?= e(t('closing.ib_col_item')) ?></th><th><?= e(t('closing.ib_col_account')) ?></th><th class="right"><?= e(t('closing.ib_col_amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($plan['rows'] as $row): if ($row['side'] !== $side) continue; $a = $accounts[$row['account']] ?? null; ?>
        <tr>
          <td><span class="muted small"><?= e($row['ruta']) ?></span> <?= e($row['label']) ?></td>
          <td>
            <input type="hidden" name="side[]" value="<?= e($side) ?>">
            <input class="input-sm mono bk-ib-acc" name="account[]" value="<?= (int) $row['account'] ?>" list="bk-ib-accounts" inputmode="numeric" size="6" required>
            <span class="muted small bk-ib-accname"><?= $a ? e(App\Services\AccountService::name($a)) : '' ?></span>
          </td>
          <td class="right"><input class="input-sm mono right bk-ib-amt" data-side="<?= e($side) ?>" name="amount[]" value="<?= e($kr($row['kr'])) ?>" size="12"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th colspan="2"><?= e(t($side === 'asset' ? 'closing.ib_sum_assets' : 'closing.ib_sum_liabs')) ?></th><th class="right mono" data-sum="<?= e($side) ?>"></th></tr></tfoot>
    </table>
  <?php endforeach; ?>
  <p class="bk-reading" id="bk-ib-status"></p>
  <p class="muted small" id="bk-ib-help" hidden><?= e(t('closing.ib_help_unbalanced')) ?><?php if ($plan['doc_id']): ?> <a href="<?= e(url('bokslut/archive/' . $plan['doc_id'] . '/file')) ?>" target="_blank" rel="noopener"><?= e(t('closing.ib_open_pdf', ['source' => $plan['source']])) ?></a><?php endif; ?></p>
  <button class="btn btn-primary" id="bk-ib-save"><?= e(t('closing.ib_save')) ?></button>
</form>
<script>
(function () {
  var form = document.getElementById('bk-ib');
  var names = {};
  form.querySelectorAll('#bk-ib-accounts option').forEach(function (o) { names[o.value] = o.textContent.replace(/^\d+\s/, ''); });
  var parse = function (v) { v = String(v).replace(/[\s ]/g, '').replace(',', '.'); var n = parseFloat(v); return isNaN(n) ? 0 : Math.round(n * 100); };
  var fmt = function (o) { return (o / 100).toLocaleString('sv-SE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  var msgs = { ok: <?= json_encode(t('closing.ib_balanced')) ?>, bad: <?= json_encode(t('closing.ib_unbalanced')) ?> };
  function update() {
    var s = { asset: 0, liab: 0 };
    form.querySelectorAll('.bk-ib-amt').forEach(function (i) { s[i.dataset.side] += parse(i.value); });
    form.querySelector('[data-sum=asset]').textContent = fmt(s.asset);
    form.querySelector('[data-sum=liab]').textContent = fmt(s.liab);
    var st = document.getElementById('bk-ib-status'), diff = s.asset - s.liab;
    st.textContent = diff === 0 ? msgs.ok : msgs.bad.replace('{diff}', fmt(diff));
    st.classList.toggle('err', diff !== 0);
    document.getElementById('bk-ib-save').disabled = diff !== 0;
    document.getElementById('bk-ib-help').hidden = diff === 0;
  }
  form.addEventListener('input', function (e) {
    if (e.target.classList.contains('bk-ib-acc')) { e.target.nextElementSibling.textContent = names[e.target.value] || ''; }
    update();
  });
  update();
})();
</script>
