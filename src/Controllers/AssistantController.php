<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\AiConversationService;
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
        $uid = (int) Auth::id();
        $convId = (int) ($r->post['conversation_id'] ?? 0) ?: null;
        $conv = $convId ? AiConversationService::find($tid, $uid, $convId) : null;
        // A saved conversation is the source of truth for the history; the browser's copy is only
        // used when there is none (e.g. a tab opened before conversations were saved).
        $history = $conv ? AiConversationService::historyForModel($conv['messages']) : (array) ($r->post['history'] ?? []);
        $message = (string) ($r->post['message'] ?? '');
        $svc = new AssistantService($tid, Tenant::canWrite(), $year);
        $result = $svc->chat($history, $message, (array) ($r->post['page'] ?? []));
        $result['conversation_id'] = AiConversationService::append($tid, $uid, $conv ? $conv['id'] : null, trim($message), $result['reply'], $result['proposals'], $conv ? [] : (array) ($r->post['history_full'] ?? []));
        $result['message_index'] = count(AiConversationService::find($tid, $uid, $result['conversation_id'])['messages']) - 1;
        return Response::json($result);
    }

    public function conversations(Request $r): Response
    {
        $this->tenant();
        return Response::json(['conversations' => AiConversationService::list(Tenant::id(), (int) Auth::id())]);
    }

    public function conversation(Request $r): Response
    {
        $this->tenant();
        $c = AiConversationService::find(Tenant::id(), (int) Auth::id(), $this->intParam($r, 'id'));
        if (!$c) {
            throw new HttpException(404);
        }
        return Response::json($c);
    }

    public function deleteConversation(Request $r): Response
    {
        $this->tenant();
        AiConversationService::delete(Tenant::id(), (int) Auth::id(), $this->intParam($r, 'id'));
        return Response::json(['ok' => true]);
    }

    public function markApplied(Request $r): Response
    {
        $this->tenant();
        AiConversationService::markApplied(Tenant::id(), (int) Auth::id(), $this->intParam($r, 'id'), (int) ($r->post['message'] ?? -1), (int) ($r->post['proposal'] ?? -1));
        return Response::json(['ok' => true]);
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
