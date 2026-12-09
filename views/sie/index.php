<?php $title = t('nav.sie'); ?>
<div class="page-head"><div><h1><?= e(t('nav.sie')) ?></h1><p class="muted"><?= e(t('sie.sub')) ?></p></div></div>
<div class="grid-2">
  <section class="card">
    <h2><?= e(t('sie.export')) ?></h2>
    <p class="muted"><?= e(t('sie.export_desc', ['from' => $year['start_date'], 'to' => $year['end_date']])) ?></p>
    <a class="btn btn-primary" href="<?= e(url('sie/export')) ?>">⬇ <?= e(t('sie.download')) ?></a>
  </section>
  <section class="card">
    <h2><?= e(t('sie.import')) ?></h2>
    <p class="muted"><?= e(t('sie.import_desc')) ?></p>
    <?php if (App\Core\Tenant::isOwner()): ?>
    <form method="post" action="<?= e(url('sie/import')) ?>" enctype="multipart/form-data" class="stack" data-confirm="<?= e(t('sie.confirm_import')) ?>">
      <?= csrf_field() ?>
      <input type="file" name="file" accept=".se,.si,.sie,.txt" required>
      <button class="btn btn-primary">⬆ <?= e(t('sie.import_btn')) ?></button>
    </form>
    <?php else: ?><p class="muted small"><?= e(t('sie.owner_only')) ?></p><?php endif; ?>
  </section>
</div>
