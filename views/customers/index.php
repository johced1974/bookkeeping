<?php $title = t('cust.title'); $w = App\Core\Tenant::canWrite(); ?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="page-head">
  <div><h1><?= e(t('cust.title')) ?></h1><p class="muted"><?= e(t('cust.sub')) ?></p></div>
  <?php if ($w): ?><div class="actions"><button class="btn btn-primary" data-open="#customer-dialog" data-account='{"is_active":1,"country":"SE","vat_type":"se","language":"sv","payment_terms":30}'><i class="ico ico-plus"></i><?= e(t('cust.new')) ?></button></div><?php endif; ?>
</div>
<section class="card">
  <?php if (!$customers): ?>
    <div class="empty"><div class="empty-ico">👥</div><p class="muted"><?= e(t('cust.none')) ?></p></div>
  <?php else: ?>
  <div class="table-scroll"><table class="table table-hover">
    <thead><tr><th><?= e(t('cust.no')) ?></th><th><?= e(t('cust.name')) ?></th><th><?= e(t('cust.org_nr')) ?></th><th><?= e(t('cust.email')) ?></th><th><?= e(t('cust.vat_type')) ?></th><th class="right"><?= e(t('cust.outstanding')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($customers as $c): ?>
      <tr class="<?= $c['is_active'] ? '' : 'inactive' ?>">
        <td class="mono"><?= (int) $c['customer_no'] ?></td>
        <td class="strong"><a href="<?= e(url('invoices', ['customer_id' => $c['id']])) ?>"><?= e($c['name']) ?></a><small class="muted block"><?= e(trim($c['postal_code'] . ' ' . $c['city'])) ?></small></td>
        <td class="muted"><?= e($c['org_nr']) ?></td>
        <td class="muted"><?= e($c['email']) ?></td>
        <td><?= $c['vat_type'] !== 'se' ? '<span class="badge badge-blue">' . e(t('cust.vat_' . $c['vat_type'])) . '</span>' : '' ?> <?= $c['language'] === 'en' ? '<span class="badge">EN</span>' : '' ?></td>
        <td class="right mono"><?= (int) $c['outstanding_ore'] ? e(money((int) $c['outstanding_ore'])) : '' ?></td>
        <td class="right nowrap"><?php if ($w): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('invoices/new', ['customer_id' => $c['id']])) ?>"><?= e(t('inv.new')) ?></a> <button class="btn btn-ghost btn-sm" data-open="#customer-dialog" data-account='<?= e(json_encode($c)) ?>'><?= e(t('common.edit')) ?></button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/_dialog.php'; ?>
