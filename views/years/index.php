<?php $title = t('nav.years'); $w = App\Core\Tenant::canWrite(); $owner = App\Core\Tenant::isOwner(); ?>
<div class="page-head">
  <div><h1><?= e(t('nav.years')) ?></h1><p class="muted"><?= e(t('years.sub')) ?></p></div>
  <?php if ($w && $years): ?>
  <form method="post" action="<?= e(url('years/next')) ?>"><?= csrf_field() ?><button class="btn btn-primary"><i class="ico ico-plus"></i><?= e(t('years.create_next')) ?></button></form>
  <?php endif; ?>
</div>
<div class="year-cards">
<?php foreach ($years as $y): ?>
  <section class="card year-card">
    <div class="year-card-head">
      <div>
        <div class="year-title"><?= e($y['start_date']) ?> – <?= e($y['end_date']) ?></div>
        <div class="muted"><?= (int) $y['vouchers'] ?> <?= e(t('years.vouchers')) ?><?= $y['drafts'] ? ' · ' . (int) $y['drafts'] . ' ' . e(t('years.drafts')) : '' ?></div>
      </div>
      <?php if ($y['status'] === 'closed'): ?><span class="badge badge-dark">🔒 <?= e(t('years.status_closed')) ?></span>
      <?php elseif ($y['locked_through']): ?><span class="badge badge-warn"><?= e(t('years.locked_through', ['date' => $y['locked_through']])) ?></span>
      <?php else: ?><span class="badge badge-ok"><?= e(t('years.status_open')) ?></span><?php endif; ?>
    </div>
    <div class="year-actions">
      <a class="btn btn-ghost btn-sm" href="<?= e(url('years/' . $y['id'] . '/opening')) ?>"><?= e(t('years.opening_balances')) ?></a>
      <?php if ($w && $y['has_previous'] && $y['status'] !== 'closed'): ?>
        <form method="post" action="<?= e(url('years/' . $y['id'] . '/carry-over')) ?>" data-confirm="<?= e(t('years.confirm_carry')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= e(t('years.carry_over')) ?></button></form>
      <?php endif; ?>
      <?php if ($owner && $y['status'] !== 'closed'): ?>
        <form method="post" action="<?= e(url('years/' . $y['id'] . '/lock')) ?>" class="inline-form" data-confirm="<?= e(t('years.confirm_lock')) ?>">
          <?= csrf_field() ?>
          <input type="date" name="through" min="<?= e($y['start_date']) ?>" max="<?= e($y['end_date']) ?>" value="<?= e($y['locked_through'] ?? $y['start_date']) ?>" class="input-sm">
          <button class="btn btn-ghost btn-sm"><?= e(t('years.lock')) ?></button>
        </form>
        <form method="post" action="<?= e(url('years/' . $y['id'] . '/close')) ?>" data-confirm="<?= e(t('years.confirm_close')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-danger-text"><?= e(t('years.close')) ?></button></form>
      <?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>
</div>
<?php if ($w): ?>
<section class="card">
  <h2><?= e(t('years.custom')) ?></h2>
  <p class="muted"><?= e(t('years.custom_sub')) ?></p>
  <form method="post" action="<?= e(url('years')) ?>" class="inline-form">
    <?= csrf_field() ?>
    <label class="field"><span><?= e(t('common.from')) ?></span><input type="date" name="start_date" required></label>
    <label class="field"><span><?= e(t('common.to')) ?></span><input type="date" name="end_date" required></label>
    <button class="btn btn-primary"><?= e(t('years.create')) ?></button>
  </form>
</section>
<?php endif; ?>
