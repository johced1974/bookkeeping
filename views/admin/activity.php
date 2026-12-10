<?php $title = t('admin.nav_activity'); ?>
<div class="page-head">
  <div><h1><?= e(t('admin.nav_activity')) ?></h1><p class="muted"><?= e(t('admin.activity_sub')) ?></p></div>
</div>
<section class="card">
  <div class="card-head"><h2><?= e(t('admin.activity')) ?></h2>
    <form method="get" action="<?= e(url('admin/activity')) ?>" class="admin-filter">
      <select name="company" onchange="this.form.submit()" aria-label="<?= e(t('admin.companies')) ?>">
        <option value="0"><?= e(t('admin.all_companies')) ?></option>
        <?php foreach ($tenants as $tn): ?><option value="<?= (int) $tn['id'] ?>" <?= (int) $tn['id'] === $tenantId ? 'selected' : '' ?>><?= e($tn['name']) ?></option><?php endforeach; ?>
      </select>
    </form>
  </div>
  <?php require __DIR__ . '/_activity_list.php'; ?>
</section>
