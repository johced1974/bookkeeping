<?php $title = t('nav.switch_company'); ?>
<div class="page-head">
  <div><h1><?= e(t('company.choose')) ?></h1><p class="muted"><?= e(t('company.choose_sub')) ?></p></div>
  <a class="btn btn-primary" href="<?= e(url('companies/new')) ?>"><i class="ico ico-plus"></i><?= e(t('company.new')) ?></a>
</div>
<?php if (!$companies): ?>
  <div class="card empty"><div class="empty-ico">🏢</div><h2><?= e(t('company.none_title')) ?></h2><p class="muted"><?= e(t('company.none_text')) ?></p><a class="btn btn-primary" href="<?= e(url('companies/new')) ?>"><?= e(t('company.new')) ?></a></div>
<?php else: ?>
<div class="company-grid">
  <?php foreach ($companies as $c): ?>
    <form method="post" action="<?= e(url('companies/switch')) ?>" class="company-card<?= App\Core\Tenant::has() && App\Core\Tenant::id() === (int) $c['id'] ? ' current' : '' ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="tenant_id" value="<?= (int) $c['id'] ?>">
      <button>
        <span class="avatar avatar-co avatar-lg"><?= e(mb_strtoupper(mb_substr($c['name'], 0, 1))) ?></span>
        <span class="company-card-body"><strong><?= e($c['name']) ?></strong><small><?= e($c['org_nr']) ?></small></span>
        <span class="badge"><?= e(t('role.' . $c['role'])) ?></span>
        <?php if ($c['status'] !== 'active'): ?><span class="badge badge-danger"><?= e(t('admin.suspended')) ?></span><?php endif; ?>
      </button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
