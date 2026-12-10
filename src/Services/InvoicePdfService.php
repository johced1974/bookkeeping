<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;
use App\Core\I18n;
use App\Core\View;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Renders an invoice as PDF (dompdf, pure PHP, works on shared hosting), in the customer's language. */
final class InvoicePdfService
{
    public static function html(int $tenantId, array $inv, bool $screen = false, ?string $downloadUrl = null): string
    {
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $settings = InvoiceService::settings($tenantId);
        $customer = $inv['customer_id'] ? CustomerService::find($tenantId, (int) $inv['customer_id']) : null;
        $prev = I18n::locale();
        I18n::setLocale($inv['language'] ?: 'sv');
        try {
            return View::render('invoices/pdf', [
                'inv' => $inv,
                'tenant' => $tenant,
                'settings' => $settings,
                'customer' => $customer,
                'logo' => self::logoDataUri($settings),
                'totals' => InvoiceService::totals($inv['rows'], false),
                'screen' => $screen,
                'downloadUrl' => $downloadUrl,
            ], null);
        } finally {
            I18n::setLocale($prev);
        }
    }

    public static function render(int $tenantId, array $inv): string
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('tempDir', sys_get_temp_dir());
        $options->set('fontCache', self::cacheDir());
        $options->set('chroot', App::root());
        $pdf = new Dompdf($options);
        $pdf->loadHtml(self::html($tenantId, $inv), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        return (string) $pdf->output();
    }

    public static function filename(array $inv): string
    {
        $prefix = ($inv['language'] ?? 'sv') === 'en' ? ($inv['kind'] === 'credit' ? 'Credit-note' : 'Invoice') : ($inv['kind'] === 'credit' ? 'Kreditfaktura' : 'Faktura');
        return $prefix . '-' . ($inv['number'] ?: 'utkast') . '.pdf';
    }

    private static function cacheDir(): string
    {
        $dir = rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/cache/dompdf';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
    }

    public static function logoDir(): string
    {
        return rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/logos';
    }

    public static function logoDataUri(array $settings): ?string
    {
        if (empty($settings['logo_path'])) {
            return null;
        }
        $file = self::logoDir() . '/' . basename($settings['logo_path']);
        if (!is_file($file)) {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'image/png';
        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file));
    }

    /** Store an uploaded logo (PNG/JPEG, max 2 MB). */
    public static function storeLogo(int $tenantId, string $tmp): void
    {
        $size = filesize($tmp) ?: 0;
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg'][$mime] ?? null;
        if (!$ext || $size === 0 || $size > 2 * 1024 * 1024) {
            throw new \App\Core\ValidationException('inv.error_logo');
        }
        $dir = self::logoDir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create logo directory');
        }
        $name = $tenantId . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (is_uploaded_file($tmp) ? !move_uploaded_file($tmp, "$dir/$name") : !copy($tmp, "$dir/$name")) {
            throw new \RuntimeException('Cannot store logo');
        }
        $old = InvoiceService::settings($tenantId)['logo_path'];
        Db::update('bookkeeping_invoice_settings', ['logo_path' => $name], ['tenant_id' => $tenantId]);
        if ($old && is_file("$dir/" . basename($old))) {
            @unlink("$dir/" . basename($old));
        }
    }

    public static function removeLogo(int $tenantId): void
    {
        $old = InvoiceService::settings($tenantId)['logo_path'];
        Db::update('bookkeeping_invoice_settings', ['logo_path' => null], ['tenant_id' => $tenantId]);
        if ($old && is_file(self::logoDir() . '/' . basename($old))) {
            @unlink(self::logoDir() . '/' . basename($old));
        }
    }
}
