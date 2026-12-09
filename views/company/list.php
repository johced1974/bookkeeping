<?php $title = t('nav.switch_company'); $groups = [];
foreach ($companies as $c) { $groups[$c['client_name'] ?? ''][] = $c; } ?>
<div class="page-head">
  <div><h1><?= e(t('company.choose')) ?></h1><p class="muted"><?= e(t('company.choose_sub')) ?></p></div>
  <div class="actions">
    <?php foreach ($clients as $cl): ?><a class="btn btn-ghost" href="<?= e(url('clients/' . $cl['id'])) ?>"><i class="ico ico-users"></i><?= e($cl['name']) ?></a><?php endforeach; ?>
    <?php if ($canCreate): ?><a class="btn btn-primary" href="<?= e(url('companies/new')) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a><?php endif; ?>
  </div>
</div>
<?php if (!$companies): ?>
  <div class="card empty"><div class="empty-ico">🏢</div><h2><?= e(t('company.none_title')) ?></h2>
    <p class="muted"><?= e(t($canCreate ? 'company.none_text' : 'company.none_no_access')) ?></p>
    <?php if ($canCreate): ?><a class="btn btn-primary" href="<?= e(url('companies/new')) ?>"><?= e(t('company.new')) ?></a><?php endif; ?>
    <?php if (App\Core\Auth::isSuperAdmin()): ?><p><a class="link" href="<?= e(url('admin')) ?>"><?= e(t('nav.admin')) ?> →</a></p><?php endif; ?>
  </div>
<?php else: foreach ($groups as $clientName => $list): ?>
  <?php if (count($groups) > 1 || $clientName !== ''): ?><div class="sub-head" style="margin:18px 0 10px"><?= e($clientName !== '' ? $clientName : t('client.no_client')) ?></div><?php endif; ?>
  <div class="company-grid">
  <?php foreach ($list as $c): ?>
    <form method="post" action="<?= e(url('companies/switch')) ?>" class="company-card<?= App\Core\Tenant::has() && App\Core\Tenant::id() === (int) $c['id'] ? ' current' : '' ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="tenant_id" value="<?= (int) $c['id'] ?>">
      <button>
        <span class="avatar avatar-co avatar-lg"><?= e(mb_strtoupper(mb_substr($c['name'], 0, 1))) ?></span>
        <span class="company-card-body"><strong><?= e($c['name']) ?><?php if (!empty($c['is_test'])): ?> <span class="badge badge-test">TEST</span><?php endif; ?></strong><small><?= e($c['org_nr']) ?></small></span>
        <span class="badge"><?= e(t('role.' . $c['role'])) ?></span>
        <?php if ($c['status'] !== 'active' || ($c['client_status'] ?? 'active') !== 'active'): ?><span class="badge badge-danger"><?= e(t('admin.suspended')) ?></span><?php endif; ?>
      </button>
    </form>
  <?php endforeach; ?>
  </div>
<?php endforeach; endif; ?>
