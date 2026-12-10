<?php
use App\Services\YearCheckService;
$title = t('closing.annual_report');
$w = App\Core\Tenant::canWrite() && $year['status'] !== 'closed';
$d = $ar['closing']['data'];
$curLabel = YearCheckService::label($year);
$dis = $w ? '' : ' disabled';
$from = (string) ($d['prefilled_from'] ?? '');
?>
<div class="page-head">
  <div><h1><?= e(t('closing.annual_report')) ?> <?= e($curLabel) ?></h1><p class="muted"><?= e(t('closing.report_sub')) ?></p></div>
  <div class="head-actions">
    <a class="btn btn-ghost" href="<?= e(url('bokslut')) ?>">← <?= e(t('nav.bokslut')) ?></a>
    <a class="btn btn-primary" href="<?= e(url('bokslut/report/print')) ?>" target="_blank" rel="noopener">🖨 <?= e(t('closing.print_report')) ?></a>
  </div>
</div>
<?php if ($from !== ''): ?><p class="bk-alert info"><?= e(t('closing.prefilled', ['source' => preg_replace('/^(year|doc):/', '', $from)])) ?></p><?php endif; ?>
<?php if ($ar['cur']['assets'] !== $ar['cur']['liab']): ?><p class="bk-alert warn"><?= e(t('closing.not_balanced', ['diff' => money($ar['cur']['assets'] - $ar['cur']['liab'])])) ?> <a href="<?= e(url('bokslut')) ?>#check"><?= e(t('closing.step_check')) ?> →</a></p><?php endif; ?>

<div class="grid-2 grid-2-wide">
  <form method="post" action="<?= e(url('bokslut/save')) ?>" class="card stack">
    <?= csrf_field() ?><input type="hidden" name="back" value="bokslut/report">
    <h2><?= e(t('k2.management_report')) ?></h2>
    <label class="field"><span><?= e(t('k2.business')) ?></span><textarea name="business_description" rows="4"<?= $dis ?> placeholder="<?= e(t('k2.business_ph')) ?>"><?= e($d['business_description'] ?? '') ?></textarea></label>
    <label class="field"><span><?= e(t('k2.office')) ?></span><input name="registered_office" value="<?= e($d['registered_office'] ?? ($ar['tenant']['city'] ?? '')) ?>"<?= $dis ?>></label>
    <label class="field"><span><?= e(t('k2.events')) ?></span><textarea name="significant_events" rows="3"<?= $dis ?> placeholder="<?= e(t('k2.events_ph')) ?>"><?= e($d['significant_events'] ?? '') ?></textarea></label>
    <label class="field"><span><?= e(t('k2.dividend')) ?></span><input name="dividend" class="mono" value="<?= isset($d['dividend']) && (int) $d['dividend'] ? e(money((int) $d['dividend'])) : '' ?>" placeholder="0,00"<?= $dis ?>><small class="muted"><?= e(t('k2.dividend_hint', ['amount' => money($ar['disposition']['total'])])) ?></small></label>
    <h2><?= e(t('k2.notes')) ?></h2>
    <label class="field"><span><?= e(t('k2.principles')) ?></span><textarea name="accounting_principles" rows="3"<?= $dis ?>><?= e($d['accounting_principles'] ?? '') ?></textarea></label>
    <label class="field"><span><?= e(t('k2.employees')) ?></span><input name="employees" value="<?= e($d['employees'] ?? '') ?>" inputmode="decimal"<?= $dis ?>></label>
    <label class="field"><span><?= e(t('k2.extra_notes')) ?></span><textarea name="extra_notes" rows="3"<?= $dis ?> placeholder="<?= e(t('k2.extra_notes_ph')) ?>"><?= e($d['extra_notes'] ?? '') ?></textarea></label>
    <h2><?= e(t('k2.signatures')) ?></h2>
    <label class="field"><span><?= e(t('k2.board')) ?></span><textarea name="board" rows="3"<?= $dis ?> placeholder="<?= e(t('k2.board_ph')) ?>"><?= e($d['board'] ?? '') ?></textarea></label>
    <div class="grid-2">
      <label class="field"><span><?= e(t('k2.sign_place')) ?></span><input name="signing_place" value="<?= e($d['signing_place'] ?? ($ar['tenant']['city'] ?? '')) ?>"<?= $dis ?>></label>
      <label class="field"><span><?= e(t('k2.sign_date')) ?></span><input type="date" name="signing_date" value="<?= e($d['signing_date'] ?? '') ?>"<?= $dis ?>></label>
    </div>
    <?php if ($w): ?><button class="btn btn-primary"><?= e(t('common.save')) ?></button><?php endif; ?>
  </form>

  <div>
    <section class="card">
      <h2><?= e(t('k2.key_figures')) ?></h2>
      <div class="table-scroll"><table class="table bk-mini">
        <thead><tr><th></th><?php foreach ($ar['multi'] as $m): ?><th class="right"><?= e($m['label']) ?></th><?php endforeach; ?></tr></thead>
        <tr><td><?= e(t('k2.net_sales')) ?></td><?php foreach ($ar['multi'] as $m): ?><td class="mono right"><?= e(number_format((int) round($m['net_sales'] / 100), 0, ',', "\u{00A0}")) ?></td><?php endforeach; ?></tr>
        <tr><td><?= e(t('k2.result_after_financial')) ?></td><?php foreach ($ar['multi'] as $m): ?><td class="mono right"><?= e(number_format((int) round($m['result_after_financial'] / 100), 0, ',', "\u{00A0}")) ?></td><?php endforeach; ?></tr>
        <tr><td><?= e(t('k2.solidity')) ?></td><?php foreach ($ar['multi'] as $m): ?><td class="mono right"><?= $m['solidity'] !== null ? e(number_format($m['solidity'], 1, ',', '')) . ' %' : '–' ?></td><?php endforeach; ?></tr>
      </table></div>
      <?php if (!$ar['prev']): ?><p class="muted small"><?= e(t('closing.no_comparison')) ?> <a href="<?= e(url('bokslut/archive')) ?>"><?= e(t('closing.upload_previous')) ?></a></p><?php endif; ?>
    </section>
    <section class="card ar-preview">
      <h2><?= e(t('k2.income_statement')) ?></h2>
      <?php $which = 'income'; require __DIR__ . '/_statements.php'; ?>
    </section>
    <section class="card ar-preview">
      <h2><?= e(t('k2.balance_sheet')) ?></h2>
      <?php $which = 'balance'; require __DIR__ . '/_statements.php'; ?>
    </section>
  </div>
</div>
