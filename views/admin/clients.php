<?php $title = t('admin.nav_clients'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.nav_clients')) ?></h1><p class="muted"><?= e(t('admin.clients_sub')) ?></p></div>
  <div class="actions">
    <a class="btn btn-ghost" href="<?= e(url('companies/new')) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a>
  <button class="btn btn-primary" data-open="#client-dialog"><i class="ico ico-plus"></i><?= e(t('client.new')) ?></button>
  </div>
</div>
<section class="card">
  <div class="card-head"><h2><?= e(t('client.clients')) ?> <span class="muted small">(<?= count($clients) ?>)</span></h2><div class="admin-search"><input type="search" data-table-filter="#clients-table" placeholder="<?= e(t('admin.search')) ?>" aria-label="<?= e(t('admin.search')) ?>"></div></div>
  <?php if (!$clients): ?><p class="muted"><?= e(t('client.none_admin')) ?></p><?php else: ?>
  <table class="table table-hover" id="clients-table">
    <thead><tr><th><?= e(t('client.name')) ?></th><th><?= e(t('client.admins')) ?></th><th class="right"><?= e(t('admin.companies')) ?></th><th><?= e(t('admin.last_activity')) ?></th><th><?= e(t('admin.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($clients as $c): ?>
      <tr>
        <td class="strong"><a class="link" href="<?= e(url('clients/' . $c['id'])) ?>"><?= e($c['name']) ?></a><?php if ($c['contact_email']): ?><div class="muted small"><?= e($c['contact_email']) ?></div><?php endif; ?></td>
        <td class="small"><?= e($c['admins'] ?? '—') ?></td>
        <td class="right"><a class="link" href="<?= e(url('admin/companies', ['client' => $c['id']])) ?>"><?= (int) $c['companies'] ?></a></td>
        <td class="muted small"><?= e($c['last_activity'] ?? '—') ?></td>
        <td><span class="badge <?= $c['status'] === 'active' ? 'badge-ok' : 'badge-danger' ?>"><?= e(t('admin.' . $c['status'])) ?></span></td>
        <td class="right nowrap">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('companies/new', ['client' => $c['id']])) ?>"><?= e(t('company.new')) ?></a>
          <form method="post" action="<?= e(url('admin/clients/' . $c['id'] . '/status')) ?>" style="display:inline" data-confirm="<?= e(t('client.confirm_status')) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="<?= $c['status'] === 'active' ? 'suspended' : 'active' ?>"><button class="btn btn-ghost btn-sm <?= $c['status'] === 'active' ? 'btn-danger-text' : '' ?>"><?= e(t($c['status'] === 'active' ? 'admin.suspend' : 'admin.activate')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/_client_dialog.php'; ?>
