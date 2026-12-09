<div class="card error-card">
  <div class="error-code"><?= (int) $status ?></div>
  <h1><?= e(t('http.' . $status)) ?></h1>
  <?php if (!empty($message) && $message !== (string) $status): ?><p class="muted"><?= e($message) ?></p><?php endif; ?>
  <a class="btn btn-primary" href="<?= e(url('/')) ?>"><?= e(t('common.back_home')) ?></a>
</div>
