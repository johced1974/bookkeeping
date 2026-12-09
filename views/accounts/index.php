<?php $title = t('nav.accounts'); $w = App\Core\Tenant::canWrite(); ?>
<div class="page-head">
  <div><h1><?= e(t('nav.accounts')) ?></h1><p class="muted"><?= e(t('accounts.sub')) ?></p></div>
  <?php if ($w): ?>
  <div class="actions">
    <form method="post" action="<?= e(url('accounts/import-bas')) ?>"><?= csrf_field() ?><button class="btn btn-ghost"><?= e(t('accounts.import_bas')) ?></button></form>
    <button class="btn btn-primary" data-open="#account-dialog" data-account='{"is_active":1}'><i class="ico ico-plus"></i><?= e(t('accounts.new')) ?></button>
  </div>
  <?php endif; ?>
</div>
<section class="card">
  <form method="get" class="toolbar"><input type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(t('accounts.search')) ?>" class="input-search" autofocus></form>
  <table class="table table-compact table-hover">
    <thead><tr><th><?= e(t('accounts.number')) ?></th><th><?= e(t('accounts.name_sv')) ?></th><th><?= e(t('accounts.name_en')) ?></th><th><?= e(t('accounts.vat_box')) ?></th><th><?= e(t('accounts.vat_rate')) ?></th><th><?= e(t('accounts.class')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a): ?>
      <tr class="<?= $a['is_active'] ? '' : 'inactive' ?>">
        <td class="mono strong"><?= (int) $a['number'] ?></td>
        <td><?= e($a['name_sv']) ?></td>
        <td class="muted"><?= e($a['name_en']) ?></td>
        <td><?= $a['vat_box'] ? '<span class="badge badge-blue">' . e(t('vat.box')) . ' ' . e($a['vat_box']) . '</span>' : '' ?></td>
        <td class="muted"><?= $a['vat_rate'] !== null ? (int) $a['vat_rate'] . ' %' : '' ?></td>
        <td class="muted small"><?= e(t('accounts.class_' . substr((string) $a['number'], 0, 1))) ?></td>
        <td class="right"><?php if ($w): ?><button class="btn btn-ghost btn-sm" data-open="#account-dialog" data-account='<?= e(json_encode($a)) ?>'><?= e(t('common.edit')) ?></button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<dialog id="account-dialog" class="dialog">
  <form method="post" action="<?= e(url('accounts')) ?>" class="stack">
    <?= csrf_field() ?>
    <h2><?= e(t('accounts.account')) ?></h2>
    <label class="field"><span><?= e(t('accounts.number')) ?></span><input name="number" type="number" min="1000" max="9999" required></label>
    <label class="field"><span><?= e(t('accounts.name_sv')) ?></span><input name="name_sv" required></label>
    <label class="field"><span><?= e(t('accounts.name_en')) ?></span><input name="name_en"></label>
    <label class="field"><span><?= e(t('accounts.vat_box')) ?></span><select name="vat_box"><option value="">—</option><?php foreach ($boxes as $b): ?><option value="<?= $b ?>"><?= e(t('vat.box')) ?> <?= $b ?> — <?= e(t('vat.box_' . $b)) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span><?= e(t('accounts.vat_rate')) ?></span><select name="vat_rate"><option value=""><?= e(t('accounts.vat_rate_none')) ?></option><?php foreach (App\Services\AccountService::VAT_RATES as $vr): ?><option value="<?= $vr ?>"><?= $vr ?> %</option><?php endforeach; ?></select></label>
    <label class="field"><span><?= e(t('accounts.sru')) ?></span><input name="sru_code"></label>
    <label class="check"><input type="checkbox" name="is_active" value="1"><span><?= e(t('accounts.active')) ?></span></label>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</dialog>
