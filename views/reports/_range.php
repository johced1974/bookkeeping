<form method="get" class="toolbar report-toolbar no-print">
  <?php if (empty($noFrom)): ?><label class="field field-inline"><span><?= e(t('common.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>" min="<?= e($year['start_date']) ?>" max="<?= e($year['end_date']) ?>"></label><?php endif; ?>
  <label class="field field-inline"><span><?= e(t('common.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>" min="<?= e($year['start_date']) ?>" max="<?= e($year['end_date']) ?>"></label>
  <?= $extra ?? '' ?>
  <button class="btn btn-ghost"><?= e(t('common.update')) ?></button>
  <button type="button" class="btn btn-ghost" onclick="window.print()">🖨 <?= e(t('common.print')) ?></button>
</form>
