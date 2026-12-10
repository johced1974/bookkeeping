<?php
$title = t('closing.archive');
$w = App\Core\Tenant::canWrite();
$open = (int) ($_GET['open'] ?? 0);
$kr = fn ($v) => number_format((float) $v, 0, ',', "\u{00A0}");
$defaultEnd = (new DateTimeImmutable($year['start_date']))->modify('-1 day')->format('Y-m-d');
?>
<div class="page-head">
  <div><h1><?= e(t('closing.archive')) ?></h1><p class="muted"><?= e(t('closing.archive_sub')) ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('bokslut')) ?>">← <?= e(t('nav.bokslut')) ?></a>
</div>

<?php if ($w): ?>
<section class="card bk-upload">
  <h2><?= e(t('closing.upload_previous')) ?></h2>
  <p class="muted"><?= e(t('closing.upload_help')) ?></p>
  <form method="post" action="<?= e(url('bokslut/archive')) ?>" enctype="multipart/form-data" class="stack" data-busy="<?= e(t('closing.reading')) ?>">
    <?= csrf_field() ?>
    <input type="file" name="files[]" multiple required accept="application/pdf,image/*,.sru,.SRU,text/plain">
    <div class="inline-form">
      <label class="field"><span><?= e(t('closing.period_end')) ?></span><input type="date" name="period_end" value="<?= e($defaultEnd) ?>"></label>
      <?php if ($ai): ?><label class="check"><input type="checkbox" name="read_now" value="1" checked> <?= e(t('closing.read_now')) ?></label><?php endif; ?>
    </div>
    <?php if (!$ai): ?><p class="muted small"><?= e(t('closing.ai_off')) ?></p><?php endif; ?>
    <button class="btn btn-primary">⬆ <?= e(t('closing.upload_btn')) ?></button>
  </form>
</section>
<?php endif; ?>

<?php if (!$docs): ?>
  <section class="card"><p class="muted"><?= e(t('closing.no_docs')) ?></p></section>
<?php endif; ?>

<?php foreach ($docs as $doc): $x = $doc['extracted']; ?>
<section class="card bk-doc">
  <div class="card-head">
    <div>
      <h2><?= $doc['kind'] === 'sru' ? '🧾' : '📄' ?> <?= e($doc['original_name']) ?></h2>
      <div class="muted small">
        <?= e(t('closing.kind_' . $doc['kind'])) ?>
        <?php if ($doc['period_end']): ?> · <?= e(t('closing.period')) ?> <?= e(($doc['period_start'] ?? '…') . ' – ' . $doc['period_end']) ?><?php endif; ?>
        · <?= e(fmt_date($doc['created_at'])) ?>
      </div>
    </div>
    <div class="head-actions">
      <a class="btn btn-ghost btn-sm" href="<?= e(url('bokslut/archive/' . $doc['id'] . '/file')) ?>" target="_blank" rel="noopener"><?= e(t('closing.open_file')) ?></a>
      <?php if ($w && $ai && $doc['kind'] === 'annual_report'): ?>
        <form method="post" action="<?= e(url('bokslut/archive/' . $doc['id'] . '/read')) ?>" data-busy="<?= e(t('closing.reading')) ?>"><?= csrf_field() ?><button class="btn <?= $x ? 'btn-ghost' : 'btn-primary' ?> btn-sm">🤖 <?= e(t($x ? 'closing.read_again' : 'closing.read_ai')) ?></button></form>
      <?php endif; ?>
      <?php if ($w): ?>
        <form method="post" action="<?= e(url('bokslut/archive/' . $doc['id'] . '/delete')) ?>" data-confirm="<?= e(t('closing.confirm_delete_doc')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('common.remove')) ?></button></form>
      <?php endif; ?>
    </div>
  </div>
  <?php if (!$x): ?>
    <p class="muted"><?= e(t($doc['kind'] === 'annual_report' ? 'closing.not_read' : 'closing.not_parsed')) ?></p>
  <?php elseif (($x['source'] ?? '') === 'sru'): ?>
    <details<?= $open === (int) $doc['id'] ? ' open' : '' ?>><summary><?= e(t('closing.sru_summary', ['forms' => implode(', ', array_keys($x['sru']['forms'])), 'period' => $x['sru']['period'] ?? '?'])) ?></summary>
      <?php foreach ($x['sru']['forms'] as $form => $vals): ?>
        <h3><?= e($form) ?></h3>
        <table class="table bk-mini">
        <?php foreach ($vals as $code => $v): $f = $def['fields'][$code] ?? $def['ink2s'][$code] ?? $def['ink2'][$code] ?? null; ?>
          <tr><td class="mono"><?= e($f[0] ?? '') ?></td><td><?= e($f[1] ?? $code) ?> <span class="muted small mono"><?= e($code) ?></span></td><td class="mono right"><?= e($kr($v)) ?></td></tr>
        <?php endforeach; ?>
        </table>
      <?php endforeach; ?>
    </details>
  <?php else: ?>
    <div class="bk-extract">
      <div><span class="muted small"><?= e(t('closing.x_company')) ?></span><strong><?= e(($x['company_name'] ?? '') . ' ' . ($x['org_nr'] ?? '')) ?></strong></div>
      <div><span class="muted small"><?= e(t('closing.x_values')) ?></span><strong><?= count((array) ($x['values'] ?? [])) ?> / <?= count((array) ($x['previous_values'] ?? [])) ?></strong></div>
      <div><span class="muted small"><?= e(t('k2.net_sales')) ?></span><strong class="mono"><?php foreach ((array) ($x['values'] ?? []) as $v) { if (($v['code'] ?? '') === '7410') { echo e($kr($v['amount'])); } } ?></strong></div>
      <div><span class="muted small"><?= e(t('closing.x_board')) ?></span><strong><?= e(implode(', ', array_map(fn ($b) => $b['name'] ?? '', (array) ($x['board'] ?? [])))) ?></strong></div>
    </div>
    <?php if (trim((string) ($x['notes'] ?? '')) !== ''): ?><p class="bk-alert info"><?= e(t('closing.x_notes')) ?>: <?= e($x['notes']) ?></p><?php endif; ?>
    <details<?= $open === (int) $doc['id'] ? ' open' : '' ?>><summary><?= e(t('closing.x_details')) ?></summary>
      <?php if (!empty($x['business_description'])): ?><p><strong><?= e(t('k2.business')) ?>:</strong> <?= e($x['business_description']) ?></p><?php endif; ?>
      <table class="table bk-mini">
        <thead><tr><th><?= e(t('closing.col_box')) ?></th><th></th><th class="right"><?= e(t('closing.x_year')) ?></th><th class="right"><?= e(t('closing.x_prev')) ?></th></tr></thead>
        <?php
        $cur = []; foreach ((array) ($x['values'] ?? []) as $v) { $cur[(string) $v['code']] = $v['amount']; }
        $prv = []; foreach ((array) ($x['previous_values'] ?? []) as $v) { $prv[(string) $v['code']] = $v['amount']; }
        foreach ($def['fields'] as $code => $f): if (!isset($cur[$code]) && !isset($prv[$code])) continue; ?>
          <tr><td class="mono"><?= e($f[0]) ?></td><td><?= e($f[1]) ?></td><td class="mono right"><?= isset($cur[$code]) ? e($kr($cur[$code])) : '' ?></td><td class="mono right muted"><?= isset($prv[$code]) ? e($kr($prv[$code])) : '' ?></td></tr>
        <?php endforeach; ?>
      </table>
    </details>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<script>
document.querySelectorAll('form[data-busy]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button'); if (b) { b.disabled = true; b.textContent = '⏳ ' + f.dataset.busy; }
  });
});
</script>
