<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\Sie4Service;

final class SieController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        return $this->view('sie/index', ['year' => $this->year()]);
    }

    public function export(Request $r): Response
    {
        $tenant = $this->tenant();
        $year = $this->year();
        $content = Sie4Service::export($tenant, $year);
        \App\Core\Audit::log(Tenant::id(), 'sie', (int) $year['id'], 'exported');
        $name = preg_replace('/[^A-Za-z0-9]+/', '_', $tenant['name']) . '_' . substr($year['start_date'], 0, 4) . '.se';
        return Response::download($content, $name, 'text/plain; charset=IBM437');
    }

    /** Step 1: upload and read the file, show what would be imported. Nothing is written yet. */
    public function preview(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 50 * 1024 * 1024) {
            throw new ValidationException('error.sie_invalid', ['detail' => 'upload']);
        }
        $raw = (string) file_get_contents($f['tmp_name']);
        $analysis = Sie4Service::analyze(Tenant::id(), $raw);
        self::cleanupTmp();
        $this->dropPending();
        $token = bin2hex(random_bytes(16));
        if (!is_dir(self::tmpDir())) {
            mkdir(self::tmpDir(), 0770, true);
        }
        file_put_contents(self::tmpDir() . '/' . $token . '.se', $raw);
        $_SESSION['sie_pending'][Tenant::id()] = ['token' => $token, 'name' => (string) ($f['name'] ?? 'fil.se')];
        return $this->view('sie/preview', ['a' => $analysis, 'token' => $token, 'filename' => (string) ($f['name'] ?? '')]);
    }

    /** Step 2: book the file that was previewed. */
    public function import(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $pending = $_SESSION['sie_pending'][Tenant::id()] ?? null;
        $token = (string) $r->input('token', '');
        $path = self::tmpDir() . '/' . ($pending['token'] ?? 'x') . '.se';
        if (!$pending || !hash_equals($pending['token'], $token) || !is_file($path)) {
            $this->flash('sie.preview_expired', [], 'error');
            return $this->redirect('sie');
        }
        try {
            $sum = Sie4Service::import(Tenant::id(), (string) file_get_contents($path));
        } finally {
            $this->dropPending();
        }
        $this->flash('sie.imported', $sum);
        return $this->redirect('sie');
    }

    public function cancel(Request $r): Response
    {
        $this->tenant();
        $this->dropPending();
        $this->flash('sie.cancelled', [], 'info');
        return $this->redirect('sie');
    }

    private function dropPending(): void
    {
        $p = $_SESSION['sie_pending'][Tenant::id()] ?? null;
        if ($p && preg_match('/^[a-f0-9]{32}$/', $p['token'])) {
            @unlink(self::tmpDir() . '/' . $p['token'] . '.se');
        }
        unset($_SESSION['sie_pending'][Tenant::id()]);
    }

    private static function tmpDir(): string
    {
        return rtrim((string) \App\Core\App::config('storage_path', \App\Core\App::root() . '/storage'), '/') . '/tmp/sie';
    }

    /** Remove previews nobody confirmed (older than a day). */
    private static function cleanupTmp(): void
    {
        foreach (glob(self::tmpDir() . '/*.se') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}
