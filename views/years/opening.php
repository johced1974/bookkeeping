<?php $title = t('years.opening_balances'); $sum = array_sum($balances); $ro = $locked || !App\Core\Tenant::canWrite(); ?>
<div class="page-head">
  <div><h1><?= e(t('years.opening_balances')) ?></h1><p class="muted"><?= e($year['start_date']) ?> – <?= e($year['end_date']) ?>. <?= e(t('years.opening_sub')) ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('years')) ?>">← <?= e(t('nav.years')) ?></a>
</div>
<form method="post" action="<?= e(url('years/' . $year['id'] . '/opening')) ?>" class="card" data-ib-form>
  <?= csrf_field() ?>
  <div class="ib-toolbar"><input type="search" class="input-sm" placeholder="<?= e(t('common.filter')) ?>" data-filter-rows="#ib-table"><label class="check"><input type="checkbox" data-only-nonzero checked> <span><?= e(t('years.only_nonzero')) ?></span></label></div>
  <table class="table table-compact" id="ib-table">
    <thead><tr><th><?= e(t('accounts.number')) ?></th><th><?= e(t('accounts.name')) ?></th><th class="right"><?= e(t('years.ib_amount')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($accounts as $a): $v = $balances[(int) $a['number']] ?? 0; ?>
      <tr data-nonzero="<?= $v !== 0 ? '1' : '0' ?>">
        <td class="mono"><?= (int) $a['number'] ?></td>
        <td><?= e(App\Services\AccountService::name($a)) ?></td>
        <td class="right"><input class="amount" name="ib[<?= (int) $a['number'] ?>]" value="<?= $v !== 0 ? e(money($v)) : '' ?>" <?= $ro ? 'readonly' : '' ?> data-ib></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="2" class="right"><?= e(t('years.ib_sum')) ?></td><td class="right mono" data-ib-sum><?= e(money($sum)) ?></td></tr></tfoot>
  </table>
  <p class="muted small"><?= e(t('years.ib_help')) ?></p>
  <?php if (!$ro): ?><div class="form-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div><?php endif; ?>
</form>
