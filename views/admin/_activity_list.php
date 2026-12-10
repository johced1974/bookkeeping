<ul class="timeline">
  <?php foreach ($audit as $l): ?>
    <li><span class="tl-dot"></span><div><strong><?= e(t('audit.action.' . $l['action'])) ?></strong> <span class="badge small"><?= e($l['entity']) ?></span><small class="muted"><?= e(substr($l['created_at'], 0, 16)) ?> · <?= e($l['user_name'] ?? '—') ?><?= $l['tenant_name'] ? ' · ' . e($l['tenant_name']) : '' ?></small></div></li>
  <?php endforeach; ?>
  <?php if (!$audit): ?><li class="muted"><?= e(t('admin.no_activity')) ?></li><?php endif; ?>
</ul>
