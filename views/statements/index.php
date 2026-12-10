<?php
$title = t('stmt.title');
$w = App\Core\Tenant::canWrite();
?>
<link rel="stylesheet" href="<?= e(asset('statements.css')) ?>">
<div class="page-head"><div><h1><?= e(t('stmt.title')) ?></h1><p class="muted"><?= e(t('stmt.sub')) ?></p></div></div>

<div class="grid-2 grid-2-wide">
  <?php if ($w): ?>
  <section class="card kx-upload">
    <h2><?= e(t('stmt.upload')) ?></h2>
    <p class="muted"><?= e(t('stmt.upload_desc')) ?></p>
    <form method="post" action="<?= e(url('statements')) ?>" enctype="multipart/form-data" class="stack" data-busy="<?= e(t('stmt.reading')) ?>">
      <?= csrf_field() ?>
      <label class="kx-drop">
        <input type="file" name="files[]" multiple required accept=".xlsx,.xls,.csv,.txt,.xml,.053,application/pdf,image/*">
        <span class="muted small"><?= e($ai ? t('stmt.ai_note') : t('stmt.ai_off')) ?></span>
      </label>
      <div class="form-grid">
        <label class="field"><span><?= e(t('stmt.kind')) ?></span>
          <select name="kind" data-kind>
            <option value="auto"><?= e(t('stmt.kind_auto')) ?></option>
            <option value="bank"><?= e(t('stmt.kind_bank')) ?></option>
            <option value="tax"><?= e(t('stmt.kind_tax')) ?></option>
          </select>
        </label>
        <label class="field" data-bank-acc><span><?= e(t('stmt.account')) ?></span>
          <select name="account">
            <?php foreach ($accounts as $a): if ((int) $a['number'] < 1900 || (int) $a['number'] > 1989) { continue; } ?>
              <option value="<?= (int) $a['number'] ?>"<?= (int) $a['number'] === $bank ? ' selected' : '' ?>><?= (int) $a['number'] ?> <?= e($a['name_sv']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <p class="muted small"><?= e(t('stmt.account_hint')) ?></p>
      <div><button class="btn btn-primary">⬆ <?= e(t('stmt.upload_btn')) ?></button></div>
    </form>
  </section>
  <?php endif; ?>
  <section class="card kx-how">
    <h2><?= e(t('stmt.how')) ?></h2>
    <ul class="kx-howlist">
      <li><strong>🏛</strong><span><?= e(t('stmt.how_tax')) ?></span></li>
      <li><strong>🏦</strong><span><?= e(t('stmt.how_bank')) ?></span></li>
      <li><strong>📅</strong><span><?= e(t('stmt.how_year')) ?></span></li>
    </ul>
  </section>
</div>

<section class="card">
  <h2><?= e(t('stmt.history')) ?></h2>
  <?php if (!$imports): ?>
    <div class="empty"><div class="empty-ico">🏦</div><p class="muted"><?= e(t('stmt.none')) ?></p></div>
  <?php else: ?>
  <div class="table-scroll">
  <table class="table table-hover">
    <thead><tr><th><?= e(t('stmt.col_file')) ?></th><th><?= e(t('stmt.kind')) ?></th><th><?= e(t('stmt.col_period')) ?></th><th class="right"><?= e(t('stmt.col_lines')) ?></th><th><?= e(t('stmt.col_open')) ?></th><th><?= e(t('stmt.col_uploaded')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($imports as $i): ?>
      <tr class="clickable" onclick="location.href='<?= e(url('statements/' . $i['id'])) ?>'">
        <td><a href="<?= e(url('statements/' . $i['id'])) ?>"><strong><?= e($i['original_name'] ?: '—') ?></strong></a>
          <?php if ((int) $i['duplicate_count']): ?><div class="muted small"><?= e(t('stmt.dups', ['count' => (int) $i['duplicate_count']])) ?></div><?php endif; ?></td>
        <td><span class="badge <?= $i['kind'] === 'tax' ? 'badge-warn' : 'badge-blue' ?>"><?= e(t($i['kind'] === 'tax' ? 'stmt.kind_tax' : 'stmt.kind_bank')) ?></span> <span class="mono muted"><?= (int) $i['account_number'] ?></span></td>
        <td class="nowrap"><?= e(($i['period_from'] ?? '') . ' – ' . ($i['period_to'] ?? '')) ?></td>
        <td class="right mono"><?= (int) $i['lines_now'] ?></td>
        <td><?php if ((int) $i['open_lines']): ?><span class="badge badge-draft"><?= e(t('stmt.open_lines', ['count' => (int) $i['open_lines']])) ?></span><?php elseif ((int) $i['lines_now']): ?><span class="badge badge-ok">✓ <?= e(t('stmt.all_done')) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td class="nowrap muted small"><?= e(substr((string) $i['created_at'], 0, 16)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</section>
<script>
(function () {
  document.querySelectorAll('form[data-busy]').forEach(function (f) {
    f.addEventListener('submit', function () { var b = f.querySelector('button'); if (b) { b.disabled = true; b.textContent = '⏳ ' + f.dataset.busy; } });
  });
  var k = document.querySelector('[data-kind]'), acc = document.querySelector('[data-bank-acc]');
  if (k && acc) { var upd = function () { acc.style.opacity = k.value === 'tax' ? '.45' : '1'; }; k.addEventListener('change', upd); upd(); }
})();
</script>
