<?php
$title = $isNew ? t('company.new') : t('nav.company_info');
$c = $company;
$ro = !$isNew && !App\Core\Tenant::isOwner();
$f = fn (string $k) => e($c[$k] ?? '');
$months = range(1, 12);
?>
<div class="page-head">
  <div><h1><?= e($title) ?></h1><p class="muted"><?= e(t('company.form_sub')) ?></p></div>
</div>
<form method="post" action="<?= e(url($isNew ? 'companies' : 'company')) ?>" class="form-grid">
  <?= csrf_field() ?>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('company.basics')) ?></h2>
    <div class="row-2">
      <?php if ($isNew && !empty($clients) && (count($clients) > 1 || App\Core\Auth::isSuperAdmin())): ?>
      <label class="field span-2"><span><?= e(t('client.client')) ?></span>
        <select name="client_id">
          <?php if (App\Core\Auth::isSuperAdmin()): ?><option value="0">— <?= e(t('client.no_client')) ?> —</option><?php endif; ?>
          <?php foreach ($clients as $cl): ?><option value="<?= (int) $cl['id'] ?>" <?= (int) ($selectedClient ?? 0) === (int) $cl['id'] ? 'selected' : '' ?>><?= e($cl['name']) ?></option><?php endforeach; ?>
        </select></label>
      <?php endif; ?>
      <?php if ($isNew || !empty($c['is_test'])): ?>
      <label class="check span-2 test-toggle"><input type="checkbox" name="is_test" value="1" <?= !empty($c['is_test']) ? 'checked' : '' ?> data-test-toggle><span><strong><?= e(t('company.is_test')) ?></strong><small class="muted"><?= e(t($isNew ? 'company.is_test_help' : 'company.is_test_off_help')) ?></small></span></label>
      <?php endif; ?>
      <label class="field span-2"><span><?= e(t('company.name')) ?> *</span><input name="name" required value="<?= $f('name') ?>" placeholder="Exempelbolaget AB"></label>
      <label class="field"><span><?= e(t('company.org_nr')) ?> <span data-org-star><?= !empty($c['is_test']) ? '' : '*' ?></span></span><input name="org_nr" <?= !empty($c['is_test']) ? '' : 'required' ?> data-org-input value="<?= $f('org_nr') ?>" placeholder="556677-8899" pattern="[0-9\- ]{10,13}"></label>
      <label class="field"><span><?= e(t('company.legal_form')) ?></span>
        <select name="legal_form"><?php foreach (App\Services\TenantService::LEGAL_FORMS as $lf): ?><option value="<?= $lf ?>" <?= ($c['legal_form'] ?? '') === $lf ? 'selected' : '' ?>><?= e(t('legal.' . $lf)) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('company.sni')) ?></span><input name="sni_code" value="<?= $f('sni_code') ?>" placeholder="62010"></label>
      <label class="field"><span><?= e(t('company.contact')) ?></span><input name="contact_person" value="<?= $f('contact_person') ?>"></label>
    </div>
  </fieldset>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('company.address')) ?></h2>
    <div class="row-2">
      <label class="field span-2"><span><?= e(t('company.address1')) ?></span><input name="address_line1" value="<?= $f('address_line1') ?>"></label>
      <label class="field span-2"><span><?= e(t('company.address2')) ?></span><input name="address_line2" value="<?= $f('address_line2') ?>"></label>
      <label class="field"><span><?= e(t('company.postal_code')) ?></span><input name="postal_code" value="<?= $f('postal_code') ?>"></label>
      <label class="field"><span><?= e(t('company.city')) ?></span><input name="city" value="<?= $f('city') ?>"></label>
      <label class="field"><span><?= e(t('company.country')) ?></span><input name="country" maxlength="2" value="<?= $f('country') ?>"></label>
      <label class="field"><span><?= e(t('common.email')) ?></span><input type="email" name="email" value="<?= $f('email') ?>"></label>
      <label class="field"><span><?= e(t('company.phone')) ?></span><input name="phone" value="<?= $f('phone') ?>"></label>
      <label class="field"><span><?= e(t('company.website')) ?></span><input name="website" value="<?= $f('website') ?>"></label>
    </div>
  </fieldset>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('company.tax')) ?></h2>
    <div class="row-2">
      <label class="check"><input type="checkbox" name="f_skatt" value="1" <?= !empty($c['f_skatt']) ? 'checked' : '' ?>><span><?= e(t('company.f_skatt')) ?></span></label>
      <label class="check"><input type="checkbox" name="vat_registered" value="1" <?= !empty($c['vat_registered']) ? 'checked' : '' ?>><span><?= e(t('company.vat_registered')) ?></span></label>
      <label class="field"><span><?= e(t('company.vat_number')) ?></span><input name="vat_number" value="<?= $f('vat_number') ?>" placeholder="<?= e(t('company.vat_number_auto')) ?>"></label>
      <label class="field"><span><?= e(t('company.vat_period')) ?></span>
        <select name="vat_period"><?php foreach (['month', 'quarter', 'year'] as $p): ?><option value="<?= $p ?>" <?= ($c['vat_period'] ?? '') === $p ? 'selected' : '' ?>><?= e(t('vat.period_' . $p)) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('company.method')) ?></span>
        <select name="accounting_method"><?php foreach (['invoice', 'cash'] as $p): ?><option value="<?= $p ?>" <?= ($c['accounting_method'] ?? '') === $p ? 'selected' : '' ?>><?= e(t('company.method_' . $p)) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('company.standard')) ?></span>
        <select name="accounting_standard"><?php foreach (['K1', 'K2', 'K3'] as $p): ?><option value="<?= $p ?>" <?= ($c['accounting_standard'] ?? '') === $p ? 'selected' : '' ?>><?= $p ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('company.fy_start')) ?></span>
        <select name="fiscal_year_start_month"><?php foreach ($months as $m): ?><option value="<?= $m ?>" <?= (int) ($c['fiscal_year_start_month'] ?? 1) === $m ? 'selected' : '' ?>><?= e(t('month.' . $m)) ?></option><?php endforeach; ?></select></label>
      <?php if ($isNew): ?>
      <label class="field"><span><?= e(t('company.first_year')) ?></span><input type="number" name="first_year" min="2000" max="2100" value="<?= (int) $firstYear ?>"></label>
      <?php endif; ?>
    </div>
  </fieldset>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('company.payment')) ?></h2>
    <div class="row-2">
      <label class="field"><span>Bankgiro</span><input name="bankgiro" value="<?= $f('bankgiro') ?>"></label>
      <label class="field"><span>Plusgiro</span><input name="plusgiro" value="<?= $f('plusgiro') ?>"></label>
      <label class="field"><span>IBAN</span><input name="iban" value="<?= $f('iban') ?>"></label>
      <label class="field"><span>BIC</span><input name="bic" value="<?= $f('bic') ?>"></label>
    </div>
  </fieldset>
  <?php if (!$ro): ?>
  <div class="form-actions"><button class="btn btn-primary btn-lg"><?= e($isNew ? t('company.create') : t('common.save')) ?></button></div>
  <?php endif; ?>
</form>
<?php if (!$isNew && !empty($c['is_test']) && App\Core\Tenant::isOwner()): ?>
<form method="post" action="<?= e(url('company/delete-test')) ?>" class="card danger-zone" style="margin-top:24px">
  <?= csrf_field() ?>
  <h2><?= e(t('company.delete_test')) ?></h2>
  <p class="muted"><?= e(t('company.delete_test_help')) ?></p>
  <div class="row-2" style="align-items:end">
    <label class="field"><span><?= e(t('company.delete_type_name', ['name' => $c['name']])) ?></span><input name="confirm_name" required autocomplete="off"></label>
    <div><button class="btn btn-danger"><?= e(t('company.delete_test')) ?></button></div>
  </div>
</form>
<?php endif; ?>
<script>
document.querySelectorAll('[data-test-toggle]').forEach(function (cb) {
  cb.addEventListener('change', function () {
    var o = document.querySelector('[data-org-input]'), s = document.querySelector('[data-org-star]');
    if (o) o.required = !cb.checked;
    if (s) s.textContent = cb.checked ? '' : '*';
  });
});
</script>
