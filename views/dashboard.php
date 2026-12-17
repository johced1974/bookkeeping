<?php
$title = t('nav.dashboard');
$rev = 0; $exp = 0;
foreach ($income['groups'] as $g) {
    if (in_array($g['key'], ['net_sales', 'other_operating_income'], true)) { $rev += $g['sum']; }
}
$exp = $rev - $income['result'];
$maxBar = 1;
foreach ($monthly as $m) { $maxBar = max($maxBar, abs((int) $m['revenue']), abs((int) $m['expenses'])); }
?>
<div class="page-head">
  <div>
    <h1><?= e(t('dashboard.hello', ['name' => explode(' ', (string) (App\Core\Auth::user()['name'] ?? ''))[0]])) ?></h1>
    <p class="muted"><?= e(t('dashboard.subtitle', ['company' => $tenant['name'], 'from' => $year['start_date'], 'to' => $year['end_date']])) ?></p>
  </div>
</div>

<?php if (!empty($deadlines)): ?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<?php foreach ($deadlines as $d): ?>
<div class="sinv-alert deadline-alert<?= $d['days_left'] < 0 ? ' late' : '' ?>">
  <span class="sinv-alert-ico"><?= $d['days_left'] < 0 ? '⚠' : '📅' ?></span>
  <span class="sinv-alert-text">
    <strong><?= e($d['label']) ?></strong>
    <span><?= e($d['days_left'] < 0 ? t('rem.late_since', ['date' => $d['due'], 'n' => -$d['days_left']]) : ($d['days_left'] === 0 ? t('rem.due_today', ['date' => $d['due']]) : t('rem.due_in', ['date' => $d['due'], 'n' => $d['days_left']]))) ?></span>
  </span>
  <?php if ($d['url'] !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= e(url($d['url'])) ?>"><?= e(t('rem.open')) ?></a><?php endif; ?>
  <?php if (App\Core\Tenant::canWrite()): ?>
  <form method="post" action="<?= e(url('deadlines/done')) ?>" data-confirm="<?= e(t('rem.confirm_done')) ?>"><?= csrf_field() ?><input type="hidden" name="ref" value="<?= e($d['ref']) ?>"><button class="btn btn-ghost btn-sm"><?= e(t('rem.done')) ?></button></form>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php if (!empty($sinv['overdue']) || !empty($sinv['due_soon'])): ?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<a class="sinv-alert<?= $sinv['overdue'] ? ' late' : '' ?>" href="<?= e(url('supplier-invoices', ['status' => $sinv['overdue'] ? 'overdue' : 'due_soon'])) ?>">
  <span class="sinv-alert-ico"><?= $sinv['overdue'] ? '⚠' : '⏰' ?></span>
  <span class="sinv-alert-text">
    <?php if ($sinv['overdue']): ?><strong><?= e($sinv['overdue'] === 1 ? t('dashboard.sinv_overdue_one', ['amount' => money($sinv['overdue_ore'])]) : t('dashboard.sinv_overdue', ['n' => $sinv['overdue'], 'amount' => money($sinv['overdue_ore'])])) ?></strong><?php endif; ?>
    <?php if ($sinv['due_soon']): ?><span><?= e(t('dashboard.sinv_due_soon', ['n' => $sinv['due_soon'], 'amount' => money($sinv['due_soon_ore'])])) ?></span><?php endif; ?>
  </span>
  <span class="sinv-alert-go"><?= e(t('dashboard.sinv_show')) ?> →</span>
</a>
<?php endif; ?>

<?php if (!empty($unmatched)): ?>
<link rel="stylesheet" href="<?= e(asset('supplier.css')) ?>">
<a class="sinv-alert" href="<?= e(url('unmatched')) ?>">
  <span class="sinv-alert-ico">🔗</span>
  <span class="sinv-alert-text"><strong><?= e(t('dashboard.unmatched', ['n' => $unmatched])) ?></strong></span>
  <span class="sinv-alert-go"><?= e(t('dashboard.unmatched_show')) ?> →</span>
</a>
<?php endif; ?>

<div class="kpis">
  <div class="kpi kpi-blue">
    <div class="kpi-label"><?= e(t('dashboard.revenue')) ?></div>
    <div class="kpi-value"><?= e(money($rev)) ?> <small>kr</small></div>
    <div class="kpi-sub"><?= e(t('dashboard.this_year')) ?></div>
  </div>
  <div class="kpi kpi-violet">
    <div class="kpi-label"><?= e(t('dashboard.result')) ?></div>
    <div class="kpi-value <?= $income['result'] < 0 ? 'neg' : '' ?>"><?= e(money($income['result'])) ?> <small>kr</small></div>
    <div class="kpi-sub"><?= e(t('dashboard.expenses')) ?>: <?= e(money($exp)) ?> kr</div>
  </div>
  <div class="kpi kpi-teal">
    <div class="kpi-label"><?= e(t('dashboard.cash')) ?></div>
    <div class="kpi-value"><?= e(money($cash)) ?> <small>kr</small></div>
    <div class="kpi-sub"><?= e(t('dashboard.cash_sub')) ?></div>
  </div>
  <div class="kpi kpi-amber">
    <div class="kpi-label"><?= e(t('dashboard.vat_period')) ?></div>
    <div class="kpi-value"><?= $vat ? e(money($vat['boxes']['49'] * 100)) : '—' ?> <small>kr</small></div>
    <div class="kpi-sub"><?= $currentVat ? e($currentVat[0] . ' – ' . $currentVat[1]) : '' ?> · <?= e($vat && $vat['boxes']['49'] < 0 ? t('vat.to_receive') : t('vat.to_pay')) ?></div>
  </div>
</div>

<div class="grid-2">
  <section class="card">
    <div class="card-head"><h2><?= e(t('dashboard.monthly')) ?></h2>
      <div class="legend"><span class="dot dot-blue"></span><?= e(t('dashboard.revenue')) ?> <span class="dot dot-violet"></span><?= e(t('dashboard.expenses')) ?></div></div>
    <?php if (!$monthly): ?>
      <div class="empty"><div class="empty-ico">📈</div><p><?= e(t('dashboard.no_data')) ?></p><a class="btn btn-primary" href="<?= e(url('vouchers/new')) ?>"><?= e(t('vouchers.new')) ?></a></div>
    <?php else: ?>
      <div class="bars">
        <?php foreach ($monthly as $m): ?>
          <div class="bar-group" title="<?= e($m['ym']) ?>: <?= e(money((int) $m['revenue'])) ?> / <?= e(money((int) $m['expenses'])) ?>">
            <div class="bar-pair">
              <div class="bar bar-blue" style="height: <?= max(2, round(max(0, (int) $m['revenue']) / $maxBar * 100)) ?>%"></div>
              <div class="bar bar-violet" style="height: <?= max(2, round(max(0, (int) $m['expenses']) / $maxBar * 100)) ?>%"></div>
            </div>
            <div class="bar-label"><?= e(substr($m['ym'], 5)) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-head"><h2><?= e(t('dashboard.recent')) ?></h2><a class="link" href="<?= e(url('vouchers')) ?>"><?= e(t('common.show_all')) ?> →</a></div>
    <?php if ($drafts): ?>
      <div class="sub-head"><?= e(t('vouchers.drafts')) ?></div>
      <ul class="list">
        <?php foreach ($drafts as $d): ?>
          <li><a href="<?= e(url('vouchers/' . $d['id'])) ?>"><span class="badge badge-draft"><?= e(t('vouchers.status_draft')) ?></span><span class="list-main"><?= e($d['description'] ?: t('vouchers.untitled')) ?></span><span class="muted"><?= e($d['voucher_date']) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($recent): ?>
      <div class="sub-head"><?= e(t('vouchers.posted')) ?></div>
      <ul class="list">
        <?php foreach ($recent as $v): ?>
          <li><a href="<?= e(url('vouchers/' . $v['id'])) ?>"><span class="vnum"><?= e($v['series'] . $v['number']) ?></span><span class="list-main"><?= e($v['description']) ?></span><span class="muted"><?= e($v['voucher_date']) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php elseif (!$drafts): ?>
      <div class="empty"><p class="muted"><?= e(t('vouchers.none')) ?></p></div>
    <?php endif; ?>
  </section>
</div>

<div class="quick">
  <a class="quick-card" href="<?= e(url('reports/vat')) ?>"><i class="ico ico-pct"></i><div><strong><?= e(t('nav.vat')) ?></strong><span><?= e(t('dashboard.quick_vat')) ?></span></div></a>
  <a class="quick-card" href="<?= e(url('reports/trial-balance')) ?>"><i class="ico ico-chart"></i><div><strong><?= e(t('report.trial_balance')) ?></strong><span><?= e(t('dashboard.quick_tb')) ?></span></div></a>
  <a class="quick-card" href="<?= e(url('sie')) ?>"><i class="ico ico-swap"></i><div><strong><?= e(t('nav.sie')) ?></strong><span><?= e(t('dashboard.quick_sie')) ?></span></div></a>
  <a class="quick-card" href="<?= e(url('years')) ?>"><i class="ico ico-cal"></i><div><strong><?= e(t('nav.years')) ?></strong><span><?= e(t('dashboard.quick_years', ['count' => (int) ($counts['posted'] ?? 0)])) ?></span></div></a>
</div>
