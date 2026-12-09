<?php $title = t('nav.admin'); ?>
<div class="page-head">
  <div><h1>👑 <?= e(t('admin.title')) ?></h1><p class="muted"><?= e(t('admin.sub')) ?></p></div>
  <button class="btn btn-primary" data-open="#tenant-dialog"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></button>
</div>
<?php if ($pending): ?>
  <div class="flash flash-warn"><?= e(t('admin.pending_migrations', ['list' => implode(', ', $pending)])) ?>
    <form method="post" action="<?= e(url('admin/migrate')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-sm btn-primary"><?= e(t('admin.migrate')) ?></button></form></div>
<?php endif; ?>
<?php if (!$auth0): ?><div class="flash flash-warn"><?= e(t('admin.auth0_missing')) ?></div><?php endif; ?>
<div class="kpis">
  <div class="kpi kpi-blue"><div class="kpi-label"><?= e(t('admin.companies')) ?></div><div class="kpi-value"><?= $stats['tenants'] ?></div><div class="kpi-sub"><?= $stats['active_tenants'] ?> <?= e(t('admin.active')) ?></div></div>
  <div class="kpi kpi-violet"><div class="kpi-label"><?= e(t('admin.users')) ?></div><div class="kpi-value"><?= $stats['users'] ?></div><div class="kpi-sub"><?= $stats['logins_7d'] ?> <?= e(t('admin.logins_7d')) ?></div></div>
  <div class="kpi kpi-teal"><div class="kpi-label"><?= e(t('admin.vouchers')) ?></div><div class="kpi-value"><?= $stats['vouchers'] ?></div><div class="kpi-sub"><?= $stats['vouchers_30d'] ?> <?= e(t('admin.last_30d')) ?></div></div>
  <div class="kpi kpi-amber"><div class="kpi-label"><?= e(t('admin.storage')) ?></div><div class="kpi-value"><?= e((string) $stats['attachments_mb']) ?> <small>MB</small></div><div class="kpi-sub">PHP <?= e($php) ?> · <?= e(explode('-', $db)[0]) ?></div></div>
</div>

<section class="card">
  <div class="card-head"><h2><?= e(t('admin.companies')) ?></h2></div>
  <table class="table table-hover">
    <thead><tr><th><?= e(t('company.name')) ?></th><th><?= e(t('company.org_nr')) ?></th><th class="right"><?= e(t('admin.members')) ?></th><th class="right"><?= e(t('admin.vouchers')) ?></th><th><?= e(t('admin.last_activity')) ?></th><th><?= e(t('admin.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tenants as $tn): ?>
      <tr>
        <td class="strong"><?= e($tn['name']) ?></td>
        <td class="mono"><?= e($tn['org_nr']) ?></td>
        <td class="right"><?= (int) $tn['members'] ?></td>
        <td class="right"><?= (int) $tn['vouchers'] ?></td>
        <td class="muted"><?= e($tn['last_activity'] ?? '—') ?></td>
        <td><span class="badge <?= $tn['status'] === 'active' ? 'badge-ok' : 'badge-danger' ?>"><?= e(t('admin.' . $tn['status'])) ?></span></td>
        <td class="right nowrap">
          <form method="post" action="<?= e(url('admin/tenants/' . $tn['id'] . '/enter')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= e(t('admin.enter')) ?></button></form>
          <form method="post" action="<?= e(url('admin/tenants/' . $tn['id'] . '/status')) ?>" style="display:inline" data-confirm="<?= e(t('admin.confirm_status')) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="<?= $tn['status'] === 'active' ? 'suspended' : 'active' ?>"><button class="btn btn-ghost btn-sm <?= $tn['status'] === 'active' ? 'btn-danger-text' : '' ?>"><?= e(t($tn['status'] === 'active' ? 'admin.suspend' : 'admin.activate')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<div class="grid-2">
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.users')) ?></h2></div>
  <table class="table table-compact">
    <thead><tr><th><?= e(t('common.name')) ?></th><th><?= e(t('common.email')) ?></th><th class="right"><?= e(t('admin.companies')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['is_active'] ? '' : 'inactive' ?>">
        <td><?= e($u['name']) ?> <?= $u['is_super_admin'] ? '<span class="badge badge-violet">' . e(t('admin.super')) . '</span>' : '' ?></td>
        <td class="small"><?= e($u['email']) ?><div class="muted small"><?= e(t('members.last_login')) ?>: <?= e($u['last_login_at'] ?? '—') ?></div></td>
        <td class="right"><?= (int) $u['companies'] ?></td>
        <td class="right nowrap">
          <?php if ((int) $u['id'] !== App\Core\Auth::id()): ?>
          <form method="post" action="<?= e(url('admin/users/' . $u['id'] . '/toggle-admin')) ?>" style="display:inline" data-confirm="<?= e(t('admin.confirm_admin')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= e(t($u['is_super_admin'] ? 'admin.revoke_super' : 'admin.make_super')) ?></button></form>
          <form method="post" action="<?= e(url('admin/users/' . $u['id'] . '/toggle-active')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-ghost btn-sm <?= $u['is_active'] ? 'btn-danger-text' : '' ?>"><?= e(t($u['is_active'] ? 'admin.disable' : 'admin.enable')) ?></button></form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.activity')) ?></h2></div>
  <ul class="timeline">
    <?php foreach ($audit as $l): ?>
      <li><span class="tl-dot"></span><div><strong><?= e(t('audit.action.' . $l['action'])) ?></strong> <span class="badge small"><?= e($l['entity']) ?></span><small class="muted"><?= e(substr($l['created_at'], 0, 16)) ?> · <?= e($l['user_name'] ?? '—') ?><?= $l['tenant_name'] ? ' · ' . e($l['tenant_name']) : '' ?></small></div></li>
    <?php endforeach; ?>
  </ul>
</section>
</div>

<dialog id="tenant-dialog" class="dialog">
  <form method="post" action="<?= e(url('admin/tenants')) ?>" class="stack">
    <?= csrf_field() ?>
    <h2><?= e(t('company.new')) ?></h2>
    <label class="field"><span><?= e(t('company.name')) ?></span><input name="name" required></label>
    <label class="field"><span><?= e(t('company.org_nr')) ?></span><input name="org_nr" required placeholder="556677-8899"></label>
    <label class="field"><span><?= e(t('admin.owner_email')) ?></span><input type="email" name="owner_email" placeholder="<?= e(t('admin.owner_email_ph')) ?>"></label>
    <input type="hidden" name="vat_registered" value="1"><input type="hidden" name="f_skatt" value="1">
    <label class="field"><span><?= e(t('company.vat_period')) ?></span><select name="vat_period"><?php foreach (['month', 'quarter', 'year'] as $p): ?><option value="<?= $p ?>" <?= $p === 'quarter' ? 'selected' : '' ?>><?= e(t('vat.period_' . $p)) ?></option><?php endforeach; ?></select></label>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('company.create')) ?></button></div>
  </form>
</dialog>
