<?php
declare(strict_types=1);

use App\Core\Db;
use App\Services\CustomerService;
use App\Services\InvoiceService;
use App\Services\ReminderService;
use App\Services\SmsService;
use App\Services\VatReportService;

/** Fake senders that remember what was "sent". */
function rem_senders(array &$mails, array &$smses, string $mailError = ''): array
{
    return [
        function (string $to, string $subject, string $text, string $fromName = '', string $replyTo = '') use (&$mails, $mailError) {
            $mails[] = compact('to', 'subject', 'text', 'fromName', 'replyTo');
            return $mailError;
        },
        function (string $phone, string $text) use (&$smses) {
            $smses[] = compact('phone', 'text');
            return '';
        },
    ];
}

test('reminders: deadlines are opt-in, sent 7 days and 1 day before, once, until done', function () {
    $t = make_company(); // quarterly VAT, AB, fiscal year 2026
    $mails = []; $smses = [];
    [$mail, $sms] = rem_senders($mails, $smses);

    assert_eq(['deadlines' => 0, 'customers' => 0, 'errors' => 0], ReminderService::run('2026-05-05', $mail, $sms), 'no settings saved: nothing');
    assert_eq(1, count(ReminderService::openDeadlines($t, '2026-05-05')), 'but the dashboard shows Q1 VAT');

    ReminderService::saveSettings($t, ['email' => 'agare@example.com', 'phone' => '070-123 45 67', 'remind_vat' => '1', 'deadline_sms' => '1']);
    ReminderService::run('2026-05-05', $mail, $sms); // Q1 VAT due 2026-05-12: 7 days left
    assert_eq(1, count($mails), 'd7 e-mail');
    assert_eq('agare@example.com', $mails[0]['to']);
    assert_true(str_contains($mails[0]['subject'], '2026-05-12'), 'subject has the date');
    assert_true(str_contains($mails[0]['text'], '/reports/vat?from=2026-01-01&to=2026-03-31'), 'link to the period');
    assert_eq(1, count($smses), 'd7 SMS');

    ReminderService::run('2026-05-05', $mail, $sms);
    ReminderService::run('2026-05-08', $mail, $sms);
    assert_eq(1, count($mails), 'not again in the same step');

    ReminderService::run('2026-05-11', $mail, $sms);
    assert_eq(2, count($mails), 'd1 the day before');

    ReminderService::run('2026-05-13', $mail, $sms);
    assert_eq(3, count($mails), 'one reminder after a missed deadline');
    assert_true(str_contains($mails[2]['subject'], 'Missad'), 'late subject');
    ReminderService::run('2026-05-14', $mail, $sms);
    ReminderService::run('2026-05-25', $mail, $sms);
    assert_eq(3, count($mails), 'only once');

    // Settling the period counts as done.
    App\Services\VoucherService::createPosted($t, v('2026-02-10', 'Försäljning', [[1930, '1250.00'], [3001, '', '1000.00'], [2611, '', '250.00']]));
    VatReportService::settle($t, '2026-01-01', '2026-03-31', '2026-05-11', false);
    assert_eq([], ReminderService::openDeadlines($t, '2026-05-11'), 'settled = done');

    // Q2 VAT (due 17 Aug) marked done by hand.
    ReminderService::markDone($t, 'vat:2026-04-01:2026-06-30', null);
    ReminderService::run('2026-08-10', $mail, $sms);
    assert_eq(3, count($mails), 'marked done: no reminder');
    assert_throws('rem.error_ref', fn () => ReminderService::markDone($t, 'x; DROP', null));
});

test('reminders: customer payment reminders skip API invoices, send twice at most and retry failures', function () {
    $t = make_company();
    $c = CustomerService::save($t, ['name' => 'Kund AB', 'email' => 'kund@example.com', 'phone' => '0701112233', 'payment_terms' => 30]);
    $mk = function () use ($t, $c) {
        $id = InvoiceService::createDraft($t, ['customer_id' => $c, 'invoice_date' => '2026-03-01', 'rows' => [['description' => 'Spindelsanering', 'quantity' => '1', 'price' => '1000', 'vat_rate' => 25]]]);
        return InvoiceService::issue($t, $id); // due 2026-03-31
    };
    $own = $mk();
    $api = $mk();
    Db::update('bookkeeping_invoices', ['external_source' => 'cass-crm', 'external_id' => 'x1'], ['id' => $api['id']]);

    $mails = []; $smses = [];
    [$failMail, $sms] = rem_senders($mails, $smses, 'SMTP down');
    ReminderService::saveSettings($t, ['email' => 'agare@example.com', 'remind_vat' => '0', 'customer_reminders' => '1', 'customer_reminder_days' => '7', 'customer_reminder_sms' => '1']);

    ReminderService::run('2026-04-06', $failMail, $sms);
    assert_eq(0, count($mails), '6 days late: not yet');

    $stats = ReminderService::run('2026-04-07', $failMail, $sms);
    assert_eq(1, count($mails), 'one invoice reminded (API invoice skipped)');
    assert_eq('kund@example.com', $mails[0]['to']);
    assert_eq('Testbolaget AB', $mails[0]['fromName']);
    assert_true(str_contains($mails[0]['text'], (string) $own['number']), 'invoice number');
    assert_eq(1, $stats['errors'], 'the failed e-mail is counted');
    assert_eq(1, count($smses), 'SMS to the customer');
    assert_eq('0046701112233', SmsService::normalize('0701112233'));

    $mails = [];
    [$okMail, $sms] = rem_senders($mails, $smses);
    ReminderService::run('2026-04-08', $okMail, $sms);
    assert_eq(1, count($mails), 'failed e-mail retried the next day');
    assert_eq(1, count($smses), 'SMS was fine and is not sent again');

    ReminderService::run('2026-04-13', $okMail, $sms);
    assert_eq(1, count($mails), 'second reminder waits 7 days after the first');
    ReminderService::run('2026-04-15', $okMail, $sms);
    assert_eq(2, count($mails), 'second reminder');
    ReminderService::run('2026-05-30', $okMail, $sms);
    assert_eq(2, count($mails), 'never a third');

    // Paid invoices get nothing.
    $third = $mk();
    Db::update('bookkeeping_invoices', ['status' => 'paid', 'paid_ore' => $third['total_ore']], ['id' => $third['id']]);
    ReminderService::run('2026-04-20', $okMail, $sms);
    assert_eq(2, count($mails), 'paid invoice skipped');
});

test('reminders: settings validation and defaults', function () {
    $t = make_company();
    $s = ReminderService::settings($t);
    assert_eq(false, $s['saved']);
    assert_eq(0, (int) $s['customer_reminders'], 'customer reminders off by default');
    assert_eq(0, (int) $s['remind_agi'], 'employer return off by default');
    assert_throws('rem.error_email', fn () => ReminderService::saveSettings($t, ['email' => 'nej']));
    assert_throws('rem.error_phone', fn () => ReminderService::saveSettings($t, ['phone' => '12']));
    ReminderService::saveSettings($t, ['email' => '', 'customer_reminder_days' => '999']);
    assert_eq(60, (int) ReminderService::settings($t)['customer_reminder_days'], 'capped');
});
