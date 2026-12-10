<?php if (!$ai): ?><p class="muted"><?= e(t('admin.ai_none')) ?></p><?php else: ?>
<table class="table table-compact">
  <thead><tr><th><?= e(t('client.client')) ?></th><th class="right"><?= e(t('admin.ai_requests')) ?></th><th class="right"><?= e(t('admin.ai_cost')) ?></th><th class="ai-bar-col"></th></tr></thead>
  <tbody>
  <?php foreach ($ai as $a): $pct = $a['limit_usd'] > 0 ? min(100, (int) round($a['cost_usd'] / $a['limit_usd'] * 100)) : 0; ?>
    <tr><td><?= e($a['name']) ?></td><td class="right"><?= (int) $a['requests'] ?></td><td class="right mono">$<?= e(number_format($a['cost_usd'], 2)) ?></td>
      <td class="ai-bar-col"><?php if ($a['limit_usd'] > 0): ?><span class="meter<?= $pct >= 80 ? ' meter-warn' : '' ?>" title="<?= $pct ?> %"><span style="width: <?= $pct ?>%"></span></span><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<?php endif; ?>
