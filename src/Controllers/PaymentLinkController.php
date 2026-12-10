<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\PaymentLinkService;
use App\Services\VoucherService;

/** Omatchade betalningar and manual links between bank payments and invoices. */
final class PaymentLinkController extends Controller
{
    public function unmatched(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        $open = (int) \App\Core\Db::value("SELECT COUNT(*) FROM bookkeeping_statement_lines WHERE tenant_id = ? AND status = 'new'", [$tid]);
        return $this->view('links/unmatched', [
            'items' => PaymentLinkService::unmatched($tid),
            'balance' => PaymentLinkService::suspenseBalance($tid),
            'statementOpen' => $open,
        ]);
    }

    /** JSON: what the chosen payment or invoice could be linked to. */
    public function candidates(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        $money = fn (array $list) => array_map(fn ($c) => $c + ['amount_fmt' => money((int) $c['amount'])], $list);
        if ($vid = (int) $r->input('voucher_id', 0)) {
            return Response::json(['mode' => 'invoices', 'items' => $money(PaymentLinkService::invoiceCandidates($tid, $vid))]);
        }
        $type = $r->input('supplier_invoice_id') ? 'supplier' : 'customer';
        $id = (int) ($r->input('supplier_invoice_id') ?: $r->input('invoice_id', 0));
        return Response::json(['mode' => 'payments', 'items' => $money(PaymentLinkService::paymentCandidates($tid, $type, $id))]);
    }

    public function link(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $type = $r->input('type') === 'customer' ? 'customer' : 'supplier';
        try {
            PaymentLinkService::link(Tenant::id(), (int) $r->input('voucher_id', 0), $type, (int) $r->input('invoice_id', 0));
            $v = VoucherService::find(Tenant::id(), (int) $r->input('voucher_id', 0));
            $this->flash('link.linked_flash', ['voucher' => $v ? VoucherService::label($v) : '']);
        } catch (ValidationException $e) {
            \App\Core\Flash::add('error', $e->translated());
        }
        return $this->back($r, 'unmatched');
    }

    public function unlink(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        try {
            PaymentLinkService::unlink(Tenant::id(), $this->intParam($r, 'id'));
            $this->flash('link.unlinked_flash');
        } catch (ValidationException $e) {
            \App\Core\Flash::add('error', $e->translated());
        }
        return $this->back($r, 'unmatched');
    }
}
