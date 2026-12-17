<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\MailService;
use App\Services\ReminderService;
use App\Services\SmsService;

final class ReminderController extends Controller
{
    /** Settings page: who gets reminders, which deadlines, customer reminders, and what was sent lately. */
    public function settings(Request $r): Response
    {
        $tenant = $this->tenant();
        Tenant::requireOwner();
        return $this->view('company/reminders', [
            'tenant' => $tenant,
            's' => ReminderService::settings(Tenant::id()),
            'open' => ReminderService::openDeadlines(Tenant::id(), date('Y-m-d')),
            'recent' => ReminderService::recent(Tenant::id()),
            'mailOn' => MailService::enabled(),
            'smsOn' => SmsService::enabled(),
            'cronOn' => (string) App::config('cron_key', '') !== '',
        ]);
    }

    public function save(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        ReminderService::saveSettings(Tenant::id(), $r->post);
        $this->flash('rem.saved');
        return $this->redirect('company/reminders');
    }

    /** "Done" on a deadline (dashboard or settings page): stops its reminders. */
    public function done(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        ReminderService::markDone(Tenant::id(), (string) $r->input('ref'), Auth::id());
        $this->flash('rem.marked_done');
        return $this->back($r);
    }

    /**
     * Daily run, called by an external cron service (e.g. cron-job.org) once a day, in the morning:
     * GET {app_url}/cron/reminders?key=<config cron_key>. No login; the key is the protection.
     */
    public function cron(Request $r): Response
    {
        $key = (string) App::config('cron_key', '');
        if ($key === '' || !hash_equals($key, (string) $r->input('key'))) {
            throw new HttpException(404);
        }
        $stats = ReminderService::run(date('Y-m-d'));
        return new Response("OK deadlines={$stats['deadlines']} customers={$stats['customers']} errors={$stats['errors']}\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
