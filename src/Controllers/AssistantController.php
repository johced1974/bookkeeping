<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\AssistantService;
use App\Services\FiscalYearService;

/** The AI assistant chat panel. Always scoped to the user's currently selected company. */
final class AssistantController extends Controller
{
    public function chat(Request $r): Response
    {
        $this->tenant();
        $tid = Tenant::id();
        $year = null;
        try {
            $year = $this->year();
        } catch (\Throwable) {
            $year = FiscalYearService::current($tid);
        }
        $svc = new AssistantService($tid, Tenant::canWrite(), $year);
        $result = $svc->chat((array) ($r->post['history'] ?? []), (string) ($r->post['message'] ?? ''), (array) ($r->post['page'] ?? []));
        return Response::json($result);
    }

    /** "Ja, fyll i" when no editor is open: create the draft and send the user to it. */
    public function apply(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = AssistantService::createDraftFromProposal(Tenant::id(), (array) ($r->post['proposal'] ?? []));
        return Response::json(['id' => $id, 'url' => url('vouchers/' . $id)]);
    }

    /** Apply an IB correction the assistant proposed (re-validated on the server). */
    public function applyOpening(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $yid = AssistantService::applyOpeningProposal(Tenant::id(), (int) ($r->post['year_id'] ?? 0), (array) ($r->post['changes'] ?? []));
        return Response::json(['url' => url('years/' . $yid . '/opening')]);
    }
}
