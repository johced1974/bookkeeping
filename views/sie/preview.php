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

<details class="card sie-details"<?= $a['errors'] ? ' open' : '' ?>>
  <summary><span><?= e(t('sie.details')) ?></span><small class="muted"><?= e(t('sie.details_sub')) ?></small></summary>

  <?php if ($a['errors']): ?>
  <h3 class="sie-h err">⛔ <?= e(t('sie.d_errors')) ?> <span class="badge badge-danger"><?= count($a['errors']) ?></span></h3>
  <ul class="sie-list"><?php foreach ($a['errors'] as $m): ?><li><?= e($tr($m)) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>

  <h3 class="sie-h"><?= e(t('sie.d_skipped')) ?> <span class="badge"><?= count($v['skipped']) ?></span></h3>
  <?php if ($v['skipped']): ?>
  <p class="muted small"><?= e(t('sie.skipped_sub')) ?></p>
  <table class="table table-compact"><thead><tr><th><?= e(t('vouchers.number')) ?></th><th><?= e(t('common.date')) ?></th><th><?= e(t('common.description')) ?></th></tr></thead><tbody>
  <?php foreach ($v['skipped'] as $s): ?><tr><td class="mono"><?= e($s['label']) ?></td><td class="nowrap"><?= e($s['date']) ?></td><td><?= e($s['description']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="muted small"><?= e(t('sie.d_none')) ?></p><?php endif; ?>

  <h3 class="sie-h"><?= e(t('sie.d_zero_rows')) ?> <span class="badge"><?= count($v['dropped_rows']) ?></span></h3>
  <?php if ($v['dropped_rows']): ?>
  <p class="muted small"><?= e(t('sie.d_zero_rows_sub')) ?></p>
  <table class="table table-compact"><thead><tr><th><?= e(t('vouchers.number')) ?></th><th><?= e(t('common.date')) ?></th><th><?= e(t('vouchers.account')) ?></th><th><?= e(t('common.description')) ?></th></tr></thead><tbody>
  <?php foreach ($v['dropped_rows'] as $d): ?><tr><td class="mono"><?= e($d['label']) ?></td><td class="nowrap"><?= e($d['date']) ?></td><td><span class="mono"><?= (int) $d['account'] ?></span> <span class="muted small"><?= e($d['name']) ?></span></td><td><?= e($d['description']) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="muted small"><?= e(t('sie.d_none')) ?></p><?php endif; ?>

  <?php if ($a['ub']['mismatch']): ?>
  <h3 class="sie-h"><?= e(t('sie.ub_check')) ?></h3>
  <p class="small"><?= e(t('sie.w_ub_mismatch', ['list' => implode(', ', $a['ub']['mismatch'])])) ?></p>
  <?php endif; ?>

  <h3 class="sie-h"><?= e(t('sie.d_vouchers')) ?> <span class="badge"><?= (int) $v['import'] ?></span></h3>
  <?php $bySeries = []; foreach ($a['_plan'] as $p) { $bySeries[$p['series']][] = $p; } ksort($bySeries); ?>
  <?php foreach ($bySeries as $code => $list): ?>
  <details class="sie-sub">
    <summary><span class="badge"><?= e($code) ?></span> <?= e(t('sie.d_series', ['count' => count($list)])) ?></summary>
    <table class="table table-compact"><thead><tr><th><?= e(t('vouchers.number')) ?></th><th><?= e(t('common.date')) ?></th><th><?= e(t('common.description')) ?></th><th class="right"><?= e(t('common.amount')) ?></th><th class="right"><?= e(t('sie.d_rows')) ?></th></tr></thead><tbody>
    <?php foreach ($list as $p): $amt = array_sum(array_filter(array_column($p['rows'], 'amount'), fn ($x) => $x > 0)); ?>
      <tr><td class="mono"><?= e($code . ($p['number'] ?? '')) ?></td><td class="nowrap"><?= e($p['date']) ?></td><td><?= e($p['description']) ?></td><td class="right mono"><?= e(Money::format($amt)) ?></td><td class="right muted"><?= count($p['rows']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
  </details>
  <?php endforeach; ?>

  <h3 class="sie-h"><?= e(t('sie.opening_balances')) ?> <span class="badge"><?= count($a['_ib']) ?></span></h3>
  <?php if ($a['_ib']): ?>
  <details class="sie-sub"><summary><?= e(t('sie.d_show')) ?></summary>
    <table class="table table-compact"><tbody>
    <?php foreach ($a['_ib'] as $acc => $amt): ?><tr><td class="mono"><?= (int) $acc ?></td><td><?= e($a['_sie']['accounts'][$acc] ?? '') ?></td><td class="right mono"><?= e(Money::format($amt)) ?></td></tr><?php endforeach; ?>
    <tr class="strong"><td></td><td><?= e(t('sie.d_sum')) ?></td><td class="right mono"><?= e(Money::format(array_sum($a['_ib']))) ?></td></tr>
    </tbody></table>
  </details>
  <?php else: ?><p class="muted small"><?= e(t('sie.d_none')) ?></p><?php endif; ?>

  <h3 class="sie-h"><?= e(t('sie.d_new_accounts')) ?> <span class="badge"><?= count($a['accounts']['new_list']) ?></span></h3>
  <?php if ($a['accounts']['new_list']): ?>
  <details class="sie-sub"><summary><?= e(t('sie.d_show')) ?></summary>
    <table class="table table-compact"><tbody>
    <?php foreach ($a['accounts']['new_list'] as $num => $name): ?><tr><td class="mono"><?= (int) $num ?></td><td><?= e($name) ?></td></tr><?php endforeach; ?>
    </tbody></table>
  </details>
  <?php else: ?><p class="muted small"><?= e(t('sie.d_none')) ?></p><?php endif; ?>
</details>

<div class="sie-actions card">
  <form method="post" action="<?= e(url('sie/cancel')) ?>"><?= csrf_field() ?><button class="btn btn-ghost"><?= e(t('sie.cancel')) ?></button></form>
  <?php if ($ok): ?>
  <form method="post" action="<?= e(url('sie/import')) ?>" data-busy><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
    <button class="btn btn-primary btn-lg">✓ <?= e(t('sie.confirm_btn', ['count' => $v['import']])) ?></button></form>
  <?php endif; ?>
</div>
