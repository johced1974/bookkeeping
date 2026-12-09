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

    public function import(Request $r): Response
    {
        $this->tenant();
        Tenant::requireOwner();
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 50 * 1024 * 1024) {
            throw new ValidationException('error.sie_invalid', ['detail' => 'upload']);
        }
        $sum = Sie4Service::import(Tenant::id(), (string) file_get_contents($f['tmp_name']));
        $this->flash('sie.imported', $sum);
        return $this->redirect('sie');
    }
}
