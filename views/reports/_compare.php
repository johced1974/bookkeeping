<?php
// "Compare with" year checkboxes for the toolbar. The selected year is always the first column.
$others = array_filter($allYears, fn ($y) => (int) $y['id'] !== (int) $year['id']);
$yl = fn ($y) => substr($y['start_date'], 5) === '01-01' && substr($y['end_date'], 5) === '12-31' ? substr($y['start_date'], 0, 4) : $y['start_date'] . ' – ' . $y['end_date'];
ob_start();
if ($others): ?>
  <div class="cmp-years">
    <span class="cmp-label"><?= e(t('report.compare')) ?></span>
    <input type="hidden" name="cmp_set" value="1">
    <?php foreach ($others as $y): ?>
      <label class="cmp-pill"><input type="checkbox" name="cmp[]" value="<?= (int) $y['id'] ?>" <?= in_array((int) $y['id'], $cmpIds, true) ? 'checked' : '' ?> onchange="this.form.submit()"><span><?= e($yl($y)) ?></span></label>
    <?php endforeach; ?>
  </div>
<?php else: ?>
  <div class="cmp-years">
    <span class="cmp-label"><?= e(t('report.compare')) ?></span>
    <span class="muted small"><?= e(t('report.compare_none')) ?> <a class="link" href="<?= e(url('years')) ?>"><?= e(t('nav.years')) ?> →</a></span>
  </div>
<?php endif;
$extra = ob_get_clean();
