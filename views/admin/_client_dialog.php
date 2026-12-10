<dialog id="client-dialog" class="dialog">
  <form method="post" action="<?= e(url('admin/clients')) ?>" class="stack">
    <?= csrf_field() ?>
    <h2><?= e(t('client.new')) ?></h2>
    <p class="muted small"><?= e(t('client.new_help')) ?></p>
    <label class="field"><span><?= e(t('client.name')) ?></span><input name="name" required placeholder="<?= e(t('client.name_ph')) ?>"></label>
    <label class="field"><span><?= e(t('client.admin_email')) ?></span><input type="email" name="admin_email" required></label>
    <label class="field"><span><?= e(t('client.contact_email')) ?></span><input type="email" name="contact_email"></label>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('client.create')) ?></button></div>
  </form>
</dialog>
