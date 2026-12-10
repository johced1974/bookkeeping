<?php
/**
 * HTML invoice e-mail. Table layout and inline styles only, so it renders the same in Outlook, Gmail and Apple Mail.
 * @var array $inv @var array $tenant @var string[] $message @var string $link @var string $pixel @var bool $logo @var array $pay
 */
use App\Core\Money;
$credit = $inv['kind'] === 'credit';
$font = "font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
$amount = Money::format(abs((int) $inv['total_ore'])) . ' ' . $inv['currency'];
$overdue = !$credit && $inv['due_date'] < date('Y-m-d');
$addr = implode(', ', array_filter([$tenant['address_line1'], trim($tenant['postal_code'] . ' ' . $tenant['city'])]));
$rows = [[t('email.number'), (string) $inv['number']], [t('email.date'), $inv['invoice_date']]];
if (!$credit) {
    $rows[] = [t('email.due'), $inv['due_date']];
    foreach ($pay as [$label, $value]) {
        $rows[] = [$label, $value];
    }
    if ($inv['ocr']) {
        $rows[] = [t('email.ocr'), $inv['ocr']];
    }
}
?><!DOCTYPE html>
<html lang="<?= e($inv['language'] ?: 'sv') ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title><?= e(t($credit ? 'email.title_credit' : 'email.title', ['number' => $inv['number']])) ?></title></head>
<body style="margin:0;padding:0;background:#eef1f7;-webkit-text-size-adjust:100%">
<div style="display:none;max-height:0;overflow:hidden;opacity:0"><?= e(t($credit ? 'email.preheader_credit' : 'email.preheader', ['company' => $tenant['name'], 'amount' => $amount, 'due' => $inv['due_date']])) ?></div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef1f7;background-image:linear-gradient(180deg,#e0e7ff 0,#eef1f7 260px)">
<tr><td align="center" style="padding:32px 14px">
  <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px">
    <?php if (!empty($tenant['is_test'])): ?>
    <tr><td style="<?= $font ?>padding:0 0 12px;text-align:center"><span style="display:inline-block;background:#f59e0b;color:#ffffff;font-size:11px;font-weight:700;letter-spacing:1px;padding:4px 12px;border-radius:99px"><?= e(t('inv.pdf_test')) ?></span></td></tr>
    <?php endif; ?>
    <tr><td style="background:#ffffff;border-radius:18px;box-shadow:0 12px 40px rgba(30,41,59,.12);overflow:hidden">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr><td style="height:6px;background:#6366f1;background-image:linear-gradient(90deg,#4f46e5,#8b5cf6,#ec4899);font-size:0;line-height:0;border-radius:18px 18px 0 0">&nbsp;</td></tr>
        <!-- header -->
        <tr><td style="padding:28px 36px 8px">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>
            <td style="<?= $font ?>vertical-align:middle">
              <?php if ($logo): ?><img src="cid:company-logo" alt="<?= e($tenant['name']) ?>" style="display:block;max-height:52px;max-width:220px;border:0"><?php else: ?><span style="font-size:19px;font-weight:700;color:#0f172a"><?= e($tenant['name']) ?></span><?php endif; ?>
            </td>
            <td align="right" style="<?= $font ?>vertical-align:middle"><span style="display:inline-block;background:#eef2ff;color:#4338ca;font-size:12px;font-weight:700;letter-spacing:.4px;padding:6px 12px;border-radius:99px"><?= e(t($credit ? 'email.title_credit' : 'email.title', ['number' => $inv['number']])) ?></span></td>
          </tr></table>
        </td></tr>
        <!-- amount hero -->
        <tr><td style="padding:18px 36px 4px">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#4f46e5;background-image:linear-gradient(135deg,#4338ca 0%,#6d28d9 60%,#9333ea 100%);border-radius:14px">
            <tr><td style="<?= $font ?>padding:22px 24px;color:#ffffff">
              <div style="font-size:12px;letter-spacing:1.2px;text-transform:uppercase;opacity:.85"><?= e(t($credit ? 'email.credited' : 'email.amount_due')) ?></div>
              <div style="font-size:32px;font-weight:800;letter-spacing:-.5px;margin-top:4px"><?= e($amount) ?></div>
              <?php if (!$credit): ?><div style="font-size:14px;margin-top:6px;opacity:.95"><?= e(t('email.due_line', ['date' => $inv['due_date']])) ?><?= $overdue ? ' · <b>' . e(t('inv.status_overdue')) . '</b>' : '' ?></div><?php endif; ?>
            </td></tr>
          </table>
        </td></tr>
        <!-- message -->
        <tr><td style="<?= $font ?>padding:22px 36px 4px;font-size:15px;line-height:1.6;color:#334155">
          <?php foreach ($message as $line): ?><?= $line === '' ? '<div style="height:10px;line-height:10px">&nbsp;</div>' : '<div>' . $line . '</div>' ?><?php endforeach; ?>
        </td></tr>
        <!-- button -->
        <tr><td align="center" style="padding:22px 36px 6px">
          <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
            <td align="center" bgcolor="#4f46e5" style="border-radius:12px;background:#4f46e5;background-image:linear-gradient(135deg,#4f46e5,#7c3aed);box-shadow:0 8px 20px rgba(79,70,229,.35)">
              <a href="<?= e($link) ?>" style="<?= $font ?>display:inline-block;padding:15px 34px;font-size:16px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:12px"><?= e(t($credit ? 'email.button_credit' : 'email.button')) ?> &rarr;</a>
            </td>
          </tr></table>
          <div style="<?= $font ?>font-size:12px;color:#94a3b8;margin-top:10px"><?= e(t('email.button_hint')) ?></div>
        </td></tr>
        <!-- details -->
        <tr><td style="padding:20px 36px 30px">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc">
            <?php foreach ($rows as $i => [$k, $v]): ?>
            <tr>
              <td style="<?= $font ?>padding:11px 16px;font-size:13px;color:#64748b;<?= $i ? 'border-top:1px solid #e2e8f0;' : '' ?>"><?= e($k) ?></td>
              <td align="right" style="<?= $font ?>padding:11px 16px;font-size:14px;font-weight:700;color:#0f172a;<?= $i ? 'border-top:1px solid #e2e8f0;' : '' ?>"><?= e($v) ?></td>
            </tr>
            <?php endforeach; ?>
          </table>
        </td></tr>
      </table>
    </td></tr>
    <!-- footer -->
    <tr><td style="<?= $font ?>padding:22px 20px 6px;text-align:center;font-size:12px;line-height:1.6;color:#64748b">
      <b style="color:#334155"><?= e($tenant['name']) ?></b><?= $addr !== '' ? ' · ' . e($addr) : '' ?><br>
      <?= e(implode(' · ', array_filter([$tenant['org_nr'] ? t('inv.pdf_org_nr') . ' ' . $tenant['org_nr'] : '', $tenant['vat_number'] ? t('inv.pdf_vat_no') . ' ' . $tenant['vat_number'] : '', $tenant['f_skatt'] ? t('inv.pdf_f_skatt') : '']))) ?><br>
      <?php if ($tenant['email']): ?><a href="mailto:<?= e($tenant['email']) ?>" style="color:#4f46e5;text-decoration:none"><?= e($tenant['email']) ?></a><?php endif; ?><?= $tenant['phone'] ? ' · ' . e($tenant['phone']) : '' ?>
    </td></tr>
    <tr><td style="<?= $font ?>padding:4px 20px 0;text-align:center;font-size:11px;color:#94a3b8"><?= e(t('email.reply_hint')) ?></td></tr>
  </table>
</td></tr>
</table>
<img src="<?= e($pixel) ?>" width="1" height="1" alt="" style="display:block;border:0;width:1px;height:1px">
</body></html>
