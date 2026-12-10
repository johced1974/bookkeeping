<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\View;
use App\Services\ClosingService;
use App\Services\FiscalYearService;
use App\Services\Ink2Service;
use App\Services\ReceiptAiService;
use App\Services\YearCheckService;

/** Bokslut: year check, closing vouchers, tax/INK2 with SRU export, K2 årsredovisning, earlier years' bokslut. */
final class BokslutController extends Controller
{
    public function index(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $closing = ClosingService::find(Tenant::id(), (int) $year['id']);
        $check = YearCheckService::run(Tenant::id(), $year);
        $tax = Ink2Service::tax(Tenant::id(), $year, $closing['data'] ?? []);
        $docs = ClosingService::documents(Tenant::id());
        return $this->view('bokslut/index', compact('tenant', 'year', 'closing', 'check', 'tax', 'docs'));
    }

    /** "Skapa bokslut" */
    public function create(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $year = $this->year();
        $c = ClosingService::create(Tenant::id(), $year);
        $from = (string) ($c['data']['prefilled_from'] ?? '');
        $this->flash($from !== '' ? 'closing.created_from' : 'closing.created', ['source' => preg_replace('/^(year|doc):/', '', $from)]);
        return $this->redirect('bokslut/report');
    }

    public function save(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        ClosingService::save(Tenant::id(), $this->year(), $r->post);
        $this->flash('common.saved');
        $back = (string) $r->input('back', 'bokslut');
        return $this->redirect(in_array($back, ['bokslut', 'bokslut/tax', 'bokslut/report'], true) ? $back : 'bokslut');
    }

    public function fixIb(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $amt = YearCheckService::fixIbGap(Tenant::id(), $this->year(), (int) $r->input('account', 2099));
        $this->flash('check.fixed_ib', ['amount' => money($amt), 'account' => (int) $r->input('account', 2099)]);
        return $this->redirect('bokslut');
    }

    public function voucher(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $kind = (string) $r->input('kind');
        $amount = null;
        if ($kind === 'allocation' && (string) $r->input('amount', '') !== '') {
            $amount = \App\Core\Money::parse((string) $r->input('amount'));
        }
        $id = ClosingService::createVoucher(Tenant::id(), $this->year(), $kind, $amount);
        $this->flash('closing.voucher_created');
        return $this->redirect('vouchers/' . $id);
    }

    public function tax(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $closing = ClosingService::create(Tenant::id(), $year);
        $books = Ink2Service::fromBooks(Tenant::id(), $year);
        $tax = Ink2Service::tax(Tenant::id(), $year, $closing['data']);
        return $this->view('bokslut/tax', ['tenant' => $tenant, 'year' => $year, 'closing' => $closing, 'books' => $books, 'tax' => $tax,
            'def' => Ink2Service::def(), 'period' => Ink2Service::period($year), 'zip' => class_exists(\ZipArchive::class)]);
    }

    public function sru(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $closing = ClosingService::create(Tenant::id(), $year);
        $files = Ink2Service::sruFiles($tenant, $year, Ink2Service::fromBooks(Tenant::id(), $year)['values'], Ink2Service::tax(Tenant::id(), $year, $closing['data']));
        \App\Core\Audit::log(Tenant::id(), 'closing', (int) $closing['id'], 'sru_exported');
        $which = (string) $r->input('file', 'zip');
        if ($which === 'info') {
            return Response::download($files['info'], 'INFO.SRU', 'text/plain; charset=ISO-8859-1');
        }
        if ($which === 'blanketter') {
            return Response::download($files['blanketter'], 'BLANKETTER.SRU', 'text/plain; charset=ISO-8859-1');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new HttpException(404);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'sru');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('INFO.SRU', $files['info']);
        $zip->addFromString('BLANKETTER.SRU', $files['blanketter']);
        $zip->close();
        $body = (string) file_get_contents($tmp);
        @unlink($tmp);
        return Response::download($body, 'INK2_' . Ink2Service::period($year) . '.zip', 'application/zip');
    }

    public function report(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        $ar = ClosingService::annualReport(Tenant::id(), $year);
        return $this->view('bokslut/report', ['year' => $year, 'ar' => $ar]);
    }

    /** The finished årsredovisning as a standalone printable document (print to PDF for signing / Bolagsverket). */
    public function print(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        $locale = \App\Core\I18n::locale();
        \App\Core\I18n::setLocale('sv'); // an årsredovisning is always in Swedish
        try {
            $ar = ClosingService::annualReport(Tenant::id(), $year);
            return new Response(View::render('bokslut/print', ['year' => $year, 'ar' => $ar], null));
        } finally {
            \App\Core\I18n::setLocale($locale);
        }
    }

    /** "Hämta IB från bokslutet": preview of opening balances taken from the uploaded previous bokslut. */
    public function opening(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        $plan = ClosingService::openingFromArchive(Tenant::id(), $year);
        if (!$plan) {
            $this->flash('closing.ib_no_source');
            return $this->redirect('bokslut');
        }
        $accounts = \App\Services\AccountService::map(Tenant::id());
        return $this->view('bokslut/opening', compact('year', 'plan', 'accounts'));
    }

    public function applyOpening(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $acc = (array) ($r->post['account'] ?? []);
        $amt = (array) ($r->post['amount'] ?? []);
        $side = (array) ($r->post['side'] ?? []);
        $lines = [];
        foreach ($acc as $i => $a) {
            $lines[] = ['account' => $a, 'amount' => $amt[$i] ?? '', 'side' => $side[$i] ?? ''];
        }
        $n = ClosingService::applyOpening(Tenant::id(), $this->year(), $lines);
        $this->flash('closing.ib_saved', ['count' => $n]);
        return $this->redirect('bokslut');
    }

    public function archive(Request $r): Response
    {
        $this->tenant();
        return $this->view('bokslut/archive', ['year' => $this->year(), 'docs' => ClosingService::documents(Tenant::id()), 'ai' => ReceiptAiService::enabled(), 'def' => Ink2Service::def()]);
    }

    public function upload(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $files = $r->files['files'] ?? null;
        $list = [];
        if ($files && is_array($files['name'] ?? null)) {
            foreach ($files['name'] as $i => $n) {
                $list[] = ['name' => $n, 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i]];
            }
        }
        if (!$list) {
            throw new ValidationException('closing.upload_none');
        }
        $ids = [];
        $failed = [];
        foreach ($list as $f) {
            try {
                if (($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
                    throw new ValidationException('error.attachment_size');
                }
                $ids[] = ClosingService::upload(Tenant::id(), $f['tmp_name'], (string) $f['name']);
            } catch (ValidationException $e) {
                $failed[] = $f['name'] . ': ' . $e->translated();
            }
        }
        foreach ($failed as $msg) {
            \App\Core\Flash::add('error', $msg);
        }
        // Annual reports are read by AI one at a time from the page (each can take up to a minute).
        $toRead = [];
        if (ReceiptAiService::enabled()) {
            foreach (array_unique($ids) as $id) {
                $d = ClosingService::document(Tenant::id(), $id);
                if ($d && $d['kind'] === 'annual_report' && !$d['extracted']) {
                    $toRead[] = $id;
                }
            }
        }
        if ($ids) {
            $this->flash('closing.uploaded', ['count' => count(array_unique($ids))]);
        }
        return $this->redirect('bokslut/archive', $toRead ? ['read' => implode(',', $toRead)] : []);
    }

    public function read(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $x = ClosingService::extractWithAi(Tenant::id(), $this->intParam($r, 'id'));
        if ($r->wantsJson()) {
            return Response::json(['ok' => true, 'period_end' => $x['period_end'] ?? null, 'company' => $x['company_name'] ?? '', 'company_check' => $x['company_check']]);
        }
        $this->flash('closing.read_done');
        return $this->redirect('bokslut/archive', ['open' => $this->intParam($r, 'id')]);
    }

    public function acceptDoc(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        ClosingService::acceptCompany(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('common.saved');
        return $this->redirect('bokslut/archive');
    }

    public function deleteDoc(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        ClosingService::deleteDocument(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('closing.doc_deleted');
        return $this->redirect('bokslut/archive');
    }

    public function file(Request $r): Response
    {
        $this->tenant();
        $d = ClosingService::document(Tenant::id(), $this->intParam($r, 'id'));
        if (!$d || !is_file(ClosingService::path($d))) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents(ClosingService::path($d)), 200, [
            'Content-Type' => $d['mime_type'],
            'Content-Disposition' => 'inline; filename="' . str_replace('"', '', $d['original_name']) . '"',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'",
        ]);
    }

    /** Close the year after the bokslut: existing year close (locks everything) and carry over to the next year. */
    public function close(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $year = $this->year();
        FiscalYearService::close(Tenant::id(), (int) $year['id']);
        $next = \App\Core\Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE tenant_id = ? AND start_date = DATE_ADD(?, INTERVAL 1 DAY)', [Tenant::id(), $year['end_date']]);
        if ($next && !FiscalYearService::isLocked($next, $next['start_date'])) {
            FiscalYearService::carryOver(Tenant::id(), (int) $next['id']);
        }
        $this->flash('closing.year_closed');
        return $this->redirect('bokslut');
    }
}
