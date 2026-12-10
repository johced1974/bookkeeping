<?php
$title = t('stmt.own_title');
?>
<link rel="stylesheet" href="<?= e(asset('statements.css')) ?>">
<div class="page-head"><div>
  <div class="crumbs"><a href="<?= e(url('statements')) ?>"><?= e(t('stmt.back')) ?></a> /</div>
  <h1>⚠ <?= e(t('stmt.own_title')) ?></h1>
  <p class="muted"><?= e(t('stmt.own_sub', ['company' => $company['name']])) ?></p>
</div></div>
<?php foreach ($held as $h): $p = $h['parsed']; ?>
<section class="card kx-own">
  <h2><?= $h['meta']['kind'] === 'tax' ? '🏛' : '🏦' ?> <?= e($h['meta']['original_name']) ?></h2>
  <ul class="kx-own-list">
    <?php foreach ($h['issues'] as [$key, $params]): ?><li><?= e(t($key, $params)) ?></li><?php endforeach; ?>
  </ul>
  <dl class="kx-own-dl">
    <?php if (($p['holder_orgnr'] ?? '') !== '' || ($p['holder_name'] ?? '') !== ''): ?><dt><?= e(t('stmt.own_holder')) ?></dt><dd><?= e(trim(($p['holder_orgnr'] ?? '') . ' ' . ($p['holder_name'] ?? ''))) ?></dd><?php endif; ?>
    <?php if (($p['account_ref'] ?? '') !== ''): ?><dt><?= e(t('stmt.own_account')) ?></dt><dd class="mono"><?= e($p['account_ref']) ?></dd><?php endif; ?>
    <dt><?= e(t('stmt.col_period')) ?></dt><dd><?= e(min(array_column($p['lines'], 'date')) . ' – ' . max(array_column($p['lines'], 'date'))) ?> · <?= count($p['lines']) ?> <?= e(mb_strtolower(t('stmt.col_lines'))) ?></dd>
  </dl>
  <form method="post" action="<?= e(url('statements/confirm')) ?>" class="kx-btns">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($h['token']) ?>">
    <button class="btn btn-primary" name="action" value="cancel"><?= e(t('stmt.own_cancel')) ?></button>
    <button class="btn btn-ghost btn-danger-text" name="action" value="import"><?= e(t('stmt.own_import')) ?></button>
  </form>
</section>
<?php endforeach; ?>
