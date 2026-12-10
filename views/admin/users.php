<?php $title = t('admin.nav_users'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.nav_users')) ?></h1><p class="muted"><?= e(t('admin.users_sub')) ?></p></div>
  <div class="actions"></div>
</div>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.users')) ?> <span class="muted small">(<?= count($users) ?>)</span></h2><div class="admin-search"><input type="search" data-table-filter="#users-table" placeholder="<?= e(t('admin.search')) ?>" aria-label="<?= e(t('admin.search')) ?>"></div></div>
  <table class="table table-hover" id="users-table">
    <thead><tr><th><?= e(t('common.name')) ?></th><th><?= e(t('common.email')) ?></th><th><?= e(t('client.client')) ?></th><th class="right"><?= e(t('admin.companies')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['is_active'] ? '' : 'inactive' ?>">
        <td><span class="strong"><?= e($u['name']) ?></span> <?= $u['is_active'] ? '' : '<span class="badge badge-danger">' . e(t('admin.disabled')) . '</span>' ?> <?= $u['is_super_admin'] ? '<span class="badge badge-violet">' . e(t('admin.super')) . '</span>' : '' ?></td>
        <td class="small"><?= e($u['email']) ?><div class="muted small"><?= e(t('members.last_login')) ?>: <?= e($u['last_login_at'] ?? '—') ?></div></td>
        <td class="small"><?= $u['client_names'] ? e($u['client_names']) : '<span class="muted">—</span>' ?></td>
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
