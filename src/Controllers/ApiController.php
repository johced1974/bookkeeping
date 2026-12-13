<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\AccountService;
use App\Services\ApiKeyService;
use App\Services\AttachmentService;
use App\Services\FiscalYearService;
use App\Services\InvoiceApiService;
use App\Services\InvoiceService;
use App\Services\VoucherService;

/**
 * REST API v1 for external systems (booking apps etc.).
 * Auth: "Authorization: Bearer bk_..." (per-company key). JSON in, JSON out. No cookies, no CSRF.
 */
final class ApiController extends Controller
{
    private array $key;

    private function auth(Request $r): void
    {
        $h = $r->header('Authorization') ?? '';
        if (!preg_match('/^Bearer\s+(\S+)$/i', $h, $m) || !($key = ApiKeyService::authenticate($m[1]))) {
            throw new HttpException(401, 'Invalid or missing API key');
        }
        $this->key = $key;
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$key['tenant_id']]);
        Tenant::set($tenant, $key['allow_post'] ? 'bookkeeper' : 'readonly');
        if (($mod = Tenant::moduleForPath($r->path)) && !Tenant::hasModule($mod)) {
            throw new HttpException(403, 'The ' . $mod . ' module is not enabled for this company');
        }
        \App\Core\Auth::actAs(null);
    }

    public function company(Request $r): Response
    {
        $this->auth($r);
        $t = Tenant::current();
        $year = FiscalYearService::current((int) $t['id']);
        return Response::json([
            'name' => $t['name'], 'org_nr' => $t['org_nr'], 'vat_number' => $t['vat_number'], 'vat_period' => $t['vat_period'],
            'fiscal_years' => array_map(fn ($y) => ['start' => $y['start_date'], 'end' => $y['end_date'], 'status' => $y['status'], 'locked_through' => $y['locked_through']], FiscalYearService::all((int) $t['id'])),
            'current_year' => $year ? ['start' => $year['start_date'], 'end' => $year['end_date']] : null,
        ]);
    }

    public function accounts(Request $r): Response
    {
        $this->auth($r);
        return Response::json(array_map(fn ($a) => [
            'number' => (int) $a['number'], 'name_sv' => $a['name_sv'], 'name_en' => $a['name_en'], 'vat_box' => $a['vat_box'], 'active' => (bool) $a['is_active'],
        ], AccountService::all(Tenant::id())));
    }

    /**
     * Create a voucher. Body:
     * { "external_id": "booking-123", "source": "booking-app", "date": "2026-12-09", "description": "...",
     *   "series": "A", "post": true,
     *   "rows": [{"account": 1930, "debit": 1250.00}, {"account": 3001, "credit": 1000}, {"account": 2611, "credit": 250}],
     *   "attachments": [{"filename": "receipt.pdf", "content_base64": "..."}] }
     * The same (source, external_id) is idempotent: the existing voucher is returned with 200.
     */
    public function createVoucher(Request $r): Response
    {
        $this->auth($r);
        if (!$this->key['allow_post']) {
            throw new HttpException(403, 'This API key is read-only');
        }
        $in = $r->post;
        $source = mb_substr(trim((string) ($in['source'] ?? 'api')), 0, 50) ?: 'api';
        $extId = isset($in['external_id']) ? mb_substr(trim((string) $in['external_id']), 0, 100) : '';
        if ($extId !== '') {
            $existing = Db::value('SELECT id FROM bookkeeping_vouchers WHERE tenant_id = ? AND external_source = ? AND external_id = ?', [Tenant::id(), $source, $extId]);
            if ($existing) {
                return Response::json($this->out(VoucherService::find(Tenant::id(), (int) $existing)) + ['idempotent_replay' => true], 200);
            }
        }
        $data = [
            'date' => (string) ($in['date'] ?? date('Y-m-d')),
            'series' => (string) ($in['series'] ?? $this->key['default_series']),
            'description' => (string) ($in['description'] ?? ''),
            'rows' => array_map(fn ($row) => [
                'account' => (string) ($row['account'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'debit' => isset($row['debit']) ? (string) $row['debit'] : '',
                'credit' => isset($row['credit']) ? (string) $row['credit'] : '',
            ], is_array($in['rows'] ?? null) ? $in['rows'] : []),
        ];
        $post = filter_var($in['post'] ?? true, FILTER_VALIDATE_BOOLEAN);
        try {
            $id = $this->insertVoucher($data, $post, $source, $extId, $in);
        } catch (\PDOException $e) {
            // A concurrent request with the same external_id won the race: return that voucher.
            $existing = $extId !== '' && $e->getCode() === '23000'
                ? Db::value('SELECT id FROM bookkeeping_vouchers WHERE tenant_id = ? AND external_source = ? AND external_id = ?', [Tenant::id(), $source, $extId])
                : null;
            if (!$existing) {
                throw $e;
            }
            return Response::json($this->out(VoucherService::find(Tenant::id(), (int) $existing)) + ['idempotent_replay' => true], 200);
        }
        return Response::json($this->out(VoucherService::find(Tenant::id(), $id)), 201);
    }

    private function insertVoucher(array $data, bool $post, string $source, string $extId, array $in): int
    {
        return Db::transaction(function () use ($data, $post, $source, $extId, $in) {
            $id = $post
                ? VoucherService::createPosted(Tenant::id(), $data, 'api')
                : VoucherService::createDraft(Tenant::id(), $data);
            Db::update('bookkeeping_vouchers', [
                'source' => 'api',
                'external_source' => $source,
                'external_id' => $extId !== '' ? $extId : null,
                'api_key_id' => $this->key['id'],
            ], ['id' => $id]);
            foreach ((array) ($in['attachments'] ?? []) as $att) {
                $bin = base64_decode((string) ($att['content_base64'] ?? ''), true);
                if ($bin === false || $bin === '') {
                    throw new ValidationException('error.attachment_type');
                }
                $tmp = tempnam(sys_get_temp_dir(), 'bkatt');
                file_put_contents($tmp, $bin);
                try {
                    AttachmentService::store(Tenant::id(), $id, $tmp, (string) ($att['filename'] ?? 'attachment'));
                } finally {
                    @unlink($tmp);
                }
            }
            return $id;
        });
    }

    public function getVoucher(Request $r): Response
    {
        $this->auth($r);
        $v = VoucherService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$v) {
            throw new HttpException(404);
        }
        return Response::json($this->out($v));
    }

    public function findVoucher(Request $r): Response
    {
        $this->auth($r);
        $source = (string) $r->input('source', 'api');
        $ext = (string) $r->input('external_id', '');
        $id = Db::value('SELECT id FROM bookkeeping_vouchers WHERE tenant_id = ? AND external_source = ? AND external_id = ?', [Tenant::id(), $source, $ext]);
        if (!$id) {
            throw new HttpException(404);
        }
        return Response::json($this->out(VoucherService::find(Tenant::id(), (int) $id)));
    }

    // ---- Invoices (automatic invoicing) ----

    private function authInvoices(Request $r): void
    {
        $this->auth($r);
        if (empty($this->key['allow_invoices'])) {
            throw new HttpException(403, 'This API key may not handle invoices');
        }
    }

    /**
     * Create an invoice, and the customer if it does not exist. Body: see README ("Invoices").
     * The same (source, external_id) is idempotent: the existing invoice is returned with 200.
     */
    public function createInvoice(Request $r): Response
    {
        $this->authInvoices($r);
        $res = InvoiceApiService::create(Tenant::id(), $r->post, (int) $this->key['id']);
        $out = InvoiceApiService::out($res['invoice']);
        if ($res['email_error'] !== null) {
            $out['email_error'] = $res['email_error'];
        }
        return Response::json($res['replay'] ? $out + ['idempotent_replay' => true] : $out, $res['replay'] ? 200 : 201);
    }

    public function getInvoice(Request $r): Response
    {
        $this->authInvoices($r);
        return $this->invoiceJson($this->intParam($r, 'id'));
    }

    public function findInvoice(Request $r): Response
    {
        $this->authInvoices($r);
        return $this->invoiceJson(InvoiceApiService::findId(Tenant::id(), InvoiceApiService::source($r->query), (string) $r->input('external_id', '')));
    }

    private function invoiceJson(?int $id): Response
    {
        $inv = $id ? InvoiceService::find(Tenant::id(), $id) : null;
        if (!$inv) {
            throw new HttpException(404);
        }
        return Response::json(InvoiceApiService::out($inv));
    }

    private function out(array $v): array
    {
        return [
            'id' => (int) $v['id'],
            'number' => $v['number'] === null ? null : $v['series'] . $v['number'],
            'status' => $v['status'],
            'date' => $v['voucher_date'],
            'description' => $v['description'],
            'external_id' => $v['external_id'] ?? null,
            'source' => $v['external_source'] ?? null,
            'rows' => array_map(fn ($r) => [
                'account' => $r['account_number'] === null ? null : (int) $r['account_number'],
                'description' => $r['description'],
                'debit' => \App\Core\Money::toDecimal((int) $r['debit_ore']),
                'credit' => \App\Core\Money::toDecimal((int) $r['credit_ore']),
            ], $v['rows']),
            'url' => rtrim((string) \App\Core\App::config('app_url'), '/') . '/vouchers/' . $v['id'],
        ];
    }

    // ---- Key management UI (session-authenticated, company owner) ----

    public function keys(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $series = Db::all('SELECT code, name FROM bookkeeping_voucher_series WHERE tenant_id = ? ORDER BY code', [Tenant::id()]);
        $newKey = $_SESSION['new_api_key'] ?? null;
        unset($_SESSION['new_api_key']);
        return $this->view('company/api', ['keys' => ApiKeyService::all(Tenant::id()), 'series' => $series, 'newKey' => $newKey]);
    }

    public function createKey(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $k = ApiKeyService::create(Tenant::id(), (string) $r->input('name', ''), (bool) $r->input('allow_post'), (string) $r->input('series', 'A'), (bool) $r->input('allow_invoices'), (string) $r->input('webhook_url', ''));
        $_SESSION['new_api_key'] = $k['key'];
        return $this->redirect('company/api');
    }

    public function revokeKey(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        ApiKeyService::revoke(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('api.revoked');
        return $this->redirect('company/api');
    }
}
