<?php $title = t('admin.nav_companies'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.nav_companies')) ?></h1><p class="muted"><?= e(t('admin.companies_sub')) ?></p></div>
  <div class="actions">
    <a class="btn btn-ghost" href="<?= e(url('companies/new')) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a>
  </div>
</div>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.companies')) ?> <span class="muted small">(<?= count($tenants) ?>)</span></h2><div class="admin-tools"><form method="get" action="<?= e(url('admin/companies')) ?>" class="admin-filter">
      <select name="client" onchange="this.form.submit()" aria-label="<?= e(t('client.client')) ?>">
        <option value="0"><?= e(t('admin.all_clients')) ?></option>
        <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === $clientId ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select>
    </form><div class="admin-search"><input type="search" data-table-filter="#companies-table" placeholder="<?= e(t('admin.search')) ?>" aria-label="<?= e(t('admin.search')) ?>"></div></div></div>
  <?php if (!$tenants): ?><p class="muted"><?= e(t('admin.no_companies')) ?></p><?php else: ?>
  <table class="table table-hover" id="companies-table">
    <thead><tr><th><?= e(t('company.name')) ?></th><th><?= e(t('client.client')) ?></th><th><?= e(t('company.org_nr')) ?></th><th class="right"><?= e(t('admin.members')) ?></th><th class="right"><?= e(t('admin.vouchers')) ?></th><th class="right"><?= e(t('admin.drafts')) ?></th><th><?= e(t('admin.last_activity')) ?></th><th><?= e(t('admin.modules')) ?></th><th><?= e(t('admin.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tenants as $tn): ?>
      <tr>
        <td class="strong"><?= e($tn['name']) ?><?php if (!empty($tn['is_test'])): ?> <span class="badge badge-test">TEST</span><?php endif; ?></td>
        <td class="small"><?= $tn['client_id'] ? '<a class="link" href="' . e(url('clients/' . $tn['client_id'])) . '">' . e($tn['client_name']) . '</a>' : '<span class="muted">—</span>' ?></td>
        <td class="mono"><?= e($tn['org_nr']) ?></td>
        <td class="right"><?= (int) $tn['members'] ?></td>
        <td class="right"><?= (int) $tn['vouchers'] ?></td>
        <td class="right"><?= (int) $tn['drafts'] ?: '<span class="muted">0</span>' ?></td>
        <td class="muted"><?= e($tn['last_activity'] ?? '—') ?></td>
        <td class="nowrap"><div class="mod-toggles">
          <?php foreach (App\Core\Tenant::MODULES as $m): $on = (int) ($tn['module_' . $m] ?? 1) === 1; $mName = t('module.' . $m); ?>
            <form method="post" action="<?= e(url('admin/tenants/' . $tn['id'] . '/modules')) ?>"<?= $on ? ' data-confirm="' . e(t('module.confirm_off', ['module' => $mName])) . '"' : '' ?>>
              <?= csrf_field() ?><input type="hidden" name="module" value="<?= e($m) ?>"><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>"><input type="hidden" name="client" value="<?= (int) $clientId ?>">
              <button class="mod-toggle<?= $on ? ' on' : '' ?>" role="switch" aria-checked="<?= $on ? 'true' : 'false' ?>" title="<?= e(t($on ? 'module.turn_off' : 'module.turn_on', ['module' => $mName])) ?>"><span class="mod-switch"></span><?= e($mName) ?></button>
            </form>
          <?php endforeach; ?>
        </div></td>
        <td><span class="badge <?= $tn['status'] === 'active' ? 'badge-ok' : 'badge-danger' ?>"><?= e(t('admin.' . $tn['status'])) ?></span></td>
        <td class="right nowrap">
          <form method="post" action="<?= e(url('admin/tenants/' . $tn['id'] . '/enter')) ?>" style="display:inline"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= e(t('admin.enter')) ?></button></form>
          <form method="post" action="<?= e(url('admin/tenants/' . $tn['id'] . '/status')) ?>" style="display:inline" data-confirm="<?= e(t('admin.confirm_status')) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="<?= $tn['status'] === 'active' ? 'suspended' : 'active' ?>"><button class="btn btn-ghost btn-sm <?= $tn['status'] === 'active' ? 'btn-danger-text' : '' ?>"><?= e(t($tn['status'] === 'active' ? 'admin.suspend' : 'admin.activate')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
