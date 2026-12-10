<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\StatementService;
use App\Services\SupplierInvoiceService;

/** Leverantörsfakturor: the list of received bills, with paid/unpaid status and payments. */
final class SupplierInvoiceController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        $filter = [
            'status' => in_array($r->input('status'), ['all', 'unpaid', 'overdue', 'due_soon', 'paid', 'draft'], true) ? $r->input('status') : 'unpaid',
            'date_field' => $r->input('date_field') === 'due' ? 'due' : 'invoice',
            'from' => $this->date($r->input('from'), ''),
            'to' => $this->date($r->input('to'), ''),
            'q' => trim((string) $r->input('q', '')),
            'sort' => in_array($r->input('sort'), ['supplier', 'number', 'invoice_date', 'due_date', 'amount', 'status'], true) ? $r->input('sort') : 'due_date',
            'dir' => $r->input('dir') === 'desc' ? 'desc' : 'asc',
        ];
        return $this->view('supplier_invoices/index', [
            'invoices' => SupplierInvoiceService::list($tid, $filter),
            'filter' => $filter,
            'totals' => SupplierInvoiceService::totals($tid),
            'bank' => StatementService::defaultAccount($tid, 'bank'),
            'cash' => SupplierInvoiceService::cashMethod($tid),
        ]);
    }

    public function pay(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        $bank = (int) $r->input('account', 0) ?: StatementService::defaultAccount(Tenant::id(), 'bank');
        try {
            $vid = SupplierInvoiceService::registerPayment(Tenant::id(), $id, $this->date($r->input('date'), date('Y-m-d')), $bank);
            $v = \App\Services\VoucherService::find(Tenant::id(), $vid);
            $this->flash('sinv.paid_flash', ['voucher' => \App\Services\VoucherService::label($v)]);
        } catch (ValidationException $e) {
            \App\Core\Flash::add('error', $e->translated());
        }
        return $this->back($r, 'supplier-invoices');
    }

    public function undo(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        try {
            SupplierInvoiceService::undoPayment(Tenant::id(), $this->intParam($r, 'id'));
            $this->flash('sinv.undone_flash');
        } catch (ValidationException $e) {
            \App\Core\Flash::add('error', $e->translated());
        }
        return $this->back($r, 'supplier-invoices');
    }
}
