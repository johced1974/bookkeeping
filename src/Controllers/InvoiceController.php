<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\CustomerService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;
use App\Services\MailService;
use App\Services\ProductService;

/** Customer invoices: list, editor (autosave), issue, PDF, e-mail, payments, credit invoices, settings. */
final class InvoiceController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        $filter = [
            'status' => in_array($r->input('status'), ['draft', 'unpaid', 'overdue', 'paid'], true) ? $r->input('status') : '',
            'q' => trim((string) $r->input('q', '')),
            'customer_id' => (int) $r->input('customer_id', 0),
        ];
        return $this->view('invoices/index', [
            'invoices' => InvoiceService::list($tid, $filter),
            'filter' => $filter,
            'summary' => InvoiceService::summary($tid),
            'customer' => $filter['customer_id'] ? CustomerService::find($tid, $filter['customer_id']) : null,
        ]);
    }

    public function create(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        return $this->editor(null, (int) $r->input('customer_id', 0));
    }

    public function show(Request $r): Response
    {
        $this->tenant();
        $inv = $this->load($r);
        if ($inv['status'] === 'draft' && Tenant::canWrite()) {
            return $this->editor($inv);
        }
        $tid = Tenant::id();
        $credits = Db::all('SELECT id, number, status, total_ore FROM bookkeeping_invoices WHERE tenant_id = ? AND credit_of_invoice_id = ? ORDER BY id', [$tid, $inv['id']]);
        $creditOf = $inv['credit_of_invoice_id'] ? Db::one('SELECT id, number FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ?', [$tid, $inv['credit_of_invoice_id']]) : null;
        $vouchers = [];
        foreach (array_filter(array_merge([$inv['voucher_id']], array_column($inv['payments'], 'voucher_id'))) as $vid) {
            $vouchers[(int) $vid] = Db::one('SELECT id, series, number FROM bookkeeping_vouchers WHERE tenant_id = ? AND id = ?', [$tid, $vid]);
        }
        return $this->view('invoices/show', [
            'inv' => $inv,
            'credits' => $credits,
            'creditOf' => $creditOf,
            'vouchers' => $vouchers,
            'settings' => InvoiceService::settings($tid),
            'email' => InvoiceService::emailDraft($tid, $inv),
            'mailEnabled' => MailService::enabled(),
            'cash' => InvoiceService::usesCashMethod($tid),
            'events' => InvoiceService::events($tid, (int) $inv['id']),
            'history' => Db::all("SELECT l.*, u.name AS user_name FROM bookkeeping_audit_log l LEFT JOIN bookkeeping_users u ON u.id = l.user_id WHERE l.tenant_id = ? AND l.entity = 'invoice' AND l.entity_id = ? ORDER BY l.id DESC", [$tid, $inv['id']]),
        ]);
    }

    private function load(Request $r): array
    {
        $inv = InvoiceService::find(Tenant::id(), $this->intParam($r, 'id'));
        if (!$inv) {
            throw new HttpException(404);
        }
        return $inv;
    }

    private function editor(?array $inv, int $customerId = 0): Response
    {
        $tid = Tenant::id();
        $settings = InvoiceService::settings($tid);
        $user = \App\Core\Auth::user();
        return $this->view('invoices/edit', [
            'inv' => $inv,
            'customerId' => $customerId,
            'customers' => CustomerService::all($tid, true),
            'products' => ProductService::all($tid, true),
            'settings' => $settings,
            'defaultRef' => $settings['our_reference'] ?: (string) ($user['name'] ?? ''),
            'vatRegistered' => (bool) Tenant::current()['vat_registered'],
            'cash' => InvoiceService::usesCashMethod($tid),
        ]);
    }

    private function errs(array $keys): array
    {
        return array_map(fn ($k) => t($k), $keys);
    }

    /** JSON: first autosave creates the draft. */
    public function apiCreate(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = InvoiceService::createDraft(Tenant::id(), $r->post);
        $inv = InvoiceService::find(Tenant::id(), $id);
        return Response::json(['id' => $id, 'revision' => (int) $inv['revision'], 'url' => url('invoices/' . $id), 'due_date' => $inv['due_date'],
            'totals' => ['net' => (int) $inv['net_ore'], 'vat' => (int) $inv['vat_ore'], 'rounding' => (int) $inv['rounding_ore'], 'total' => (int) $inv['total_ore']],
            'errors' => $this->errs(InvoiceService::issueErrors($inv))]);
    }

    public function apiSave(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        $res = InvoiceService::saveDraft(Tenant::id(), $id, $r->post, isset($r->post['revision']) ? (int) $r->post['revision'] : null);
        $inv = InvoiceService::find(Tenant::id(), $id);
        return Response::json(['id' => $id, 'revision' => $res['revision'], 'totals' => $res['totals'], 'due_date' => $inv['due_date'], 'errors' => $this->errs($res['errors'])]);
    }

    public function issue(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $tid = Tenant::id();
        $inv = InvoiceService::issue($tid, $this->intParam($r, 'id'));
        try {
            InvoiceService::attachPdf($tid, (int) $inv['id']);
        } catch (\Throwable $e) {
            error_log('[bookkeeping] invoice PDF attach failed: ' . $e->getMessage());
        }
        $this->flash('inv.issued_ok', ['number' => $inv['number']]);
        return $this->redirect('invoices/' . $inv['id']);
    }

    public function delete(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        InvoiceService::deleteDraft(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('inv.deleted');
        return $this->redirect('invoices');
    }

    public function pdf(Request $r): Response
    {
        $this->tenant();
        $inv = $this->load($r);
        $res = new Response(InvoicePdfService::render(Tenant::id(), $inv), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($r->input('download') ? 'attachment' : 'inline') . '; filename="' . InvoicePdfService::filename($inv) . '"',
        ]);
        return $res;
    }

    /** HTML version of the PDF for the on-screen preview (works on phones, unlike an embedded PDF). */
    public function preview(Request $r): Response
    {
        $this->tenant();
        return new Response(InvoicePdfService::html(Tenant::id(), $this->load($r), true));
    }

    public function payment(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $inv = $this->load($r);
        $amount = Money::parse($r->post['amount'] ?? '') ?? 0;
        if ($inv['kind'] === 'credit' && $amount > 0) {
            $amount = -$amount; // refunds on a credit invoice are entered as positive amounts
        }
        InvoiceService::registerPayment(Tenant::id(), (int) $inv['id'], (string) ($r->post['date'] ?? ''), $amount, (int) ($r->post['account'] ?? 0) ?: null, (string) ($r->post['note'] ?? ''));
        $this->flash('inv.payment_ok');
        return $this->redirect('invoices/' . $inv['id']);
    }

    public function credit(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = InvoiceService::createCredit(Tenant::id(), $this->intParam($r, 'id'));
        return $this->redirect('invoices/' . $id);
    }

    public function email(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $inv = $this->load($r);
        try {
            $to = InvoiceService::email(Tenant::id(), (int) $inv['id'], (string) ($r->post['to'] ?? ''), (string) ($r->post['subject'] ?? ''), (string) ($r->post['body'] ?? ''), !empty($r->post['attach_pdf']));
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            error_log('[bookkeeping] invoice mail failed: ' . $e->getMessage());
            $this->flash('inv.mail_failed', ['error' => $e->getMessage()], 'error');
            return $this->redirect('invoices/' . $inv['id']);
        }
        $this->flash('inv.mail_ok', ['to' => implode(', ', $to)]);
        return $this->redirect('invoices/' . $inv['id']);
    }

    public function markSent(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $inv = $this->load($r);
        InvoiceService::markSent(Tenant::id(), (int) $inv['id'], t('inv.sent_manually'));
        return $this->redirect('invoices/' . $inv['id']);
    }

    public function settings(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        return $this->view('invoices/settings', [
            'settings' => InvoiceService::settings($tid),
            'series' => Db::all('SELECT code, name FROM bookkeeping_voucher_series WHERE tenant_id = ? ORDER BY code', [$tid]),
            'logo' => InvoicePdfService::logoDataUri(InvoiceService::settings($tid)),
            'mailEnabled' => MailService::enabled(),
            'tenant' => Tenant::current(),
            'defaults' => InvoiceService::defaultEmail('sv', 'invoice'),
        ]);
    }

    public function saveSettings(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $tid = Tenant::id();
        InvoiceService::saveSettings($tid, $r->post);
        $file = $r->files['logo'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            InvoicePdfService::storeLogo($tid, $file['tmp_name']);
        }
        if (!empty($r->post['remove_logo'])) {
            InvoicePdfService::removeLogo($tid);
        }
        $this->flash('common.saved');
        return $this->redirect('invoices/settings');
    }

    // ------------------------------------------------------------ customers & products

    public function customers(Request $r): Response
    {
        $this->tenant();
        return $this->view('customers/index', ['customers' => CustomerService::all(Tenant::id())]);
    }

    public function saveCustomer(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        CustomerService::save(Tenant::id(), $r->post);
        $this->flash('common.saved');
        return $this->redirect('customers');
    }

    /** JSON: create a customer from the invoice editor. */
    public function apiCustomer(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = CustomerService::save(Tenant::id(), array_diff_key($r->post, ['id' => 1]));
        $c = CustomerService::find(Tenant::id(), $id);
        return Response::json(['id' => $id, 'name' => $c['name'], 'customer_no' => (int) $c['customer_no'], 'payment_terms' => (int) $c['payment_terms'], 'vat_type' => $c['vat_type'], 'email' => $c['email'], 'their_reference' => $c['their_reference']]);
    }

    public function products(Request $r): Response
    {
        $this->tenant();
        return $this->view('products/index', ['products' => ProductService::all(Tenant::id())]);
    }

    public function saveProduct(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        ProductService::save(Tenant::id(), $r->post);
        $this->flash('common.saved');
        return $this->redirect('products');
    }

    /** JSON: create a product from the invoice editor. */
    public function apiProduct(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = ProductService::save(Tenant::id(), array_diff_key($r->post, ['id' => 1]));
        $p = ProductService::find(Tenant::id(), $id);
        return Response::json(self::productJson($p));
    }

    public static function productJson(array $p): array
    {
        return ['id' => (int) $p['id'], 'name' => $p['name'], 'description' => $p['description'], 'unit' => $p['unit'], 'price' => Money::format((int) $p['price_ore']), 'vat' => (int) $p['vat_rate'], 'sku' => $p['sku']];
    }
}
