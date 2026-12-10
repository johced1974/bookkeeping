<?php
use App\Services\InvoiceService;
$isCredit = $inv['kind'] === 'credit';
$title = ($isCredit ? t('inv.credit') : t('inv.invoice')) . ' ' . $inv['number'];
$w = App\Core\Tenant::canWrite() && $inv['status'] !== 'draft';
$remaining = InvoiceService::remaining($inv);
$overdue = InvoiceService::isOverdue($inv);
$vl = fn ($id) => isset($vouchers[(int) $id]) && $vouchers[(int) $id] ? (\App\Core\Tenant::hasModule('bookkeeping') ? '<a class="link vnum" href="' . e(url('vouchers/' . $id)) . '">' . e($vouchers[(int) $id]['series'] . $vouchers[(int) $id]['number']) . '</a>' : '<span class="vnum">' . e($vouchers[(int) $id]['series'] . $vouchers[(int) $id]['number']) . '</span>') : '';
$fullyCredited = (bool) array_filter($credits, fn ($c) => $c['status'] !== 'draft') && $inv['status'] === 'paid';
?>
<link rel="stylesheet" href="<?= e(asset('invoicing.css')) ?>">
<div class="page-head">
  <div>
    <div class="crumbs"><a href="<?= e(url('invoices')) ?>"><?= e(t('nav.invoices')) ?></a> /</div>
    <h1><?= e($title) ?>
      <?php if ($inv['status'] === 'draft'): ?><span class="badge badge-draft"><?= e(t('inv.status_draft')) ?></span>
      <?php elseif ($inv['status'] === 'paid'): ?><span class="badge badge-ok"><?= e(t('inv.status_paid')) ?></span>
      <?php elseif ($overdue): ?><span class="badge badge-danger"><?= e(t('inv.status_overdue')) ?></span>
      <?php else: ?><span class="badge badge-warn"><?= e(t('inv.status_issued')) ?></span><?php endif; ?>
      <?php if ($credits && !$isCredit && array_filter($credits, fn ($c) => $c['status'] !== 'draft')): ?><span class="badge badge-violet"><?= e(t('inv.status_credited')) ?></span><?php endif; ?>
    </h1>
    <p class="muted"><?= e($inv['customer_name']) ?> · <?= e($inv['invoice_date']) ?><?php if ($inv['sent_at']): ?> · ✉ <?= e(t('inv.sent')) ?> <?= e(substr((string) $inv['sent_at'], 0, 10)) ?> (<?= e($inv['sent_to']) ?>)<?php endif; ?></p>
  </div>
  <div class="actions">
    <a class="btn btn-ghost" href="<?= e(url('invoices/' . $inv['id'] . '/pdf', ['download' => 1])) ?>">⬇ <?= e(t('inv.download_pdf')) ?></a>
    <?php if ($w): ?><button class="btn btn-primary" data-open="#email-dialog">✉ <?= e(t('inv.send_email')) ?></button><?php endif; ?>
  </div>
</div>
<?php if ($creditOf): ?><div class="flash flash-info"><?= e(t('inv.credit_of')) ?> <a class="link" href="<?= e(url('invoices/' . $creditOf['id'])) ?>"><?= e($creditOf['number']) ?></a></div><?php endif; ?>

<div class="inv-grid">
  <div class="inv-main">
    <section class="card inv-pdf-card">
      <iframe class="inv-pdf" src="<?= e(url('invoices/' . $inv['id'] . '/preview')) ?>" title="<?= e($title) ?>"></iframe>
    </section>
  </div>
  <aside class="inv-side">
    <section class="card inv-totals">
      <div class="tot-row"><span><?= e(t('inv.total')) ?></span><span class="mono strong"><?= e(money((int) $inv['total_ore'])) ?> <?= e($inv['currency']) ?></span></div>
      <div class="tot-row"><span><?= e(t('inv.paid')) ?></span><span class="mono"><?= e(money((int) $inv['paid_ore'])) ?></span></div>
      <?php if (!$isCredit): ?><div class="tot-row"><span><?= e(t('inv.due')) ?></span><span class="<?= $overdue ? 'neg strong' : '' ?>"><?= e($inv['due_date']) ?></span></div><?php endif; ?>
      <div class="tot-row"><span>OCR</span><span class="mono"><?= e($inv['ocr']) ?></span></div>
      <div class="tot-row tot-total"><span><?= e(t('inv.remaining')) ?></span><span class="mono"><?= e(money($remaining)) ?></span></div>
    </section>
    <?php if ($w): ?>
    <section class="card inv-actions">
      <?php if ($inv['status'] === 'issued'): ?><button class="btn btn-primary btn-block" data-open="#payment-dialog">＋ <?= e(t($isCredit ? 'inv.register_refund' : 'inv.register_payment')) ?></button><?php endif; ?>
      <?php if ($inv['status'] === 'issued' && !$isCredit && App\Core\Tenant::hasModule('bookkeeping') && App\Core\Tenant::canWrite()): ?><button type="button" class="btn btn-ghost btn-block" data-link-inv="<?= (int) $inv['id'] ?>" data-link-label="<?= e('Faktura ' . $inv['number'] . ' ' . $inv['customer_name']) ?>">🔗 <?= e(t('link.btn_link_booked')) ?></button><?php endif; ?>
      <?php if (!$inv['sent_at']): ?><form method="post" action="<?= e(url('invoices/' . $inv['id'] . '/mark-sent')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-block"><?= e(t('inv.mark_sent')) ?></button></form><?php endif; ?>
      <?php if (!$isCredit && !$fullyCredited): ?><form method="post" action="<?= e(url('invoices/' . $inv['id'] . '/credit')) ?>" data-confirm="<?= e(t('inv.credit_confirm')) ?>"><?= csrf_field() ?><button class="btn btn-ghost btn-block">↩ <?= e(t('inv.create_credit')) ?></button></form><?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="card">
      <h3><?= e(t('inv.delivery_title')) ?></h3>
      <?php if ($inv['public_token']): $plink = App\Services\InvoiceService::publicUrl($inv); ?>
        <div class="plink"><span class="muted small"><?= e(t('inv.public_link')) ?></span><div class="plink-row"><code data-copy-src><?= e($plink) ?></code><button type="button" class="btn btn-ghost btn-sm" data-copy>⧉</button></div></div>
      <?php endif; ?>
      <ul class="inv-list deliv-list">
        <?php foreach ($events as $ev): $auto = in_array($ev['event'], ['viewed', 'downloaded', 'email_opened'], true) && App\Services\InvoiceService::looksAutomated((string) $ev['user_agent']); ?>
          <li class="ev-<?= e($ev['event']) ?><?= $auto ? ' ev-auto' : '' ?>"><span><span class="ev-dot"></span><?= e(t('inv.ev_' . $ev['event'])) ?><?php if ($ev['event'] === 'emailed'): ?><small class="muted block"><?= e($ev['detail']) ?></small><?php endif; ?><?php if ($auto): ?><small class="muted block"><?= e(t('inv.ev_auto')) ?></small><?php endif; ?></span><span class="muted small nowrap" title="<?= e($ev['ip'] . ' · ' . $ev['user_agent']) ?>"><?= e(substr((string) $ev['created_at'], 0, 16)) ?></span></li>
        <?php endforeach; ?>
        <?php if (!$events): ?><li class="muted small"><?= e(t('inv.delivery_none')) ?></li><?php endif; ?>
      </ul>
      <p class="muted small"><?= e(t('inv.delivery_hint')) ?></p>
    </section>
    <section class="card">
      <h3><?= e(t('inv.booking')) ?></h3>
      <ul class="inv-list">
        <?php if ($inv['voucher_id']): ?><li><span><?= e(t('inv.invoice')) ?> <?= e($inv['invoice_date']) ?></span><?= $vl($inv['voucher_id']) ?></li><?php elseif ($cash): ?><li class="muted small"><?= e(t('inv.booking_hint_cash')) ?></li><?php endif; ?>
        <?php foreach ($inv['payments'] as $p): ?>
          <li><span><?= e($p['pay_date']) ?> · <?= $p['account_number'] ? e(t('inv.paid')) : e(t('inv.offset')) ?> <span class="mono"><?= e(money((int) $p['amount_ore'])) ?></span><?php if ($p['note']): ?><small class="muted block"><?= e($p['note']) ?></small><?php endif; ?></span><?= $p['voucher_id'] ? $vl($p['voucher_id']) : '' ?></li>
        <?php endforeach; ?>
        <?php if (!$inv['payments']): ?><li class="muted small"><?= e(t('inv.no_payments')) ?></li><?php endif; ?>
      </ul>
      <?php if ($credits): ?><h3><?= e(t('inv.credits')) ?></h3><ul class="inv-list"><?php foreach ($credits as $c): ?><li><a class="link" href="<?= e(url('invoices/' . $c['id'])) ?>"><?= e($c['number'] ?: t('inv.status_draft')) ?></a><span class="mono"><?= e(money((int) $c['total_ore'])) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
    <section class="card">
      <h3><?= e(t('inv.history')) ?></h3>
      <ul class="inv-list small">
        <?php foreach ($history as $h): ?><li><span><?= e(t('inv.audit_' . $h['action'])) ?><small class="muted block"><?= e($h['user_name'] ?? '') ?></small></span><span class="muted"><?= e(substr((string) $h['created_at'], 0, 16)) ?></span></li><?php endforeach; ?>
      </ul>
    </section>
  </aside>
</div>

<?php if ($w && $inv['status'] === 'issued'): ?>
<dialog id="payment-dialog" class="dialog">
  <form method="post" action="<?= e(url('invoices/' . $inv['id'] . '/payment')) ?>" class="stack">
    <?= csrf_field() ?>
    <h2><?= e(t($isCredit ? 'inv.register_refund' : 'inv.register_payment')) ?></h2>
    <div class="row-2">
      <label class="field"><span><?= e(t('inv.pay_date')) ?></span><input type="date" name="date" value="<?= e(date('Y-m-d')) ?>" required></label>
      <label class="field"><span><?= e(t('inv.pay_amount')) ?></span><input name="amount" inputmode="decimal" value="<?= e(money(abs($remaining))) ?>" required></label>
      <label class="field"><span><?= e(t('inv.pay_account')) ?></span><input name="account" inputmode="numeric" value="<?= (int) $settings['bank_account'] ?>"></label>
      <label class="field"><span><?= e(t('inv.pay_note')) ?></span><input name="note" maxlength="255"></label>
    </div>
    <p class="muted small"><?= e(t($cash ? 'inv.booking_hint_cash' : 'inv.booking_hint')) ?></p>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
<?php if ($w): ?>
<dialog id="email-dialog" class="dialog dialog-wide">
  <form method="post" action="<?= e(url('invoices/' . $inv['id'] . '/email')) ?>" class="stack">
    <?= csrf_field() ?>
    <h2><?= e(t('inv.send_email')) ?></h2>
    <?php if (!$mailEnabled): ?><div class="flash flash-warn small"><?= e(t('inv.mail_off')) ?></div><?php endif; ?>
    <label class="field"><span><?= e(t('inv.email_to')) ?></span><input name="to" value="<?= e($email['to']) ?>" required><small class="muted"><?= e(t('inv.email_to_help')) ?></small></label>
    <label class="field"><span><?= e(t('inv.email_subject')) ?></span><input name="subject" value="<?= e($email['subject']) ?>" maxlength="255"></label>
    <label class="field"><span><?= e(t('inv.email_body')) ?></span><textarea name="body" rows="10"><?= e($email['body']) ?></textarea></label>
    <label class="check"><input type="checkbox" name="attach_pdf" value="1" <?= !empty($email['attach_pdf']) ? 'checked' : '' ?>><span><?= e(t('inv.attach_pdf', ['file' => App\Services\InvoicePdfService::filename($inv)])) ?><small class="muted block"><?= e(t('inv.attach_pdf_help')) ?></small></span></label>
    <div class="dialog-actions"><button type="button" class="btn btn-ghost" data-close><?= e(t('common.cancel')) ?></button><button class="btn btn-primary" <?= $mailEnabled ? '' : 'disabled' ?>>✉ <?= e(t('inv.email_send')) ?></button></div>
  </form>
</dialog>
<?php endif; ?>
<?php if ($inv['status'] === 'issued' && App\Core\Tenant::hasModule('bookkeeping')) { echo '<link rel="stylesheet" href="' . e(asset('supplier.css')) . '">'; require dirname(__DIR__) . '/links/_dialog.php'; } ?>
