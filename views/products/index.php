<?php $title = t('prod.title'); $w = App\Core\Tenant::canWrite(); ?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="page-head">
  <div><h1><?= e(t('prod.title')) ?></h1><p class="muted"><?= e(t('prod.sub')) ?></p></div>
  <?php if ($w): ?><div class="actions"><button class="btn btn-primary" data-open="#product-dialog" data-account='{"is_active":1,"unit":"st","vat_rate":25,"kind":"service"}'><i class="ico ico-plus"></i><?= e(t('prod.new')) ?></button></div><?php endif; ?>
</div>
<section class="card">
  <?php if (!$products): ?>
    <div class="empty"><div class="empty-ico">📦</div><p class="muted"><?= e(t('prod.none')) ?></p></div>
  <?php else: ?>
  <div class="table-scroll"><table class="table table-hover">
    <thead><tr><th><?= e(t('prod.sku')) ?></th><th><?= e(t('prod.name')) ?></th><th><?= e(t('prod.unit')) ?></th><th class="right"><?= e(t('prod.price')) ?></th><th class="right"><?= e(t('prod.vat_rate')) ?></th><th class="right"><?= e(t('prod.price_incl')) ?></th><th><?= e(t('prod.account')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($products as $p): $data = $p + ['price' => App\Core\Money::format((int) $p['price_ore'])]; ?>
      <tr class="<?= $p['is_active'] ? '' : 'inactive' ?>">
        <td class="mono muted"><?= e($p['sku']) ?></td>
        <td class="strong"><?= e($p['name']) ?><?php if ($p['description']): ?><small class="muted block"><?= e($p['description']) ?></small><?php endif; ?></td>
        <td class="muted"><?= e($p['unit']) ?></td>
        <td class="right mono"><?= e(money((int) $p['price_ore'])) ?></td>
        <td class="right"><?= (int) $p['vat_rate'] ?> %</td>
        <td class="right mono muted"><?= e(money((int) round((int) $p['price_ore'] * (100 + (int) $p['vat_rate']) / 100))) ?></td>
        <td class="mono muted"><?= $p['account_number'] ? (int) $p['account_number'] : App\Services\ProductService::defaultAccount((int) $p['vat_rate']) ?></td>
        <td class="right"><?php if ($w): ?><button class="btn btn-ghost btn-sm" data-open="#product-dialog" data-account='<?= e(json_encode($data)) ?>'><?= e(t('common.edit')) ?></button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/_dialog.php'; ?>
