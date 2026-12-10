<?php
$title = t('invset.title');
$s = $settings;
$ro = !App\Core\Tenant::isOwner();
?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="page-head">
  <div><div class="crumbs"><a href="<?= e(url('invoices')) ?>"><?= e(t('nav.invoices')) ?></a> /</div><h1><?= e(t('invset.title')) ?></h1><p class="muted"><?= e(t('invset.sub')) ?></p></div>
</div>
<form method="post" action="<?= e(url('invoices/settings')) ?>" enctype="multipart/form-data" class="form-grid">
  <?= csrf_field() ?>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('invset.numbering')) ?></h2>
    <div class="row-2">
      <label class="field"><span><?= e(t('invset.next_number')) ?></span><input type="number" min="1" name="next_number" value="<?= (int) $s['next_number'] ?>"><small class="muted"><?= e(t('invset.next_number_help')) ?></small></label>
      <label class="field"><span><?= e(t('invset.terms')) ?></span><input type="number" min="0" max="365" name="payment_terms" value="<?= (int) $s['payment_terms'] ?>"></label>
      <label class="field"><span><?= e(t('invset.series')) ?></span><select name="voucher_series"><?php foreach ($series as $se): ?><option value="<?= e($se['code']) ?>" <?= $se['code'] === $s['voucher_series'] ? 'selected' : '' ?>><?= e($se['code'] . ' – ' . $se['name']) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('invset.payment_series')) ?></span><select name="payment_series"><?php foreach ($series as $se): ?><option value="<?= e($se['code']) ?>" <?= $se['code'] === ($s['payment_series'] ?? 'C') ? 'selected' : '' ?>><?= e($se['code'] . ' – ' . $se['name']) ?></option><?php endforeach; ?></select></label>
      <label class="field"><span><?= e(t('invset.bank')) ?></span><input name="bank_account" inputmode="numeric" value="<?= (int) $s['bank_account'] ?>"></label>
      <label class="field span-2"><span><?= e(t('invset.our_ref')) ?></span><input name="our_reference" value="<?= e($s['our_reference']) ?>"></label>
      <label class="check span-2"><input type="checkbox" name="round_to_krona" value="1" <?= $s['round_to_krona'] ? 'checked' : '' ?>><span><?= e(t('invset.round')) ?></span></label>
      <p class="muted small span-2"><?= e(t('invset.method', ['method' => t('company.method_' . $tenant['accounting_method'])])) ?></p>
    </div>
  </fieldset>
  <fieldset class="card" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('invset.look')) ?></h2>
    <div class="stack">
      <?php if ($logo): ?><div class="inv-logo-prev"><img src="<?= e($logo) ?>" alt=""><label class="check"><input type="checkbox" name="remove_logo" value="1"><span><?= e(t('invset.remove_logo')) ?></span></label></div><?php endif; ?>
      <label class="field"><span><?= e(t('invset.logo')) ?></span><input type="file" name="logo" accept="image/png,image/jpeg"></label>
      <label class="field"><span><?= e(t('invset.late_interest')) ?></span><input name="late_interest" value="<?= e($s['late_interest']) ?>" placeholder="<?= e(t('invset.late_interest_ph')) ?>"></label>
      <label class="field"><span><?= e(t('invset.footer')) ?></span><input name="footer_text" value="<?= e($s['footer_text']) ?>" maxlength="1000"></label>
      <p class="muted small"><?= e(t('invset.payment_info')) ?> <a class="link" href="<?= e(url('company')) ?>"><?= e(t('nav.company_info')) ?> →</a></p>
    </div>
  </fieldset>
  <fieldset class="card span-all" <?= $ro ? 'disabled' : '' ?>>
    <h2><?= e(t('invset.email')) ?></h2>
    <p class="small <?= $mailEnabled ? 'muted' : 'neg' ?>"><?= e(t($mailEnabled ? 'invset.mail_status_on' : 'invset.mail_status_off')) ?></p>
    <div class="stack">
      <label class="field"><span><?= e(t('invset.email_subject')) ?></span><input name="email_subject" value="<?= e($s['email_subject']) ?>" placeholder="<?= e($defaults[0]) ?>"></label>
      <label class="field"><span><?= e(t('invset.email_body')) ?></span><textarea name="email_body" rows="8" placeholder="<?= e($defaults[1]) ?>"><?= e((string) $s['email_body']) ?></textarea></label>
      <p class="muted small"><?= e(t('invset.email_placeholders')) ?></p>
      <label class="check"><input type="checkbox" name="email_bcc_self" value="1" <?= $s['email_bcc_self'] ? 'checked' : '' ?>><span><?= e(t('invset.bcc')) ?></span></label>
    </div>
  </fieldset>
  <?php if (!$ro): ?><div class="form-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div><?php endif; ?>
</form>
