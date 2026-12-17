<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Db;
use App\Core\I18n;
use App\Core\Money;

/**
 * Reminders, run once a day (cron: /cron/reminders, or php bin/reminders.php):
 *  1. Filing deadlines (DeadlineService) to the company: e-mail, and SMS if turned on,
 *     7 days before and the day before, until the deadline is done.
 *  2. Payment reminders to customers for overdue invoices: e-mail, and SMS if turned on.
 *
 * Only companies that have saved their reminder settings get anything sent (opt-in), and
 * customer reminders are off until the company turns them on: switching them on for a company
 * with old unpaid invoices would otherwise send a batch of e-mails to its customers at once.
 * bookkeeping_reminders_sent has a unique key per deadline/invoice, step and channel, so a run
 * that is repeated or overlaps never sends the same reminder twice.
 */
final class ReminderService
{
    /** Invoices overdue longer than this get no reminder: switching reminders on should not dig up very old debts. */
    private const MAX_OVERDUE_DAYS = 120;

    private static string $runDate = '';

    public static function settings(int $tenantId): array
    {
        $row = Db::one('SELECT * FROM bookkeeping_reminder_settings WHERE tenant_id = ?', [$tenantId]);
        $t = Db::one('SELECT email, phone, legal_form FROM bookkeeping_tenants WHERE id = ?', [$tenantId]) ?? [];
        return ($row ?? [
            'email' => (string) ($t['email'] ?? ''), 'phone' => (string) ($t['phone'] ?? ''),
            'remind_vat' => 1, 'remind_agi' => 0,
            'remind_ink2' => ($t['legal_form'] ?? 'AB') === 'AB' ? 1 : 0,
            'remind_annual_report' => ($t['legal_form'] ?? 'AB') === 'AB' ? 1 : 0,
            'deadline_sms' => 0, 'customer_reminders' => 0, 'customer_reminder_days' => 7, 'customer_reminder_sms' => 0,
        ]) + ['saved' => $row !== null];
    }

    public static function saveSettings(int $tenantId, array $in): void
    {
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \App\Core\ValidationException('rem.error_email');
        }
        $phone = trim((string) ($in['phone'] ?? ''));
        if ($phone !== '' && SmsService::normalize($phone) === '') {
            throw new \App\Core\ValidationException('rem.error_phone');
        }
        $data = [
            'email' => $email, 'phone' => $phone,
            'customer_reminder_days' => max(1, min(60, (int) ($in['customer_reminder_days'] ?? 7))),
        ];
        foreach (['remind_vat', 'remind_agi', 'remind_ink2', 'remind_annual_report', 'deadline_sms', 'customer_reminders', 'customer_reminder_sms'] as $f) {
            $data[$f] = empty($in[$f]) ? 0 : 1;
        }
        $before = Db::one('SELECT * FROM bookkeeping_reminder_settings WHERE tenant_id = ?', [$tenantId]);
        if ($before) {
            Db::update('bookkeeping_reminder_settings', $data, ['tenant_id' => $tenantId]);
        } else {
            Db::insert('bookkeeping_reminder_settings', $data + ['tenant_id' => $tenantId]);
        }
        Audit::log($tenantId, 'reminder_settings', $tenantId, 'updated', $before, $data);
    }

    /** kind => on/off, for DeadlineService::upcoming(). */
    private static function enabledKinds(array $s): array
    {
        return ['vat' => (bool) $s['remind_vat'], 'agi' => (bool) $s['remind_agi'], 'ink2' => (bool) $s['remind_ink2'], 'annual_report' => (bool) $s['remind_annual_report']];
    }

    /**
     * Open deadlines for a company: upcoming or late, not done. Each gets days_left, label and url.
     * Done = marked done by hand, or: VAT period settled in the app, INK2 closing marked as filed.
     */
    public static function openDeadlines(int $tenantId, string $today, ?array $settings = null): array
    {
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        if (!$tenant) {
            return [];
        }
        $s = $settings ?? self::settings($tenantId);
        $years = Db::all('SELECT id, start_date, end_date FROM bookkeeping_fiscal_years WHERE tenant_id = ? ORDER BY start_date', [$tenantId]);
        $done = array_flip(array_column(Db::all('SELECT ref FROM bookkeeping_deadline_done WHERE tenant_id = ?', [$tenantId]), 'ref'));
        $out = [];
        foreach (DeadlineService::upcoming($tenant, $years, $today, self::enabledKinds($s)) as $d) {
            if (isset($done[$d['ref']]) || self::doneInBooks($tenantId, $d, $years)) {
                continue;
            }
            $d['days_left'] = DeadlineService::daysLeft($today, $d['due']);
            $d['label'] = self::label($d, (string) $tenant['vat_period']);
            $d['url'] = self::link($d);
            $out[] = $d;
        }
        return $out;
    }

    private static function doneInBooks(int $tenantId, array $d, array $years): bool
    {
        if ($d['kind'] === 'vat') {
            return VatReportService::existingReturn($tenantId, $d['period_start'], $d['period_end']) !== null;
        }
        if ($d['kind'] === 'ink2') {
            foreach ($years as $y) {
                if ($y['end_date'] === $d['period_end']) {
                    return (bool) Db::value("SELECT COUNT(*) FROM bookkeeping_closings WHERE tenant_id = ? AND fiscal_year_id = ? AND status = 'filed'", [$tenantId, $y['id']]);
                }
            }
        }
        return false;
    }

    public static function label(array $d, string $vatPeriod): string
    {
        return match ($d['kind']) {
            'vat' => t('rem.kind_vat', ['period' => VatPeriodLabel::label($d['period_start'], $d['period_end'], $vatPeriod)]),
            'agi' => t('rem.kind_agi', ['month' => substr($d['period_start'], 0, 7)]),
            'ink2' => t('rem.kind_ink2', ['from' => $d['period_start'], 'to' => $d['period_end']]),
            default => t('rem.kind_annual_report', ['from' => $d['period_start'], 'to' => $d['period_end']]),
        };
    }

    /** Where in the app the work is done (relative path), or '' when it is done outside the app. */
    private static function link(array $d): string
    {
        if ($d['kind'] === 'vat') {
            return 'reports/vat?' . http_build_query(['from' => $d['period_start'], 'to' => $d['period_end']]);
        }
        return in_array($d['kind'], ['ink2', 'annual_report'], true) ? 'bokslut' : '';
    }

    public static function markDone(int $tenantId, string $ref, ?int $userId): void
    {
        if (!preg_match('/^(vat|agi|ink2|ar):[0-9:-]+$/', $ref)) {
            throw new \App\Core\ValidationException('rem.error_ref');
        }
        Db::run('INSERT IGNORE INTO bookkeeping_deadline_done (tenant_id, ref, done_by) VALUES (?, ?, ?)', [$tenantId, $ref, $userId]);
        Audit::log($tenantId, 'deadline', 0, 'done', null, ['ref' => $ref]);
    }

    /**
     * 7 days before (from 7 down to 2 days left), the day before (1 or 0 days left), and once more
     * in the week after if it was missed. Null = nothing to send today.
     */
    public static function deadlineStep(int $daysLeft): ?string
    {
        return match (true) {
            $daysLeft >= 2 && $daysLeft <= 7 => 'd7',
            $daysLeft >= 0 && $daysLeft <= 1 => 'd1',
            $daysLeft >= -7 && $daysLeft <= -1 => 'late',
            default => null,
        };
    }

    /**
     * The daily run for every company that has saved its settings.
     * $mail(to, subject, text, fromName, replyTo) and $sms(phone, text) can be replaced in tests; they return '' or an error.
     * @return array{deadlines:int, customers:int, errors:int}
     */
    public static function run(string $today, ?callable $mail = null, ?callable $sms = null): array
    {
        $mail ??= static function (string $to, string $subject, string $text, string $fromName = '', string $replyTo = ''): string {
            try {
                MailService::send([$to], $subject, $text, [], $fromName, $replyTo);
                return '';
            } catch (\Throwable $e) {
                return mb_substr($e->getMessage(), 0, 200);
            }
        };
        $sms ??= static fn (string $phone, string $text): string => SmsService::send($phone, $text);
        self::$runDate = $today;
        $prevLocale = I18n::locale();
        I18n::setLocale('sv');
        $stats = ['deadlines' => 0, 'customers' => 0, 'errors' => 0];
        $tenants = Db::all(
            "SELECT t.id, t.name, t.email AS company_email FROM bookkeeping_reminder_settings s
             JOIN bookkeeping_tenants t ON t.id = s.tenant_id WHERE t.status = 'active' ORDER BY t.id"
        );
        foreach ($tenants as $t) {
            $tid = (int) $t['id'];
            $s = self::settings($tid);
            try {
                self::runDeadlines($tid, $t, $s, $today, $mail, $sms, $stats);
                if ($s['customer_reminders']) {
                    self::runCustomers($tid, $t, $s, $today, $mail, $sms, $stats);
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                error_log("[bookkeeping] reminders tenant $tid: " . $e->getMessage());
            }
        }
        I18n::setLocale($prevLocale);
        return $stats;
    }

    private static function runDeadlines(int $tid, array $t, array $s, string $today, callable $mail, callable $sms, array &$stats): void
    {
        $email = $s['email'] !== '' ? $s['email'] : (string) $t['company_email'];
        $appUrl = rtrim((string) App::config('app_url', ''), '/');
        foreach (self::openDeadlines($tid, $today, $s) as $d) {
            $step = self::deadlineStep($d['days_left']);
            if ($step === null) {
                continue;
            }
            $due = $d['due'];
            $late = $step === 'late';
            $when = $d['days_left'] === 0 ? t('rem.today') : ($d['days_left'] === 1 ? t('rem.tomorrow') : t('rem.in_days', ['n' => $d['days_left']]));
            $link = $d['url'] !== '' ? "$appUrl/{$d['url']}" : '';
            if ($email !== '' && self::claim($tid, $d['ref'], $step, 'email', $email)) {
                $text = t($late ? 'rem.deadline_mail_body_late' : 'rem.deadline_mail_body', ['company' => $t['name'], 'what' => $d['label'], 'due' => $due, 'when' => $when])
                    . ($link !== '' ? "\n\n" . t('rem.open_in_app') . ": $link" : '')
                    . "\n\n" . t('rem.mark_done_hint', ['url' => "$appUrl/"])
                    . "\n\n" . t('rem.mail_footer', ['url' => "$appUrl/company/reminders"]);
                self::record($tid, $d['ref'], $step, 'email', $mail($email, t($late ? 'rem.deadline_mail_subject_late' : 'rem.deadline_mail_subject', ['what' => $d['label'], 'due' => $due]), $text, 'Cass Bookkeeping', ''), $stats, 'deadlines');
            }
            if ($s['deadline_sms'] && $s['phone'] !== '' && self::claim($tid, $d['ref'], $step, 'sms', $s['phone'])) {
                $text = t($late ? 'rem.deadline_sms_late' : 'rem.deadline_sms', ['company' => $t['name'], 'what' => $d['label'], 'due' => $due, 'when' => $when]);
                self::record($tid, $d['ref'], $step, 'sms', $sms($s['phone'], $text), $stats, 'deadlines');
            }
        }
    }

    private static function runCustomers(int $tid, array $t, array $s, string $today, callable $mail, callable $sms, array &$stats): void
    {
        $days = (int) $s['customer_reminder_days'];
        $latestDue = (new \DateTimeImmutable($today))->modify("-$days days")->format('Y-m-d');
        $oldest = (new \DateTimeImmutable($today))->modify('-' . self::MAX_OVERDUE_DAYS . ' days')->format('Y-m-d');
        $invoices = Db::all(
            "SELECT i.*, c.email AS cust_email, c.phone AS cust_phone FROM bookkeeping_invoices i
             LEFT JOIN bookkeeping_customers c ON c.id = i.customer_id AND c.tenant_id = i.tenant_id
             WHERE i.tenant_id = ? AND i.kind = 'invoice' AND i.status = 'issued' AND i.number IS NOT NULL
               AND i.external_source IS NULL -- created through the API: that system (e.g. the spider CRM) sends its own reminders
               AND i.total_ore - i.paid_ore > 0
               AND i.due_date <= ? AND i.due_date >= ?
             ORDER BY i.due_date, i.id",
            [$tid, $latestDue, $oldest]
        );
        foreach ($invoices as $inv) {
            $ref = 'inv:' . $inv['id'];
            $lang = $inv['language'] === 'en' ? 'en' : 'sv';
            I18n::setLocale($lang);
            $remaining = Money::format((int) $inv['total_ore'] - (int) $inv['paid_ore']) . ' ' . $inv['currency'];
            $link = $inv['public_token'] ? InvoiceService::publicUrl($inv) : '';
            $p = ['company' => $t['name'], 'number' => $inv['number'], 'amount' => $remaining, 'due' => $inv['due_date'], 'ocr' => $inv['ocr'], 'link' => $link];
            $to = $inv['customer_email'] !== '' ? $inv['customer_email'] : (string) ($inv['cust_email'] ?? '');
            $step = $to !== '' ? self::customerStep($tid, $ref, 'email', $today, $days) : null;
            if ($step !== null && self::claim($tid, $ref, $step, 'email', $to)) {
                $body = t('rem.customer_mail_body', $p) . ($link !== '' ? "\n\n" . t('rem.customer_mail_link', $p) : '') . "\n\n" . t('rem.customer_mail_end', $p);
                $replyTo = (string) ($t['company_email'] ?? '');
                self::record($tid, $ref, $step, 'email', $mail($to, t('rem.customer_mail_subject', $p), $body, (string) $t['name'], $replyTo), $stats, 'customers');
            }
            $phone = (string) ($inv['cust_phone'] ?? '');
            $step = $s['customer_reminder_sms'] && $phone !== '' ? self::customerStep($tid, $ref, 'sms', $today, $days) : null;
            if ($step !== null && self::claim($tid, $ref, $step, 'sms', $phone)) {
                self::record($tid, $ref, $step, 'sms', $sms($phone, t('rem.customer_sms', $p)), $stats, 'customers');
            }
            I18n::setLocale('sv');
        }
    }

    /**
     * Which customer reminder is due on this channel: the first, the second (another $days after the first
     * went out on the same channel), or none. Per channel, so a failed e-mail is retried even if the SMS went out.
     */
    private static function customerStep(int $tid, string $ref, string $channel, string $today, int $days): ?string
    {
        $sent = Db::all("SELECT step, sent_at FROM bookkeeping_reminders_sent WHERE tenant_id = ? AND ref = ? AND channel = ? AND result = ''", [$tid, $ref, $channel]);
        $steps = array_column($sent, 'sent_at', 'step');
        if (!isset($steps['r1'])) {
            return 'r1';
        }
        if (isset($steps['r2'])) {
            return null;
        }
        $secondFrom = (new \DateTimeImmutable(substr((string) $steps['r1'], 0, 10)))->modify("+$days days")->format('Y-m-d');
        return $today >= $secondFrom ? 'r2' : null;
    }

    /**
     * Reserves the reminder before sending. False = already sent, or being sent by an overlapping run.
     * A reminder that failed last time (result = the error) is taken again, so it is retried on the next run.
     * MySQL reports 1 row for an insert, 2 for an update and 0 when nothing changed.
     */
    private static function claim(int $tid, string $ref, string $step, string $channel, string $recipient): bool
    {
        return Db::run(
            "INSERT INTO bookkeeping_reminders_sent (tenant_id, ref, step, channel, recipient, result) VALUES (?, ?, ?, ?, ?, 'sending')
             ON DUPLICATE KEY UPDATE recipient = IF(result IN ('', 'sending'), recipient, VALUES(recipient)),
                                     result = IF(result IN ('', 'sending'), result, 'sending')",
            [$tid, $ref, $step, $channel, mb_substr($recipient, 0, 191)]
        )->rowCount() > 0;
    }

    private static function record(int $tid, string $ref, string $step, string $channel, string $error, array &$stats, string $bucket): void
    {
        // The run's date (not the clock's), so the second reminder is counted from the day the first one was due.
        Db::update('bookkeeping_reminders_sent', ['result' => $error === '' ? '' : mb_substr($error, 0, 255), 'sent_at' => self::$runDate . ' ' . date('H:i:s')], ['tenant_id' => $tid, 'ref' => $ref, 'step' => $step, 'channel' => $channel]);
        if ($error === '') {
            $stats[$bucket]++;
        } else {
            $stats['errors']++;
        }
    }

    /** Short readable name for a reminder's ref, for the settings page ("Moms Kv4 2026", "Faktura 1004"). */
    public static function refLabel(int $tenantId, string $ref): string
    {
        $p = explode(':', $ref);
        return match ($p[0]) {
            'vat' => t('rem.short_vat', ['period' => VatPeriodLabel::label($p[1] ?? '', $p[2] ?? '', (string) Db::value('SELECT vat_period FROM bookkeeping_tenants WHERE id = ?', [$tenantId]))]),
            'agi' => t('rem.short_agi', ['month' => $p[1] ?? '']),
            'ink2' => t('rem.short_ink2', ['to' => $p[1] ?? '']),
            'ar' => t('rem.short_annual_report', ['to' => $p[1] ?? '']),
            'inv' => t('rem.short_invoice', ['number' => (string) (Db::value('SELECT number FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tenantId, (int) ($p[1] ?? 0)]) ?: '?')]),
            default => $ref,
        };
    }

    /** Latest reminders for the settings page. */
    public static function recent(int $tenantId, int $limit = 20): array
    {
        return Db::all('SELECT * FROM bookkeeping_reminders_sent WHERE tenant_id = ? ORDER BY sent_at DESC, id DESC LIMIT ' . max(1, $limit), [$tenantId]);
    }
}
