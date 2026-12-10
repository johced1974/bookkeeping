<?php $inline = $inline ?? false; ?>
<dialog id="product-dialog" class="dialog">
  <form method="post" action="<?= e(url('products')) ?>" class="stack"<?= $inline ? ' data-product-form' : '' ?>>
    <?= csrf_field() ?>
    <input type="hidden" name="id">
    <h2><?= e(t('prod.product')) ?></h2>
    <div class="row-2">
      <label class="field span-2"><span><?= e(t('prod.name')) ?> *</span><input name="name" required placeholder="Konsulttimme"></label>
      <label class="field span-2"><span><?= e(t('prod.description')) ?></span><input name="description"></label>
      <label class="field"><span><?= e(t('prod.price')) ?></span><input name="price" inputmode="decimal" placeholder="0,00"></label>
      <label class="field"><span><?= e(t('prod.vat_rate')) ?></span><select name="vat_rate"><?php foreach (App\Services\ProductService::VAT_RATES as $vr): ?><option value="<?= $vr ?>"><?= $vr ?> %</option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('prod.unit')) ?></span><input name="unit" list="unit-list"><datalist id="unit-list"><?php foreach (App\Services\ProductService::UNITS as $u): ?><option value="<?= e($u) ?>"><?php endforeach; ?></datalist></label>
      <label class="field"><span><?= e(t('prod.kind')) ?></span><select name="kind"><option value="service"><?= e(t('prod.kind_service')) ?></option><option value="goods"><?= e(t('prod.kind_goods')) ?></option></select></label>
      <label class="field"><span><?= e(t('prod.sku')) ?></span><input name="sku"></label>
      <label class="field"><span><?= e(t('prod.account')) ?></span><input name="account_number" inputmode="numeric" placeholder="3001"></label>
      <p class="muted small span-2"><?= e(t('prod.account_help')) ?></p>
      <?php if (!$inline): ?><label class="check"><input type="checkbox" name="is_active" value="1"><span><?= e(t('prod.active')) ?></span></label><?php endif; ?>
    </div>
    <p class="err small" data-form-error></p>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</dialog>
