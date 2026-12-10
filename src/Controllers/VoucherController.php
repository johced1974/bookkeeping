<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\AccountService;
use App\Services\AttachmentService;
use App\Services\FiscalYearService;
use App\Services\SupplierInvoiceService;
use App\Services\VoucherService;

final class VoucherController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        $filter = [
            'status' => in_array($r->input('status'), ['draft', 'posted'], true) ? $r->input('status') : null,
            'q' => trim((string) $r->input('q', '')),
            'sort' => in_array($r->input('sort'), ['number', 'date', 'description', 'amount'], true) ? $r->input('sort') : 'number',
            'dir' => $r->input('dir') === 'desc' ? 'desc' : 'asc',
        ];
        $_SESSION['voucher_list'][Tenant::id()] = $filter;
        return $this->view('vouchers/index', ['year' => $year, 'vouchers' => VoucherService::list(Tenant::id(), (int) $year['id'], $filter), 'filter' => $filter]);
    }

    public function create(Request $r): Response
    {
        $this->tenant();
        $year = $this->year();
        $today = date('Y-m-d');
        $date = ($today >= $year['start_date'] && $today <= $year['end_date']) ? $today : $year['end_date'];
        return $this->editor(null, $date, $r->input('type') === 'supplier_invoice');
    }

    public function edit(Request $r): Response
    {
        $this->tenant();
        $v = VoucherService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$v) {
            throw new HttpException(404);
        }
        return $this->editor($v, $v['voucher_date']);
    }

    private function editor(?array $v, string $date, bool $newSupplierInvoice = false): Response
    {
        $tid = Tenant::id();
        $accounts = array_map(fn ($a) => ['n' => (int) $a['number'], 'name' => AccountService::name($a), 'vat' => $a['vat_box'], 'r' => $a['vat_rate'] !== null ? (int) $a['vat_rate'] : null], AccountService::all($tid, true));
        $series = Db::all('SELECT code, name FROM bookkeeping_voucher_series WHERE tenant_id = ? ORDER BY code', [$tid]);
        $locked = false;
        $year = null;
        if ($v) {
            $year = FiscalYearService::find($tid, (int) $v['fiscal_year_id']);
            $locked = FiscalYearService::isLocked($year, $v['voucher_date']);
        }
        $related = [];
        foreach (['reverses_voucher_id', 'reversed_by_voucher_id'] as $k) {
            if ($v && $v[$k]) {
                $related[$k] = Db::one('SELECT id, series, number FROM bookkeeping_vouchers WHERE id = ? AND tenant_id = ?', [$v[$k], $tid]);
            }
        }
        return $this->view('vouchers/edit', [
            'voucher' => $v,
            'date' => $date,
            'accounts' => $accounts,
            'series' => $series,
            'attachments' => $v ? AttachmentService::forVoucher($tid, (int) $v['id']) : [],
            'history' => $v ? VoucherService::history($tid, (int) $v['id']) : [],
            'locked' => $locked,
            'readonly' => !Tenant::canWrite() || $locked || ($v && ($v['reverses_voucher_id'] || $v['reversed_by_voucher_id'])),
            'related' => $related,
            'nav' => $v ? $this->neighbours($v) : null,
            'sinv' => $v ? SupplierInvoiceService::editorState(SupplierInvoiceService::forVoucher($tid, (int) $v['id'])) : ['enabled' => $newSupplierInvoice],
            'cash_method' => SupplierInvoiceService::cashMethod($tid),
            'links' => $v ? \App\Services\PaymentLinkService::linksFor($tid, (int) $v['id']) : [],
            'linkable' => $v ? \App\Services\PaymentLinkService::linkable($tid, $v) : null,
            'open_invoice' => $v ? \App\Core\Db::one("SELECT id, number, customer_name FROM bookkeeping_invoices WHERE tenant_id = ? AND voucher_id = ? AND status = 'issued'", [$tid, $v['id']]) : null,
        ]);
    }

    /** Previous/next voucher in the list's current filter and sort order (same fiscal year). */
    private function neighbours(array $v): array
    {
        $filter = $_SESSION['voucher_list'][Tenant::id()] ?? ['status' => null, 'q' => '', 'sort' => 'number', 'dir' => 'asc'];
        $ids = array_map('intval', array_column(VoucherService::list(Tenant::id(), (int) $v['fiscal_year_id'], $filter), 'id'));
        $pos = array_search((int) $v['id'], $ids, true);
        if ($pos === false) {
            // Not in the filtered list (e.g. after a search): browse the whole year in number order instead.
            $ids = array_map('intval', array_column(VoucherService::list(Tenant::id(), (int) $v['fiscal_year_id'], ['sort' => 'number', 'dir' => 'asc']), 'id'));
            $pos = array_search((int) $v['id'], $ids, true);
        }
        return [
            'prev' => $pos !== false && $pos > 0 ? $ids[$pos - 1] : null,
            'next' => $pos !== false && $pos < count($ids) - 1 ? $ids[$pos + 1] : null,
            'pos' => $pos === false ? null : $pos + 1,
            'count' => count($ids),
        ];
    }

    /** JSON: create a draft on the first autosave. */
    public function apiCreate(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = \App\Core\Db::transaction(function () use ($r) {
            $id = VoucherService::createDraft(Tenant::id(), $r->post, true);
            SupplierInvoiceService::syncFromEditor(Tenant::id(), $id, $this->sinvInput($r));
            return $id;
        });
        $v = VoucherService::find(Tenant::id(), $id);
        return Response::json(['id' => $id, 'revision' => (int) $v['revision'], 'saved' => true, 'errors' => $this->errs(VoucherService::postingErrors(VoucherService::snapshot($v))), 'url' => url('vouchers/' . $id), 'updated_at' => $v['updated_at']]);
    }

    /** JSON: autosave. */
    public function apiSave(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        $rev = isset($r->post['revision']) ? (int) $r->post['revision'] : null;
        $res = VoucherService::save(Tenant::id(), $id, $r->post, $rev);
        SupplierInvoiceService::syncFromEditor(Tenant::id(), $id, $this->sinvInput($r));
        return Response::json(['id' => $id, 'revision' => $res['revision'], 'saved' => $res['saved'], 'errors' => $this->errs($res['errors']), 'warnings' => $res['warnings'] ?? [], 'updated_at' => date('H:i:s')]);
    }

    /** JSON: save then post. */
    public function apiPost(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        if (isset($r->post['rows'])) {
            VoucherService::save(Tenant::id(), $id, $r->post, isset($r->post['revision']) ? (int) $r->post['revision'] : null);
            SupplierInvoiceService::syncFromEditor(Tenant::id(), $id, $this->sinvInput($r));
        }
        $v = VoucherService::post(Tenant::id(), $id);
        $this->flash('vouchers.posted_flash', ['number' => VoucherService::label($v)]);
        return Response::json(['id' => $id, 'number' => VoucherService::label($v), 'revision' => (int) $v['revision'], 'url' => url('vouchers/' . $id)]);
    }

    /** The editor's supplier invoice panel (null when the client did not send it). */
    private function sinvInput(Request $r): ?array
    {
        return isset($r->post['sinv']) && is_array($r->post['sinv']) ? $r->post['sinv'] : null;
    }

    private function errs(array $keys): array
    {
        return array_map(fn ($k) => t($k), $keys);
    }

    public function delete(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        VoucherService::deleteDraft(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('vouchers.deleted');
        // From the list: back to it with the same filter and sort.
        $query = [];
        if ($r->input('back') === '1') {
            parse_str((string) parse_url((string) ($r->header('Referer') ?? ''), PHP_URL_QUERY), $query);
        }
        return $this->redirect('vouchers', $query);
    }

    public function reverse(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = VoucherService::reverse(Tenant::id(), $this->intParam($r, 'id'), $this->date($r->input('date'), date('Y-m-d')));
        $this->flash('vouchers.reversed_flash');
        return $this->redirect('vouchers/' . $id);
    }

    public function copy(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $v = VoucherService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$v) {
            throw new HttpException(404);
        }
        $year = $this->year();
        $today = date('Y-m-d');
        $date = ($today >= $year['start_date'] && $today <= $year['end_date']) ? $today : $v['voucher_date'];
        $id = VoucherService::createDraft(Tenant::id(), [
            'date' => $date,
            'series' => $v['series'],
            'description' => $v['description'],
            'participants' => (string) ($v['rep_participants'] ?? ''),
            'purpose' => (string) ($v['rep_purpose'] ?? ''),
            'rows' => array_map(fn ($row) => ['account' => (string) $row['account_number'], 'description' => $row['description'], 'debit' => \App\Core\Money::toDecimal((int) $row['debit_ore']), 'credit' => \App\Core\Money::toDecimal((int) $row['credit_ore'])], $v['rows']),
        ]);
        return $this->redirect('vouchers/' . $id);
    }

    public function upload(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new \App\Core\ValidationException('error.attachment_size');
        }
        $aid = AttachmentService::store(Tenant::id(), $id, $f['tmp_name'], (string) $f['name']);
        $a = AttachmentService::find(Tenant::id(), $aid);
        $dups = VoucherService::possibleDuplicates(Tenant::id(), $id, (string) $a['sha256']);
        return Response::json(['id' => $aid, 'name' => $a['original_name'], 'size' => (int) $a['size_bytes'], 'mime' => $a['mime_type'], 'url' => url('attachments/' . $aid), 'duplicates' => $dups]);
    }

    /** JSON: read an attachment with AI and return a suggested voucher (not saved; the editor fills it in). */
    public function aiSuggest(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $aid = $this->intParam($r, 'id');
        $s = \App\Services\ReceiptAiService::suggest(Tenant::id(), $aid);
        $att = AttachmentService::find(Tenant::id(), $aid);
        $s['duplicates'] = $this->dupsFor($s, (int) $att['voucher_id']);
        return Response::json($s);
    }

    /** JSON: revise the voucher in the editor from a plain-language instruction (not saved; the editor fills it in). */
    public function aiInstruct(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $vid = (int) ($r->post['voucher_id'] ?? 0);
        if ($vid && !VoucherService::find(Tenant::id(), $vid)) {
            throw new HttpException(404);
        }
        $current = ['date' => (string) ($r->post['date'] ?? ''), 'description' => (string) ($r->post['description'] ?? ''), 'participants' => (string) ($r->post['participants'] ?? ''), 'purpose' => (string) ($r->post['purpose'] ?? ''), 'rows' => (array) ($r->post['rows'] ?? []), 'supplier_invoice' => !empty($r->post['supplier_invoice'])];
        return Response::json(\App\Services\ReceiptAiService::instruct(Tenant::id(), $vid ?: null, $current, (string) ($r->post['instruction'] ?? '')));
    }

    /** Duplicates for an AI suggestion: same total within 3 days of its date. */
    private function dupsFor(array $s, int $voucherId): array
    {
        $total = 0;
        foreach ($s['rows'] as $row) {
            $total += (int) round((float) str_replace(',', '.', (string) $row['debit']) * 100);
        }
        return $s['date'] && $total ? VoucherService::possibleDuplicates(Tenant::id(), $voucherId, null, $s['date'], $total) : [];
    }

    public function attachment(Request $r): Response
    {
        $this->tenant();
        $a = AttachmentService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$a || !is_file(AttachmentService::path($a))) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents(AttachmentService::path($a)), 200, [
            'Content-Type' => $a['mime_type'],
            'Content-Disposition' => ($r->input('download') ? 'attachment' : 'inline') . '; filename="' . str_replace('"', '', $a['original_name']) . '"',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; object-src 'self'",
        ]);
    }

    public function deleteAttachment(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        AttachmentService::delete(Tenant::id(), $this->intParam($r, 'id'));
        return Response::json(['ok' => true]);
    }
}
