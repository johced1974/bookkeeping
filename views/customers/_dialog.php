<?php /** Customer form dialog; used on /customers and (with data-customer-form) in the invoice editor. */ $inline = $inline ?? false; ?>
<dialog id="customer-dialog" class="dialog dialog-wide">
  <form method="post" action="<?= e(url('customers')) ?>" class="stack"<?= $inline ? ' data-customer-form' : '' ?>>
    <?= csrf_field() ?>
    <input type="hidden" name="id">
    <h2><?= e(t('cust.customer')) ?></h2>
    <div class="row-2">
      <label class="field span-2"><span><?= e(t('cust.name')) ?> *</span><input name="name" required></label>
      <label class="field"><span><?= e(t('cust.org_nr')) ?></span><input name="org_nr"></label>
      <label class="field"><span><?= e(t('cust.email')) ?></span><input name="email" type="text" inputmode="email" placeholder="faktura@kund.se"></label>
      <label class="field span-2"><span><?= e(t('cust.address1')) ?></span><input name="address_line1"></label>
      <label class="field span-2"><span><?= e(t('cust.address2')) ?></span><input name="address_line2"></label>
      <label class="field"><span><?= e(t('cust.postal_code')) ?></span><input name="postal_code"></label>
      <label class="field"><span><?= e(t('cust.city')) ?></span><input name="city"></label>
      <label class="field"><span><?= e(t('cust.country')) ?></span><input name="country" maxlength="2"></label>
      <label class="field"><span><?= e(t('cust.phone')) ?></span><input name="phone"></label>
      <label class="field"><span><?= e(t('cust.vat_type')) ?></span><select name="vat_type"><?php foreach (App\Services\CustomerService::VAT_TYPES as $vt): ?><option value="<?= $vt ?>"><?= e(t('cust.vat_' . $vt)) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('cust.vat_number')) ?></span><input name="vat_number" placeholder="SE556677889901"></label>
      <label class="field"><span><?= e(t('cust.language')) ?></span><select name="language"><option value="sv">Svenska</option><option value="en">English</option></select></label>
      <label class="field"><span><?= e(t('cust.terms')) ?></span><input name="payment_terms" type="number" min="0" max="365"></label>
      <label class="field span-2"><span><?= e(t('cust.their_ref')) ?></span><input name="their_reference"></label>
      <label class="field span-2"><span><?= e(t('cust.notes')) ?></span><input name="notes"></label>
      <label class="check span-2"><input type="checkbox" name="attach_pdf" value="1"><span><?= e(t('cust.attach_pdf')) ?><small class="muted block"><?= e(t('inv.attach_pdf_help')) ?></small></span></label>
      <?php if (!$inline): ?><label class="check"><input type="checkbox" name="is_active" value="1"><span><?= e(t('cust.active')) ?></span></label><?php endif; ?>
    </div>
    <p class="err small" data-form-error></p>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</dialog>
