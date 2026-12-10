<?php $title = t('nav.admin'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.title')) ?></h1><p class="muted"><?= e(t('admin.sub')) ?></p></div>
  <div class="actions">
    <a class="btn btn-ghost" href="<?= e(url('companies/new')) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a>
    <button class="btn btn-primary" data-open="#client-dialog"><i class="ico ico-plus"></i><?= e(t('client.new')) ?></button>
  </div>
</div>
<?php if ($pending): ?>
  <div class="flash flash-warn"><?= e(t('admin.pending_migrations', ['list' => implode(', ', $pending)])) ?>
    <form method="post" action="<?= e(url('admin/migrate')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><?= e(t('admin.migrate')) ?></button></form></div>
<?php endif; ?>
<?php if (!$auth0): ?><div class="flash flash-warn"><?= e(t('admin.auth0_missing')) ?></div><?php endif; ?>
<div class="kpis">
  <a class="kpi kpi-blue" href="<?= e(url('admin/clients')) ?>"><div class="kpi-label"><?= e(t('client.clients')) ?></div><div class="kpi-value"><?= $stats['clients'] ?></div><div class="kpi-sub"><?= $stats['active_clients'] ?> <?= e(t('admin.active')) ?></div></a>
  <a class="kpi kpi-violet" href="<?= e(url('admin/companies')) ?>"><div class="kpi-label"><?= e(t('admin.companies')) ?></div><div class="kpi-value"><?= $stats['tenants'] ?></div><div class="kpi-sub"><?= $stats['active_tenants'] ?> <?= e(t('admin.active')) ?> · <?= $stats['test_tenants'] ?> test</div></a>
  <a class="kpi kpi-teal" href="<?= e(url('admin/users')) ?>"><div class="kpi-label"><?= e(t('admin.users')) ?></div><div class="kpi-value"><?= $stats['users'] ?></div><div class="kpi-sub"><?= $stats['logins_7d'] ?> <?= e(t('admin.logins_7d')) ?></div></a>
  <a class="kpi kpi-amber" href="<?= e(url('admin/activity')) ?>"><div class="kpi-label"><?= e(t('admin.vouchers')) ?></div><div class="kpi-value"><?= $stats['vouchers'] ?></div><div class="kpi-sub"><?= $stats['vouchers_30d'] ?> <?= e(t('admin.last_30d')) ?></div></a>
</div>

<div class="grid-2">
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.attention')) ?></h2><?php if ($attention): ?><span class="pill-count"><?= count($attention) ?></span><?php endif; ?></div>
  <?php if (!$attention): ?>
    <div class="all-good"><span>✓</span><?= e(t('admin.all_good')) ?></div>
  <?php else: ?>
  <ul class="attention">
    <?php foreach ($attention as $a): ?>
      <li><a href="<?= e($a['url']) ?>"><span class="att-dot att-<?= e($a['type']) ?>"></span><span><strong><?= e(t('admin.att.' . $a['type'])) ?></strong><small><?= e($a['name']) ?></small></span><i class="ico ico-chevron att-go"></i></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.ai_usage')) ?></h2><a class="link small" href="<?= e(url('admin/system')) ?>"><?= e(t('admin.see_all')) ?> →</a></div>
  <?php require __DIR__ . '/_ai_table.php'; ?>
</section>
</div>

<section class="card">
  <div class="card-head"><h2><?= e(t('admin.activity')) ?></h2><a class="link small" href="<?= e(url('admin/activity')) ?>"><?= e(t('admin.see_all')) ?> →</a></div>
  <?php require __DIR__ . '/_activity_list.php'; ?>
</section>

<?php require __DIR__ . '/_client_dialog.php'; ?>
