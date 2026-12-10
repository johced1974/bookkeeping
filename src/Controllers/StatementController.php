<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Services\AccountService;
use App\Services\ReceiptAiService;
use App\Services\StatementService;

/** Kontoutdrag: upload bank / Skattekonto statements, review the lines and book them. */
final class StatementController extends Controller
{
    public function index(Request $r): Response
    {
        $this->tenant();
        return $this->view('statements/index', [
            'imports' => StatementService::imports(Tenant::id()),
            'accounts' => AccountService::all(Tenant::id(), true),
            'bank' => StatementService::defaultAccount(Tenant::id(), 'bank'),
            'ai' => ReceiptAiService::enabled(),
        ]);
    }

    public function upload(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $files = $r->files['files'] ?? null;
        $list = [];
        if ($files && is_array($files['name'] ?? null)) {
            foreach ($files['name'] as $i => $n) {
                $list[] = ['name' => (string) $n, 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
            }
        }
        $list = array_values(array_filter($list, fn ($f) => $f['error'] !== UPLOAD_ERR_NO_FILE));
        if (!$list) {
            throw new ValidationException('stmt.no_file');
        }
        $kindIn = (string) $r->input('kind', 'auto');
        $accIn = (int) $r->input('account', 0);
        $ids = [];
        foreach ($list as $f) {
            if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > StatementService::MAX_BYTES) {
                throw new ValidationException('error.attachment_size');
            }
            $raw = (string) file_get_contents($f['tmp_name']);
            // The same file again: nothing new, and no second AI reading.
            $same = \App\Core\Db::value('SELECT id FROM bookkeeping_statement_imports WHERE tenant_id = ? AND sha256 = ? ORDER BY id LIMIT 1', [Tenant::id(), hash('sha256', $raw)]);
            if ($same) {
                $this->flash('stmt.same_file', ['name' => $f['name']], 'info');
                $ids[] = (int) $same;
                continue;
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw) ?: 'application/octet-stream';
            $parsed = StatementService::read(Tenant::id(), $raw, $f['name'], $mime);
            $kind = in_array($kindIn, ['bank', 'tax'], true) ? $kindIn : ($parsed['kind_hint'] ?? 'bank');
            $account = $kind === 'tax' ? StatementService::TAX_ACCOUNT : ($accIn ?: StatementService::defaultAccount(Tenant::id(), 'bank'));
            $iid = StatementService::ingest(Tenant::id(), $parsed, [
                'kind' => $kind, 'account' => $account, 'source' => 'file', 'original_name' => $f['name'], 'mime' => $mime, 'raw' => $raw,
            ]);
            $imp = StatementService::findImport(Tenant::id(), $iid);
            if ((int) $imp['line_count'] === 0) {
                // Every line was already in an earlier file: keep the list clean.
                StatementService::deleteImport(Tenant::id(), $iid);
                $this->flash('stmt.all_dups', ['name' => $f['name'], 'count' => (int) $imp['duplicate_count']], 'info');
                continue;
            }
            $ids[] = $iid;
        }
        if (!$ids) {
            return $this->redirect('statements');
        }
        if (count($ids) === 1) {
            return $this->redirect('statements/' . $ids[0]);
        }
        $this->flash('stmt.uploaded_many', ['count' => count($ids)]);
        return $this->redirect('statements');
    }

    public function show(Request $r): Response
    {
        $this->tenant();
        $id = $this->intParam($r, 'id');
        $import = StatementService::findImport(Tenant::id(), $id);
        if (Tenant::canWrite()) {
            StatementService::refresh(Tenant::id(), $id);
        }
        return $this->view('statements/show', [
            'import' => $import,
            'lines' => StatementService::lines(Tenant::id(), $id),
            'accounts' => AccountService::all(Tenant::id(), true),
            'check' => StatementService::balanceCheck(Tenant::id(), $import),
            'ai' => ReceiptAiService::enabled(),
        ]);
    }

    /** Book, ignore or reopen the ticked lines. */
    public function act(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        StatementService::findImport(Tenant::id(), $id);
        $sel = array_map('intval', (array) ($r->post['sel'] ?? []));
        $action = (string) $r->input('action', '');
        if (!$sel) {
            $this->flash('stmt.none_selected', [], 'error');
            return $this->redirect('statements/' . $id);
        }
        if ($action === 'ignore' || $action === 'reopen') {
            $n = StatementService::setStatus(Tenant::id(), $sel, $action === 'ignore' ? 'ignored' : 'new');
            $this->flash($action === 'ignore' ? 'stmt.ignored' : 'stmt.reopened', ['count' => $n]);
            return $this->redirect('statements/' . $id);
        }
        $choices = [];
        foreach ((array) ($r->post['acc'] ?? []) as $lid => $acc) {
            $choices[(int) $lid] = ['account' => preg_replace('/\D.*$/', '', trim((string) $acc)), 'text' => (string) ($r->post['text'][$lid] ?? '')];
        }
        $res = StatementService::book(Tenant::id(), $sel, $choices, $action === 'post');
        if ($res['created']) {
            $this->flash($action === 'post' ? 'stmt.booked_posted' : 'stmt.booked_drafts', ['count' => $res['created'], 'posted' => $res['posted']]);
        }
        foreach (array_slice($res['errors'], 0, 8) as $err) {
            \App\Core\Flash::add('error', $err);
        }
        return $this->redirect('statements/' . $id);
    }

    public function ai(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $id = $this->intParam($r, 'id');
        $n = StatementService::aiPropose(Tenant::id(), $id);
        $this->flash('stmt.ai_done', ['count' => $n]);
        return $this->redirect('statements/' . $id);
    }

    public function delete(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        StatementService::deleteImport(Tenant::id(), $this->intParam($r, 'id'));
        $this->flash('stmt.deleted', [], 'info');
        return $this->redirect('statements');
    }

    public function file(Request $r): Response
    {
        $this->tenant();
        $i = StatementService::findImport(Tenant::id(), $this->intParam($r, 'id'));
        $path = StatementService::dir() . '/' . $i['storage_path'];
        if (!$i['storage_path'] || !is_file($path)) {
            throw new \App\Core\HttpException(404);
        }
        return Response::download((string) file_get_contents($path), $i['original_name'] ?: 'kontoutdrag', $i['mime_type'] ?: 'application/octet-stream');
    }
}
