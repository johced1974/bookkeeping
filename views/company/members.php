<?php $title = t('nav.members'); $owner = App\Core\Tenant::isOwner(); ?>
<div class="page-head"><div><h1><?= e(t('nav.members')) ?></h1><p class="muted"><?= e(t('members.sub')) ?></p></div></div>
<div class="grid-2 grid-2-wide">
<section class="card">
  <table class="table">
    <thead><tr><th><?= e(t('common.name')) ?></th><th><?= e(t('common.email')) ?></th><th><?= e(t('members.role')) ?></th><th><?= e(t('members.last_login')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($members as $m): ?>
      <tr>
        <td><?= $m['user_id'] ? e($m['name']) : '<span class="badge badge-draft">' . e(t('members.pending')) . '</span>' ?></td>
        <td><?= e($m['email'] ?? $m['invited_email']) ?></td>
        <td>
          <?php if ($owner): ?>
          <form method="post" action="<?= e(url('company/members/' . $m['id'] . '/role')) ?>"><?= csrf_field() ?>
            <select name="role" onchange="this.form.submit()" class="select-sm"><?php foreach (App\Core\Tenant::ROLES as $role): ?><option value="<?= $role ?>" <?= $m['role'] === $role ? 'selected' : '' ?>><?= e(t('role.' . $role)) ?></option><?php endforeach; ?></select>
          </form>
          <?php else: ?><?= e(t('role.' . $m['role'])) ?><?php endif; ?>
        </td>
        <td class="muted"><?= e($m['last_login_at'] ?? '—') ?></td>
        <td class="right"><?php if ($owner): ?><form method="post" action="<?= e(url('company/members/' . $m['id'] . '/remove')) ?>" data-confirm="<?= e(t('members.confirm_remove')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('common.remove')) ?></button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php if ($owner): ?>
<section class="card">
  <h2><?= e(t('members.invite')) ?></h2>
  <p class="muted"><?= e(t('members.invite_sub')) ?></p>
  <form method="post" action="<?= e(url('company/members')) ?>" class="stack">
    <?= csrf_field() ?>
    <label class="field"><span><?= e(t('common.email')) ?></span><input type="email" name="email" required></label>
    <label class="field"><span><?= e(t('members.role')) ?></span><select name="role"><?php foreach (App\Core\Tenant::ROLES as $role): ?><option value="<?= $role ?>" <?= $role === 'bookkeeper' ? 'selected' : '' ?>><?= e(t('role.' . $role)) ?> — <?= e(t('role.' . $role . '_desc')) ?></option><?php endforeach; ?></select></label>
    <button class="btn btn-primary"><?= e(t('members.send_invite')) ?></button>
  </form>
</section>
<?php endif; ?>
</div>
