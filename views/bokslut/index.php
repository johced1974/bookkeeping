<?php
use App\Services\YearCheckService;
$title = t('nav.bokslut');
$w = App\Core\Tenant::canWrite();
$owner = App\Core\Tenant::isOwner();
$label = YearCheckService::label($year);
$closed = $year['status'] === 'closed';
$isAb = ($tenant['legal_form'] ?? 'AB') === 'AB';
$icon = ['ok' => '✓', 'info' => 'i', 'warn' => '!', 'error' => '✕'];
$step = $check['errors'] ? 1 : (!$closing ? 1 : ($tax['tax_to_book'] !== 0 && $isAb ? 2 : 3));
?>
<div class="page-head">
  <div><h1><?= e(t('closing.title', ['year' => $label])) ?></h1><p class="muted"><?= e(t('closing.sub')) ?></p></div>
  <div class="head-actions">
    <a class="btn btn-ghost" href="<?= e(url('bokslut/archive')) ?>">📂 <?= e(t('closing.archive')) ?><?= $docs ? ' (' . count($docs) . ')' : '' ?></a>
    <?php if ($w && !$closing && !$closed): ?>
      <form method="post" action="<?= e(url('bokslut/create')) ?>"><?= csrf_field() ?><button class="btn btn-primary">✨ <?= e(t('closing.create')) ?></button></form>
    <?php elseif ($closing): ?>
      <a class="btn btn-primary" href="<?= e(url('bokslut/report')) ?>">📄 <?= e(t('closing.open_report')) ?></a>
    <?php endif; ?>
  </div>
</div>

<?php if (!$closing && $docs === []): ?>
<section class="card bk-hint">
  <div class="bk-hint-ico">💡</div>
  <div><strong><?= e(t('closing.hint_upload_title')) ?></strong><p class="muted"><?= e(t('closing.hint_upload')) ?></p></div>
  <a class="btn btn-ghost" href="<?= e(url('bokslut/archive')) ?>"><?= e(t('closing.upload_previous')) ?></a>
</section>
<?php endif; ?>

<ol class="bk-steps">
  <?php
  $steps = [
      ['check', 'closing.step_check', $check['errors'] ? t('closing.n_errors', ['n' => $check['errors']]) : ($check['warnings'] ? t('closing.n_warnings', ['n' => $check['warnings']]) : t('closing.all_ok')), '#check'],
      ['entries', 'closing.step_entries', $isAb ? ($tax['tax_to_book'] !== 0 ? t('closing.tax_to_book', ['amount' => money($tax['tax_to_book'])]) : t('closing.tax_booked')) : t('closing.not_ab'), url('bokslut/tax')],
      ['report', 'closing.step_report', $closing ? t('closing.report_started') : t('closing.report_not_started'), $closing ? url('bokslut/report') : null],
      ['ink2', 'closing.step_ink2', $isAb ? t('closing.ink2_ready', ['period' => App\Services\Ink2Service::period($year)]) : t('closing.not_ab'), url('bokslut/tax') . '#ink2'],
      ['close', 'closing.step_close', $closed ? t('years.status_closed') : t('years.status_open'), '#close'],
  ];
  foreach ($steps as $i => [$k, $tk, $status, $href]):
      $state = $closed ? 'done' : ($i + 1 < $step ? 'done' : ($i + 1 === $step ? 'current' : ''));
  ?>
  <li class="bk-step <?= $state ?>">
    <span class="bk-step-no"><?= $state === 'done' ? '✓' : $i + 1 ?></span>
    <div><?php if ($href): ?><a href="<?= e($href) ?>"><strong><?= e(t($tk)) ?></strong></a><?php else: ?><strong><?= e(t($tk)) ?></strong><?php endif; ?><small><?= e($status) ?></small></div>
  </li>
  <?php endforeach; ?>
</ol>

<section class="card" id="check">
  <div class="card-head">
    <h2><?= e(t('closing.step_check')) ?></h2>
    <span class="badge <?= $check['errors'] ? 'badge-danger' : ($check['warnings'] ? 'badge-warn' : 'badge-ok') ?>"><?= e($check['errors'] ? t('closing.n_errors', ['n' => $check['errors']]) : ($check['warnings'] ? t('closing.n_warnings', ['n' => $check['warnings']]) : t('closing.all_ok'))) ?></span>
  </div>
  <p class="muted"><?= e(t('closing.check_sub')) ?></p>
  <ul class="bk-checks">
  <?php foreach ($check['checks'] as $c): ?>
    <li class="bk-check lvl-<?= e($c['level']) ?>">
      <span class="bk-check-ico"><?= $icon[$c['level']] ?></span>
      <div class="bk-check-body">
        <strong><?= e(t('check.' . $c['key'] . '.title', $c['params'])) ?></strong>
        <?php $msg = t('check.' . $c['key'] . '.' . (!empty($c['params']['empty']) && $c['level'] === 'error' ? 'empty' : $c['level']), $c['params']); if ($msg !== 'check.' . $c['key'] . '.' . $c['level']): ?><p><?= e($msg) ?></p><?php endif; ?>
        <?php if ($c['rows']): ?>
          <details<?= $c['level'] === 'error' ? ' open' : '' ?>><summary><?= e(t('check.details', ['n' => count($c['rows'])])) ?></summary>
          <table class="table bk-mini">
            <?php if (isset($c['rows'][0]['ib'])): ?><thead><tr><th></th><th class="right"><?= e(t('check.col_ib')) ?></th><th class="right"><?= e(t($c['key'] === 'ib_vs_archive' ? 'check.col_archive' : 'check.col_prev_ub')) ?></th><th class="right"><?= e(t('check.col_diff')) ?></th></tr></thead><?php endif; ?>
            <?php foreach (array_slice($c['rows'], 0, 40) as $row): ?>
              <tr>
                <td><?php if (!empty($row['voucher_id'])): ?><a href="<?= e(url('vouchers/' . $row['voucher_id'])) ?>"><?= e($row['label']) ?></a><?php else: ?><?= e($row['label']) ?><?php endif; ?><?= isset($row['text']) ? ' <span class="muted">' . e($row['text']) . '</span>' : '' ?></td>
                <?php if (isset($row['ib'])): ?><td class="mono right"><?= e(money($row['ib'])) ?></td><td class="mono right"><?= e(money($row['ub'])) ?></td><?php endif; ?>
                <td class="mono right"><?= $row['amount'] !== null ? e(money($row['amount'])) : '' ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
          </details>
        <?php endif; ?>
        <?php if ($c['fix'] === 'ib_gap' && $owner && !$closed): ?>
          <form method="post" action="<?= e(url('bokslut/fix-ib')) ?>" class="inline-form bk-fix" data-confirm="<?= e(t('check.fix_ib_confirm', $c['params'])) ?>">
            <?= csrf_field() ?>
            <span><?= e(t('check.fix_ib_label', $c['params'])) ?></span>
            <select name="account" class="input-sm"><option value="2099">2099 <?= e(t('check.acc_2099')) ?></option><option value="2091">2091 <?= e(t('check.acc_2091')) ?></option><option value="2098">2098 <?= e(t('check.acc_2098')) ?></option></select>
            <button class="btn btn-primary btn-sm"><?= e(t('check.fix')) ?></button>
          </form>
        <?php elseif ($c['fix'] === 'carry_over' && $w): ?>
          <form method="post" action="<?= e(url('years/' . $year['id'] . '/carry-over')) ?>" class="bk-fix" data-confirm="<?= e(t('years.confirm_carry')) ?>"><?= csrf_field() ?><button class="btn btn-primary btn-sm"><?= e(t('years.carry_over')) ?></button></form>
        <?php elseif ($c['fix'] === 'ib_from_archive' && $w): ?>
          <div class="bk-fix bk-explain">
            <p><?= e(t('check.ib_vs_archive.why')) ?></p>
            <a class="btn btn-primary btn-sm" href="<?= e(url('bokslut/opening')) ?>"><?= e(t('closing.ib_from_archive')) ?></a>
          </div>
        <?php elseif ($c['fix'] === 'dispose_result' && $w && !$closed): ?>
          <form method="post" action="<?= e(url('bokslut/voucher')) ?>" class="bk-fix"><?= csrf_field() ?><input type="hidden" name="kind" value="dispose"><button class="btn btn-ghost btn-sm"><?= e(t('check.fix_dispose')) ?></button></form>
        <?php elseif ($c['key'] === 'no_previous'): ?>
          <a class="btn btn-ghost btn-sm bk-fix" href="<?= e(url('bokslut/archive')) ?>"><?= e(t('closing.upload_previous')) ?></a>
        <?php elseif ($c['key'] === 'drafts' && $c['level'] !== 'ok'): ?>
          <a class="btn btn-ghost btn-sm bk-fix" href="<?= e(url('vouchers', ['status' => 'draft'])) ?>"><?= e(t('check.show_drafts')) ?></a>
        <?php elseif ($c['key'] === 'tax_booked' && $c['level'] !== 'ok'): ?>
          <a class="btn btn-ghost btn-sm bk-fix" href="<?= e(url('bokslut/tax')) ?>"><?= e(t('closing.step_entries')) ?> →</a>
        <?php endif; ?>
      </div>
    </li>
  <?php endforeach; ?>
  </ul>
</section>

<div class="grid-2">
  <section class="card">
    <h2><?= e(t('closing.submit_title')) ?></h2>
    <ul class="bk-submit">
      <li><strong>Skatteverket · INK2</strong><span><?= e(t('closing.submit_skv')) ?></span></li>
      <li><strong>Bolagsverket · <?= e(t('closing.annual_report')) ?></strong><span><?= e(t('closing.submit_bv')) ?></span></li>
    </ul>
  </section>
  <section class="card" id="close">
    <h2><?= e(t('closing.step_close')) ?></h2>
    <?php if ($closed): ?>
      <p class="muted"><?= e(t('closing.closed_info')) ?></p>
    <?php else: ?>
      <p class="muted"><?= e(t('closing.close_info')) ?></p>
      <?php if ($owner): ?>
      <form method="post" action="<?= e(url('bokslut/close')) ?>" data-confirm="<?= e(t('closing.close_confirm')) ?>"><?= csrf_field() ?>
        <button class="btn btn-ghost btn-danger-text"<?= $check['errors'] ? ' disabled title="' . e(t('closing.close_blocked')) . '"' : '' ?>>🔒 <?= e(t('closing.close_btn')) ?></button>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
