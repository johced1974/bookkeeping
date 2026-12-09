<?php use App\Core\I18n; ?>
<div class="auth-card">
  <div class="auth-brand">
    <svg viewBox="0 0 32 32" width="44" height="44" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#38bdf8"/><stop offset="1" stop-color="#8b5cf6"/></linearGradient></defs><rect x="3" y="3" width="26" height="26" rx="8" fill="url(#lg)"/><path d="M10 21V11h7a4 4 0 0 1 0 8h-7M15 19l4 4" stroke="#fff" stroke-width="2.4" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>
    <div><div class="auth-title">Cass Bookkeeping</div><div class="muted"><?= e(t('auth.tagline')) ?></div></div>
  </div>
  <h1><?= e(t('auth.welcome')) ?></h1>
  <p class="muted"><?= e(t('auth.intro')) ?></p>
  <?php if ($auth0): ?>
    <a class="btn btn-primary btn-lg btn-block" href="<?= e(url('login/auth0')) ?>"><?= e(t('auth.login')) ?></a>
    <a class="btn btn-ghost btn-block" href="<?= e(url('login/auth0', ['signup' => 1])) ?>"><?= e(t('auth.signup')) ?></a>
  <?php elseif (!$dev): ?>
    <div class="flash flash-error"><?= e(t('auth.not_configured')) ?></div>
  <?php endif; ?>
  <?php if ($dev): ?>
    <div class="dev-box">
      <div class="dev-badge">DEV</div>
      <form method="post" action="<?= e(url('login/dev')) ?>" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span><?= e(t('common.email')) ?></span><input type="email" name="email" required value="<?= e($devUsers[0]['email'] ?? 'johan@example.com') ?>"></label>
        <label class="field"><span><?= e(t('common.name')) ?></span><input name="name" value="<?= e($devUsers[0]['name'] ?? 'Johan') ?>"></label>
        <button class="btn btn-primary btn-block"><?= e(t('auth.dev_login')) ?></button>
      </form>
    </div>
  <?php endif; ?>
  <form method="post" action="<?= e(url('locale')) ?>" class="lang-switch lang-switch-light">
    <?= csrf_field() ?>
    <button name="locale" value="sv" class="<?= I18n::locale() === 'sv' ? 'on' : '' ?>">Svenska</button>
    <button name="locale" value="en" class="<?= I18n::locale() === 'en' ? 'on' : '' ?>">English</button>
  </form>
</div>
