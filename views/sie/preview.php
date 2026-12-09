<?php
use App\Core\Money;
$title = t('sie.preview_title');
$tr = fn (array $m) => t($m[0], $m[1]);
$ok = !$a['errors'];
$v = $a['vouchers'];
?>
<div class="page-head"><div><div class="crumbs"><a href="<?= e(url('sie')) ?>"><?= e(t('nav.sie')) ?></a> /</div><h1><?= e(t('sie.preview_title')) ?></h1><p class="muted"><?= e(t('sie.preview_sub')) ?></p></div></div>

<?php if ($a['errors']): ?>
<div class="card sie-alert sie-alert-error">
  <h2>⛔ <?= e(t('sie.cannot_import')) ?></h2>
  <ul><?php foreach (array_slice($a['errors'], 0, 20) as $m): ?><li><?= e($tr($m)) ?></li><?php endforeach; ?>
  <?php if (count($a['errors']) > 20): ?><li class="muted"><?= e(t('sie.and_more', ['count' => count($a['errors']) - 20])) ?></li><?php endif; ?></ul>
</div>
<?php endif; ?>
<?php if ($a['warnings']): ?>
<div class="card sie-alert sie-alert-warn">
  <h2>⚠ <?= e(t('sie.check_this')) ?></h2>
  <ul><?php foreach ($a['warnings'] as $m): ?><li><?= e($tr($m)) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<div class="grid-2">
  <section class="card">
    <h2><?= e(t('sie.from_file')) ?></h2>
    <dl class="sie-dl">
      <dt><?= e(t('sie.file')) ?></dt><dd><?= e($filename) ?></dd>
      <dt><?= e(t('sie.company')) ?></dt><dd><strong><?= e($a['company']['name'] ?? '—') ?></strong><?= $a['company']['orgnr'] ? ' · ' . e($a['company']['orgnr']) : '' ?></dd>
      <dt><?= e(t('sie.program')) ?></dt><dd><?= e($a['company']['program'] ?: '—') ?></dd>
      <dt><?= e(t('sie.year')) ?></dt><dd><strong><?= e($a['year']['start'] . ' – ' . $a['year']['end']) ?></strong> <span class="badge <?= $a['year']['exists'] ? '' : 'badge-blue' ?>"><?= e(t($a['year']['exists'] ? 'sie.year_exists' : 'sie.year_new')) ?></span></dd>
    </dl>
  </section>
  <section class="card">
    <h2><?= e(t('sie.will_import')) ?></h2>
    <dl class="sie-dl">
      <dt><?= e(t('sie.vouchers')) ?></dt><dd><strong><?= (int) $v['import'] ?></strong><?php if ($v['skipped']): ?> <span class="muted small"><?= e(t('sie.of_in_file', ['count' => $v['in_file']])) ?></span><?php endif; ?></dd>
      <dt><?= e(t('sie.series')) ?></dt><dd><?php foreach ($v['by_series'] as $code => $b): ?><span class="badge"><?= e($code) ?> <?= isset($b['first']) ? e($b['first'] . '–' . $b['last']) : '' ?> · <?= (int) $b['count'] ?></span> <?php endforeach; ?><?= $v['by_series'] ? '' : '—' ?></dd>
      <dt><?= e(t('sie.turnover')) ?></dt><dd class="mono"><?= e(Money::format($v['debit_total'])) ?> kr</dd>
      <dt><?= e(t('sie.opening_balances')) ?></dt><dd><?= (int) $a['ib']['count'] ?> <?= e(t('sie.accounts_lc')) ?><?php if ($a['ib']['count']): ?> <span class="muted small">· <?= e(t('sie.assets')) ?> <?= e(Money::format($a['ib']['assets'])) ?> kr</span><?php endif; ?></dd>
      <dt><?= e(t('sie.accounts')) ?></dt><dd><?= (int) $a['accounts']['in_file'] ?> <span class="muted small">· <?= e(t('sie.new_accounts', ['count' => $a['accounts']['new']])) ?></span></dd>
      <dt><?= e(t('sie.result')) ?></dt><dd class="mono strong"><?= e(Money::format($a['result'])) ?> kr</dd>
      <dt><?= e(t('sie.ub_check')) ?></dt><dd><?php if (!$a['ub']['checked']): ?><span class="muted">—</span><?php elseif (!$a['ub']['mismatch']): ?><span class="badge badge-ok">✓ <?= e(t('sie.ub_ok', ['count' => $a['ub']['checked']])) ?></span><?php else: ?><span class="badge badge-warn"><?= e(t('sie.ub_bad', ['count' => count($a['ub']['mismatch'])])) ?></span><?php endif; ?></dd>
    </dl>
  </section>
</div>

<?php if ($v['skipped']): ?>
<section class="card">
  <h2><?= e(t('sie.skipped_title')) ?></h2>
  <p class="muted small"><?= e(t('sie.skipped_sub')) ?></p>
  <table class="table table-compact"><tbody>
  <?php foreach ($v['skipped'] as $s): ?><tr><td class="mono"><?= e($s['label']) ?></td><td class="nowrap"><?= e($s['date']) ?></td><td><?= e($s['description']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>

<div class="sie-actions card">
  <form method="post" action="<?= e(url('sie/cancel')) ?>"><?= csrf_field() ?><button class="btn btn-ghost"><?= e(t('sie.cancel')) ?></button></form>
  <?php if ($ok): ?>
  <form method="post" action="<?= e(url('sie/import')) ?>" data-busy><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
    <button class="btn btn-primary btn-lg">✓ <?= e(t('sie.confirm_btn', ['count' => $v['import']])) ?></button></form>
  <?php endif; ?>
</div>
