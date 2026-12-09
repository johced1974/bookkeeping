<?php $title = $client['name']; ?>
<div class="page-head">
  <div><div class="crumbs"><?= e(t('client.client')) ?></div><h1><?= e($client['name']) ?></h1><p class="muted"><?= e(t('client.sub')) ?></p></div>
  <a class="btn btn-primary" href="<?= e(url('companies/new', ['client' => $client['id']])) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a>
</div>
<?php if ($client['status'] !== 'active'): ?><div class="flash flash-error"><?= e(t('client.suspended_note')) ?></div><?php endif; ?>
<div class="grid-2 grid-2-wide">
  <section class="card">
    <h2><?= e(t('admin.companies')) ?></h2>
    <?php if (!$companies): ?><p class="muted"><?= e(t('client.no_companies')) ?></p><?php endif; ?>
    <div class="company-grid">
    <?php foreach ($companies as $c): ?>
      <form method="post" action="<?= e(url('companies/switch')) ?>" class="company-card">
        <?= csrf_field() ?><input type="hidden" name="tenant_id" value="<?= (int) $c['id'] ?>">
        <button><span class="avatar avatar-co avatar-lg"><?= e(mb_strtoupper(mb_substr($c['name'], 0, 1))) ?></span>
          <span class="company-card-body"><strong><?= e($c['name']) ?><?php if (!empty($c['is_test'])): ?> <span class="badge badge-test">TEST</span><?php endif; ?></strong><small><?= e($c['org_nr']) ?></small></span></button>
      </form>
    <?php endforeach; ?>
    </div>
  </section>
  <section class="card">
    <h2><?= e(t('client.admins')) ?></h2>
    <p class="muted small"><?= e(t('client.admins_sub')) ?></p>
    <ul class="list">
      <?php foreach ($users as $u): ?>
        <li><div style="display:flex;align-items:center;gap:10px;padding:8px">
          <span class="list-main"><?= $u['user_id'] ? e($u['name']) . ' <span class="muted small">' . e($u['email']) . '</span>' : e($u['invited_email']) . ' <span class="badge badge-draft">' . e(t('members.pending')) . '</span>' ?></span>
          <form method="post" action="<?= e(url('clients/' . $client['id'] . '/users/' . $u['id'] . '/remove')) ?>" data-confirm="<?= e(t('members.confirm_remove')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('common.remove')) ?></button></form>
        </div></li>
      <?php endforeach; ?>
    </ul>
    <form method="post" action="<?= e(url('clients/' . $client['id'] . '/invite')) ?>" class="stack">
      <?= csrf_field() ?>
      <label class="field"><span><?= e(t('client.invite_admin')) ?></span><input type="email" name="email" required></label>
      <button class="btn btn-primary"><?= e(t('members.send_invite')) ?></button>
    </form>
    <p class="muted small" style="margin-top:14px"><?= e(t('client.company_users_hint')) ?></p>
  </section>
</div>
