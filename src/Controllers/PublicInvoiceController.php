<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;

/**
 * The customer's personal invoice link (/i/{token}), no login. Every view, PDF download and
 * read-pixel load is logged as delivery proof. Visits by the company's own users are not logged.
 */
final class PublicInvoiceController extends Controller
{
    private function invoice(Request $r): array
    {
        $inv = InvoiceService::byToken((string) ($r->params['token'] ?? ''));
        if (!$inv) {
            throw new HttpException(404);
        }
        return $inv;
    }

    private function log(array $inv, string $event): void
    {
        if (Auth::user() && Tenant::has() && Tenant::id() === (int) $inv['tenant_id']) {
            return; // our own preview
        }
        InvoiceService::logEvent($inv, $event);
    }

    public function show(Request $r): Response
    {
        $inv = $this->invoice($r);
        $this->log($inv, 'viewed');
        $html = InvoicePdfService::html((int) $inv['tenant_id'], $inv, true, InvoiceService::publicUrl($inv, '/pdf'));
        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store']);
    }

    public function pdf(Request $r): Response
    {
        $inv = $this->invoice($r);
        $this->log($inv, 'downloaded');
        return new Response(InvoicePdfService::render((int) $inv['tenant_id'], $inv), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . InvoicePdfService::filename($inv) . '"',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function pixel(Request $r): Response
    {
        $inv = InvoiceService::byToken((string) ($r->params['token'] ?? ''));
        if ($inv) {
            $this->log($inv, 'email_opened');
        }
        return new Response(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 200, ['Content-Type' => 'image/gif', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache']);
    }
}
