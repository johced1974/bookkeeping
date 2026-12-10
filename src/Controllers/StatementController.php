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
        $held = [];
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
            $meta = ['kind' => $kind, 'account' => $account, 'source' => 'file', 'original_name' => $f['name'], 'mime' => $mime];
            // People make mistakes: a file that looks like another company's waits for a yes.
            $issues = StatementService::ownershipIssues(Tenant::id(), $parsed, $kind, $account);
            if ($issues) {
                $held[] = $this->hold($raw, $parsed, $meta, $issues);
                continue;
            }
            if ($iid = $this->store($parsed, $meta + ['raw' => $raw])) {
                $ids[] = $iid;
            }
        }
        if ($held) {
            return $this->view('statements/confirm', ['held' => $held, 'company' => Tenant::current()]);
        }
        return $this->afterUpload($ids);
    }

    /** The answer on the "another company?" page: import the held file anyway, or drop it. */
    public function confirm(Request $r): Response
    {
        $this->tenant();
        Tenant::requireWrite();
        $token = (string) $r->input('token', '');
        $pending = $_SESSION['stmt_pending'][Tenant::id()][$token] ?? null;
        $base = self::tmpDir() . '/' . $token;
        if (!preg_match('/^[a-f0-9]{32}$/', $token) || !$pending || !is_file($base . '.json')) {
            $this->flash('sie.preview_expired', [], 'error');
            return $this->redirect('statements');
        }
        $held = json_decode((string) file_get_contents($base . '.json'), true);
        $raw = (string) @file_get_contents($base . '.raw');
        @unlink($base . '.json');
        @unlink($base . '.raw');
        unset($_SESSION['stmt_pending'][Tenant::id()][$token]);
        if ($r->input('action') !== 'import') {
            $this->flash('stmt.not_imported', ['name' => $held['meta']['original_name'] ?? ''], 'info');
            return $this->redirect('statements');
        }
        \App\Core\Audit::log(Tenant::id(), 'statement', null, 'ownership_overridden', null, ['file' => $held['meta']['original_name'] ?? '', 'issues' => $held['issues']]);
        $iid = $this->store($held['parsed'], $held['meta'] + ['raw' => $raw]);
        return $this->afterUpload($iid ? [$iid] : []);
    }

    private function store(array $parsed, array $meta): ?int
    {
        $iid = StatementService::ingest(Tenant::id(), $parsed, $meta);
        $imp = StatementService::findImport(Tenant::id(), $iid);
        if ((int) $imp['line_count'] === 0) {
            // Every line was already in an earlier file: keep the list clean.
            StatementService::deleteImport(Tenant::id(), $iid);
            $this->flash('stmt.all_dups', ['name' => $meta['original_name'], 'count' => (int) $imp['duplicate_count']], 'info');
            return null;
        }
        // Deposits that surely pay a customer invoice: register the payment now (the invoice is checked off as paid).
        if ($paid = StatementService::autoPayInvoices(Tenant::id(), $iid)) {
            $this->flash('stmt.inv_auto', ['count' => $paid]);
        }
        // Withdrawals that surely pay a supplier invoice: the bill is marked paid (payment in series E).
        if ($paidOut = StatementService::autoPaySupplierInvoices(Tenant::id(), $iid)) {
            $this->flash('stmt.sinv_auto', ['count' => $paidOut]);
        }
        // Suggest counter accounts straight away for the lines no rule or earlier booking covered.
        if (ReceiptAiService::enabled()) {
            try {
                StatementService::aiPropose(Tenant::id(), $iid);
            } catch (ValidationException $e) {
                \App\Core\Flash::add('info', t('stmt.ai_failed', ['error' => $e->translated()]));
            }
        }
        return $iid;
    }

    private function afterUpload(array $ids): Response
    {
        if (!$ids) {
            return $this->redirect('statements');
        }
        if (count($ids) === 1) {
            return $this->redirect('statements/' . $ids[0]);
        }
        $this->flash('stmt.uploaded_many', ['count' => count($ids)]);
        return $this->redirect('statements');
    }

    /** Park a file (bytes + what was read, so the AI is not asked twice) until the user answers. */
    private function hold(string $raw, array $parsed, array $meta, array $issues): array
    {
        if (!is_dir(self::tmpDir())) {
            mkdir(self::tmpDir(), 0770, true);
        }
        foreach (glob(self::tmpDir() . '/*') ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(16));
        file_put_contents(self::tmpDir() . '/' . $token . '.raw', $raw);
        file_put_contents(self::tmpDir() . '/' . $token . '.json', json_encode(['parsed' => $parsed, 'meta' => $meta, 'issues' => $issues], JSON_UNESCAPED_UNICODE));
        $_SESSION['stmt_pending'][Tenant::id()][$token] = $meta['original_name'];
        return ['token' => $token, 'meta' => $meta, 'parsed' => $parsed, 'issues' => $issues];
    }

    private static function tmpDir(): string
    {
        return rtrim((string) \App\Core\App::config('storage_path', \App\Core\App::root() . '/storage'), '/') . '/tmp/statements';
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
            'lines' => $lines = StatementService::lines(Tenant::id(), $id),
            'groups' => StatementService::groups($lines),
            'invoices' => StatementService::invoiceSummary($lines),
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
        if ($action === 'unmatched') {
            // Money nobody can place yet: bank / 2999 OBS-konto, linked to its invoice later under Omatchade betalningar.
            \App\Services\PaymentLinkService::ensureSuspenseAccount(Tenant::id());
            foreach ($sel as $lid) {
                $choices[$lid] = ['account' => (string) \App\Services\PaymentLinkService::SUSPENSE, 'text' => (string) ($r->post['text'][$lid] ?? '')];
            }
        }
        $res = StatementService::book(Tenant::id(), $sel, $choices, $action === 'post' || $action === 'unmatched');
        if ($res['created']) {
            $this->flash($action === 'unmatched' ? 'link.booked_unmatched' : ($action === 'post' ? 'stmt.booked_posted' : 'stmt.booked_drafts'), ['count' => $res['created'], 'posted' => $res['posted']]);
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
