<?php $title = t('admin.nav_system'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.nav_system')) ?></h1><p class="muted"><?= e(t('admin.system_sub')) ?></p></div>
</div>
<div class="grid-2">
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.health')) ?></h2></div>
  <dl class="sys-list">
    <div><dt><?= e(t('admin.database')) ?></dt><dd>
      <?php if ($pending): ?>
        <span class="badge badge-danger"><?= e(t('admin.needs_update')) ?></span> <span class="small muted"><?= e(implode(', ', $pending)) ?></span>
        <form method="post" action="<?= e(url('admin/migrate')) ?>" class="sys-action"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><?= e(t('admin.migrate')) ?></button></form>
      <?php else: ?><span class="badge badge-ok"><?= e(t('admin.up_to_date')) ?></span><?php endif; ?>
    </dd></div>
    <div><dt>PHP</dt><dd class="mono"><?= e($php) ?></dd></div>
    <div><dt>MySQL / MariaDB</dt><dd class="mono"><?= e(explode('-', $db)[0]) ?></dd></div>
    <div><dt>Auth0</dt><dd><span class="badge <?= $auth0 ? 'badge-ok' : 'badge-danger' ?>"><?= e(t($auth0 ? 'admin.on' : 'admin.off')) ?></span></dd></div>
    <div><dt><?= e(t('admin.self_signup')) ?></dt><dd><span class="badge <?= $selfSignup ? 'badge-violet' : 'badge-ok' ?>"><?= e(t($selfSignup ? 'admin.signup_open' : 'admin.signup_invite')) ?></span></dd></div>
    <div><dt><?= e(t('admin.storage')) ?></dt><dd><?= e((string) $stats['attachments_mb']) ?> MB</dd></div>
  </dl>
</section>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.ai_usage')) ?></h2><span class="badge <?= $aiEnabled ? 'badge-ok' : 'badge-danger' ?>"><?= e(t($aiEnabled ? 'admin.on' : 'admin.off')) ?></span></div>
  <p class="muted small"><?= e(t('admin.ai_limit', ['limit' => $aiLimit > 0 ? '$' . number_format($aiLimit, 0) : '∞'])) ?></p>
  <?php require __DIR__ . '/_ai_table.php'; ?>
</section>
</div>
