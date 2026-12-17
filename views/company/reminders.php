<?php
$title = t('rem.title');
$chk = fn (string $f) => !empty($s[$f]) ? 'checked' : '';
?>
<div class="page-head"><div><h1><?= e(t('rem.title')) ?></h1><p class="muted"><?= e(t('rem.sub')) ?></p></div></div>

<?php if (!$s['saved']): ?>
  <div class="card"><p><strong><?= e(t('rem.not_saved_title')) ?></strong> <?= e(t('rem.not_saved')) ?></p></div>
<?php endif; ?>
<?php if (!$mailOn || !$cronOn): ?>
  <div class="card"><p class="muted small">
    <?php if (!$mailOn): ?><?= e(t('rem.mail_off')) ?> <?php endif; ?>
    <?php if (!$cronOn): ?><?= e(t('rem.cron_off')) ?><?php endif; ?>
  </p></div>
<?php endif; ?>

<div class="grid-2 grid-2-wide">
  <section class="card">
    <form method="post" action="<?= e(url('company/reminders')) ?>" class="stack">
      <?= csrf_field() ?>
      <h2><?= e(t('rem.deadlines')) ?></h2>
      <p class="muted small"><?= e(t('rem.deadlines_desc')) ?></p>
      <label class="check"><input type="checkbox" name="remind_vat" value="1" <?= $chk('remind_vat') ?>><span><?= e(t('rem.opt_vat')) ?></span></label>
      <label class="check"><input type="checkbox" name="remind_agi" value="1" <?= $chk('remind_agi') ?>><span><?= e(t('rem.opt_agi')) ?></span></label>
      <label class="check"><input type="checkbox" name="remind_ink2" value="1" <?= $chk('remind_ink2') ?>><span><?= e(t('rem.opt_ink2')) ?></span></label>
      <label class="check"><input type="checkbox" name="remind_annual_report" value="1" <?= $chk('remind_annual_report') ?>><span><?= e(t('rem.opt_annual_report')) ?></span></label>
      <?php if (($tenant['legal_form'] ?? 'AB') !== 'AB'): ?><p class="muted small"><?= e(t('rem.only_ab')) ?></p><?php endif; ?>
      <label class="field"><span><?= e(t('rem.email')) ?></span><input type="email" name="email" value="<?= e($s['email']) ?>" placeholder="<?= e($tenant['email']) ?>"></label>
      <label class="field"><span><?= e(t('rem.phone')) ?></span><input type="tel" name="phone" value="<?= e($s['phone']) ?>" placeholder="070-123 45 67"></label>
      <label class="check"><input type="checkbox" name="deadline_sms" value="1" <?= $chk('deadline_sms') ?> <?= $smsOn ? '' : 'disabled' ?>><span><?= e(t('rem.opt_deadline_sms')) ?></span></label>

      <h2><?= e(t('rem.customers')) ?></h2>
      <p class="muted small"><?= e(t('rem.customers_desc')) ?></p>
      <label class="check"><input type="checkbox" name="customer_reminders" value="1" <?= $chk('customer_reminders') ?>><span><?= e(t('rem.opt_customers')) ?></span></label>
      <label class="field"><span><?= e(t('rem.customer_days')) ?></span><input type="number" name="customer_reminder_days" min="1" max="60" value="<?= (int) $s['customer_reminder_days'] ?>"></label>
      <label class="check"><input type="checkbox" name="customer_reminder_sms" value="1" <?= $chk('customer_reminder_sms') ?> <?= $smsOn ? '' : 'disabled' ?>><span><?= e(t('rem.opt_customer_sms')) ?></span></label>
      <?php if (!$smsOn): ?><p class="muted small"><?= e(t('rem.sms_off')) ?></p><?php endif; ?>
      <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
    </form>
  </section>

  <aside class="stack">
    <section class="card">
      <h3><?= e(t('rem.open_deadlines')) ?></h3>
      <?php if (!$open): ?><p class="muted small"><?= e(t('rem.none_open')) ?></p><?php endif; ?>
      <ul class="list">
        <?php foreach ($open as $d): ?>
          <li>
            <span class="list-main"><?= e($d['label']) ?><br><span class="muted small"><?= e($d['due']) ?> · <?= e($d['days_left'] < 0 ? t('rem.days_late', ['n' => -$d['days_left']]) : t('rem.days_left', ['n' => $d['days_left']])) ?></span></span>
            <form method="post" action="<?= e(url('deadlines/done')) ?>" data-confirm="<?= e(t('rem.confirm_done')) ?>"><?= csrf_field() ?><input type="hidden" name="ref" value="<?= e($d['ref']) ?>"><button class="btn btn-ghost btn-sm"><?= e(t('rem.done')) ?></button></form>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <section class="card">
      <h3><?= e(t('rem.recent')) ?></h3>
      <?php if (!$recent): ?><p class="muted small"><?= e(t('rem.none_sent')) ?></p><?php else: ?>
      <table class="table table-compact">
        <?php foreach ($recent as $x): ?>
          <tr title="<?= e($x['recipient'] . ($x['result'] !== '' && $x['result'] !== 'sending' ? ' · ' . $x['result'] : '')) ?>">
            <td class="small mono"><?= e(substr((string) $x['sent_at'], 0, 10)) ?></td>
            <td class="small"><?= e(App\Services\ReminderService::refLabel((int) $tenant['id'], $x['ref'])) ?><br><span class="muted"><?= e($x['channel'] === 'sms' ? 'SMS' : t('rem.channel_email')) ?></span></td>
            <td class="small right"><?php if ($x['result'] === ''): ?><span class="badge badge-blue"><?= e(t('rem.sent_ok')) ?></span><?php else: ?><span class="badge badge-danger"><?= e($x['result'] === 'sending' ? t('rem.sending') : t('rem.sent_failed')) ?></span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
    </section>
  </aside>
</div>
