<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;

/**
 * Kontoutdrag: bank and Skattekonto statement lines → verifikat.
 *
 * ingest() is the single entry point for lines, whatever their origin (uploaded file today, the bank API feed later):
 * each line is stored once per company + account (fingerprint), already booked lines are matched to their verifikat,
 * and the rest get a proposed counter account (rules for Skattekonto texts, open customer invoices, earlier bookings).
 * book() then creates one verifikat per line (draft or posted), which is what updates the account balances.
 */
final class StatementService
{
    public const TAX_ACCOUNT = 1630;
    public const MATCH_DAYS = 4;
    private const FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'text/csv' => 'csv', 'text/plain' => 'txt', 'text/html' => 'html', 'text/xml' => 'xml', 'application/xml' => 'xml',
        'application/zip' => 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/octet-stream' => 'bin'];
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** Bank account used by invoicing (default 1930), or 1630 for Skattekonto. */
    public static function defaultAccount(int $tenantId, string $kind): int
    {
        if ($kind === 'tax') {
            return self::TAX_ACCOUNT;
        }
        $acc = (int) (Db::value('SELECT bank_account FROM bookkeeping_invoice_settings WHERE tenant_id = ?', [$tenantId]) ?: 0);
        return $acc ?: 1930;
    }

    /** Read an uploaded file: parser first, then AI for PDFs, photos and files the parser does not know. */
    public static function read(int $tenantId, string $raw, string $filename, string $mime): array
    {
        try {
            return StatementParser::parse($raw, $filename);
        } catch (ValidationException $e) {
            if (!ReceiptAiService::enabled()) {
                throw new ValidationException(str_starts_with($mime, 'image/') || $mime === 'application/pdf' ? 'stmt.needs_ai' : 'stmt.unreadable');
            }
            return StatementAiService::extract($tenantId, $raw, $mime, $filename);
        }
    }

    /**
     * Store lines. $parsed is StatementParser's shape; $meta: kind, account, source, original_name, mime, raw (file bytes, optional).
     * Returns the import id.
     */
    public static function ingest(int $tenantId, array $parsed, array $meta): int
    {
        $kind = ($meta['kind'] ?? 'bank') === 'tax' ? 'tax' : 'bank';
        $account = (int) ($meta['account'] ?? self::defaultAccount($tenantId, $kind));
        if (!isset(AccountService::map($tenantId)[$account])) {
            throw new ValidationException('error.unknown_account', ['account' => $account, 'row' => '-']);
        }
        $lines = (array) ($parsed['lines'] ?? []);
        if (!$lines) {
            throw new ValidationException('stmt.no_lines');
        }
        $stored = null;
        if (isset($meta['raw']) && $meta['raw'] !== '') {
            $stored = self::storeFile($tenantId, (string) $meta['raw'], (string) ($meta['mime'] ?? ''));
        }
        $dates = array_column($lines, 'date');
        return Db::transaction(function () use ($tenantId, $parsed, $meta, $kind, $account, $lines, $stored, $dates) {
            $importId = Db::insert('bookkeeping_statement_imports', [
                'tenant_id' => $tenantId, 'kind' => $kind, 'account_number' => $account,
                'source' => mb_substr((string) ($meta['source'] ?? 'file'), 0, 20), 'format' => mb_substr((string) ($parsed['format'] ?? ''), 0, 20),
                'original_name' => mb_substr(basename(str_replace('\\', '/', (string) ($meta['original_name'] ?? ''))), 0, 255),
                'mime_type' => mb_substr((string) ($meta['mime'] ?? ''), 0, 100),
                'sha256' => $stored['sha256'] ?? null, 'storage_path' => $stored['path'] ?? null,
                'account_ref' => mb_substr((string) ($parsed['account_ref'] ?? ''), 0, 64),
                'period_from' => min($dates), 'period_to' => max($dates),
                'opening_balance_ore' => $parsed['opening'] ?? null, 'closing_balance_ore' => $parsed['closing'] ?? null,
                'notes' => ($parsed['notes'] ?? '') !== '' ? $parsed['notes'] : null,
                'created_by' => Auth::id(),
            ]);
            $seen = [];
            $new = $dup = 0;
            foreach ($lines as $l) {
                $fp = self::fingerprint($l, $seen);
                if (Db::value('SELECT 1 FROM bookkeeping_statement_lines WHERE tenant_id = ? AND account_number = ? AND fingerprint = ?', [$tenantId, $account, $fp])) {
                    $dup++;
                    continue;
                }
                Db::insert('bookkeeping_statement_lines', [
                    'tenant_id' => $tenantId, 'import_id' => $importId, 'account_number' => $account,
                    'booking_date' => $l['date'], 'value_date' => $l['value_date'] ?? null,
                    'amount_ore' => (int) $l['amount'], 'balance_ore' => $l['balance'] ?? null,
                    'text' => mb_substr(trim((string) ($l['text'] ?? '')), 0, 255),
                    'counterparty' => mb_substr(trim((string) ($l['counterparty'] ?? '')), 0, 191),
                    'reference' => mb_substr(trim((string) ($l['reference'] ?? '')), 0, 100),
                    'fingerprint' => $fp,
                ]);
                $new++;
            }
            Db::update('bookkeeping_statement_imports', ['line_count' => $new, 'duplicate_count' => $dup], ['id' => $importId]);
            Audit::log($tenantId, 'statement', $importId, 'imported', null, ['kind' => $kind, 'account' => $account, 'lines' => $new, 'duplicates' => $dup, 'file' => $meta['original_name'] ?? '']);
            self::refresh($tenantId, $importId);
            return $importId;
        });
    }

    /**
     * Does the file look like it belongs to another company? Compares the holder's org.nr and name, and the account
     * number, with the open company, its earlier uploads and the user's other companies. Returns [[key, params], ...];
     * empty when nothing points elsewhere (a file without these details is never flagged).
     */
    public static function ownershipIssues(int $tenantId, array $parsed, string $kind, int $account): array
    {
        $issues = [];
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $mine = OrgNr::normalize((string) $tenant['org_nr']);
        $fileOrg = OrgNr::normalize((string) ($parsed['holder_orgnr'] ?? ''));
        $fileName = trim((string) ($parsed['holder_name'] ?? ''));
        $other = function (string $sql, array $p): ?string {
            // Only companies this user is a member of are named; anything else stays anonymous.
            $uid = Auth::id();
            $row = $uid ? Db::one($sql . ' AND EXISTS (SELECT 1 FROM bookkeeping_memberships m WHERE m.tenant_id = t.id AND m.user_id = ?) LIMIT 1', [...$p, $uid]) : null;
            return $row['name'] ?? null;
        };
        if ($fileOrg && $mine && $fileOrg !== $mine) {
            $name = $other('SELECT t.name FROM bookkeeping_tenants t WHERE t.id <> ? AND REPLACE(t.org_nr, \'-\', \'\') IN (?, ?)', [$tenantId, str_replace('-', '', $fileOrg), '19' . str_replace('-', '', $fileOrg)]);
            $issues[] = ['stmt.own_orgnr', ['found' => $fileOrg . ($fileName !== '' ? ' ' . $fileName : ''), 'expected' => $mine]];
            if ($name) {
                $issues[] = ['stmt.own_is_other', ['company' => $name]];
            }
        } elseif (!$fileOrg && $fileName !== '' && !self::sameName($fileName, (string) $tenant['name'])) {
            $issues[] = ['stmt.own_name', ['found' => $fileName, 'expected' => $tenant['name']]];
        }
        $ref = preg_replace('/\D/', '', (string) ($parsed['account_ref'] ?? '')) ?? '';
        if ($kind === 'bank' && strlen($ref) >= 6) {
            $tail = substr($ref, -7);
            $usedElsewhere = $other(
                'SELECT t.name FROM bookkeeping_statement_imports i JOIN bookkeeping_tenants t ON t.id = i.tenant_id
                 WHERE i.tenant_id <> ? AND i.account_ref <> \'\' AND RIGHT(REGEXP_REPLACE(i.account_ref, \'[^0-9]\', \'\'), 7) = ?', [$tenantId, $tail]
            );
            if ($usedElsewhere) {
                $issues[] = ['stmt.own_account_other', ['account' => $parsed['account_ref'], 'company' => $usedElsewhere]];
            } else {
                $known = array_values(array_unique(array_filter(array_map(
                    fn ($r) => (string) $r,
                    array_column(Db::all('SELECT account_ref FROM bookkeeping_statement_imports WHERE tenant_id = ? AND account_number = ? AND account_ref <> \'\'', [$tenantId, $account]), 'account_ref')
                ))));
                $iban = preg_replace('/\D/', '', (string) $tenant['iban']) ?? '';
                $matchesKnown = false;
                foreach ($known as $k) {
                    $matchesKnown = $matchesKnown || substr(preg_replace('/\D/', '', $k) ?? '', -7) === $tail;
                }
                $matchesIban = strlen($iban) >= 7 && substr($iban, -7) === $tail;
                if (!$matchesKnown && !$matchesIban && ($known || strlen($iban) >= 7)) {
                    $issues[] = ['stmt.own_account_new', ['account' => $parsed['account_ref'], 'known' => $known ? implode(', ', $known) : $tenant['iban']]];
                }
            }
        }
        return $issues;
    }

    /** "Testbolaget AB" vs "TESTBOLAGET i Sverige AB": same when one name's main words are all in the other. */
    public static function sameName(string $a, string $b): bool
    {
        $words = function (string $s): array {
            $s = mb_strtolower($s);
            $s = (string) preg_replace('/\b(ab|aktiebolag|hb|kb|handelsbolag|ek ?för|ekonomisk förening|enskild firma|ef|publ|i|och|&)\b/u', ' ', $s);
            return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $s) ?: [], fn ($w) => mb_strlen($w) >= 2));
        };
        $x = $words($a);
        $y = $words($b);
        if (!$x || !$y) {
            return true;
        }
        return !array_diff($x, $y) || !array_diff($y, $x);
    }

    /**
     * Same line in two overlapping files → same fingerprint. The bank's own reference wins; otherwise date, amount, text,
     * balance and the number of identical lines before it in the file (two equal coffees on one day are two lines).
     */
    private static function fingerprint(array $l, array &$seen): string
    {
        if (($l['ref'] ?? '') !== '') {
            return sha1('ref|' . $l['ref']);
        }
        $base = $l['date'] . '|' . (int) $l['amount'] . '|' . mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($l['text'] ?? ''))));
        if (($l['balance'] ?? null) !== null) {
            $base .= '|b' . (int) $l['balance'];
        }
        $n = $seen[$base] = ($seen[$base] ?? 0) + 1;
        return sha1($base . '|' . $n);
    }

    private static function storeFile(int $tenantId, string $raw, string $mime): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new ValidationException('error.attachment_size');
        }
        $sha = hash('sha256', $raw);
        $rel = $tenantId . '/' . $sha . '.' . (self::FILE_TYPES[$mime] ?? 'bin');
        $abs = self::dir() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) {
            throw new \RuntimeException('Cannot create statement directory');
        }
        if (!is_file($abs)) {
            file_put_contents($abs, $raw);
        }
        return ['sha256' => $sha, 'path' => $rel];
    }

    public static function dir(): string
    {
        return rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/statements';
    }

    // ------------------------------------------------------------------ matching and proposals

    /**
     * Bring the lines of an import up to date: a deleted draft frees its line again, open lines are matched to
     * existing verifikat on the account, and lines without a proposal get one.
     */
    public static function refresh(int $tenantId, int $importId): void
    {
        Db::run(
            "UPDATE bookkeeping_statement_lines l LEFT JOIN bookkeeping_vouchers v ON v.id = l.voucher_id
             SET l.status = 'new', l.voucher_id = NULL WHERE l.tenant_id = ? AND l.import_id = ? AND l.status IN ('booked','matched') AND v.id IS NULL",
            [$tenantId, $importId]
        );
        $import = self::findImport($tenantId, $importId);
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $accounts = AccountService::map($tenantId);
        foreach (Db::all("SELECT * FROM bookkeeping_statement_lines WHERE tenant_id = ? AND import_id = ? AND status = 'new' ORDER BY booking_date, id", [$tenantId, $importId]) as $l) {
            if ($vid = self::findMatch($tenantId, $l)) {
                Db::update('bookkeeping_statement_lines', ['status' => 'matched', 'voucher_id' => $vid], ['id' => $l['id']]);
                continue;
            }
            if ($l['proposal_json'] === null) {
                $p = self::propose($tenantId, $tenant, $import['kind'], $l, $accounts);
                Db::update('bookkeeping_statement_lines', ['proposal_json' => json_encode($p, JSON_UNESCAPED_UNICODE), 'invoice_id' => $p['invoice_id'] ?? null], ['id' => $l['id']]);
            }
        }
    }

    /** A verifikat with the same amount on the same account within a few days that no other line is linked to. */
    private static function findMatch(int $tenantId, array $l): ?int
    {
        $v = Db::one(
            'SELECT v.id, ABS(DATEDIFF(v.voucher_date, ?)) AS dist FROM bookkeeping_vouchers v
             JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id AND r.account_number = ?
             WHERE v.tenant_id = ? AND v.voucher_date BETWEEN DATE_SUB(?, INTERVAL ' . self::MATCH_DAYS . ' DAY) AND DATE_ADD(?, INTERVAL ' . self::MATCH_DAYS . ' DAY)
               AND NOT EXISTS (SELECT 1 FROM bookkeeping_statement_lines x WHERE x.voucher_id = v.id AND x.account_number = ? AND x.id <> ?)
             GROUP BY v.id HAVING SUM(r.debit_ore) - SUM(r.credit_ore) = ?
             ORDER BY dist, v.id LIMIT 1',
            [$l['booking_date'], $l['account_number'], $tenantId, $l['booking_date'], $l['booking_date'], $l['account_number'], $l['id'], (int) $l['amount_ore']]
        );
        return $v ? (int) $v['id'] : null;
    }

    /** Skattekonto texts → counter account. */
    public static function taxRule(string $text, string $legalForm, int $amount): ?array
    {
        $t = mb_strtolower($text);
        $rules = [
            ['/inbetalning|insättning/u', 1930, 'Inbetalning till skattekonto'],
            ['/utbetalning|återbetalning|utbetalt/u', 1930, 'Utbetalning från skattekonto'],
            ['/kostnadsränta/u', 8423, 'Kostnadsränta skattekonto'],
            ['/intäktsränta/u', 8314, 'Intäktsränta skattekonto'],
            ['/förseningsavgift|skattetillägg|kontrollavgift/u', 6992, 'Avgift Skatteverket'],
            ['/arbetsgivaravgift/u', 2731, 'Arbetsgivaravgifter'],
            ['/avdragen skatt/u', 2710, 'Avdragen skatt'],
            ['/\bmoms\b|mervärdesskatt/u', 2650, 'Moms'],
            ['/slutlig skatt|slutskatt|kvarskatt|överskjutande skatt/u', $legalForm === 'AB' ? 2512 : 2013, 'Slutlig skatt'],
            ['/preliminärskatt|f-skatt|särskild inkomstskatt|debiterad prel/u', $legalForm === 'AB' ? 2518 : 2013, 'Preliminärskatt'],
        ];
        foreach ($rules as [$re, $acc, $label]) {
            if (preg_match($re, $t)) {
                return ['account' => $acc, 'text' => 'Skattekonto: ' . ($text !== '' ? $text : $label), 'reason' => 'rule'];
            }
        }
        return null;
    }

    /** Words that identify a counterparty in a bank text ("KORTKÖP 260112 ICA MAXI" → "ica maxi"). */
    public static function key(string $text): string
    {
        $t = mb_strtolower($text);
        $t = preg_replace('/\b(kortköp|köp|kort|betalning|bg|pg|bankgiro|plusgiro|autogiro|swish|överföring|insättning|uttag|lön|ref|reservation|res|e-faktura)\b/u', ' ', $t);
        $t = preg_replace('/[^a-zåäöéü ]+/u', ' ', (string) $t);
        $words = array_values(array_filter(explode(' ', (string) $t), fn ($w) => mb_strlen($w) >= 2));
        return implode(' ', array_slice($words, 0, 2));
    }

    private static function propose(int $tenantId, array $tenant, string $kind, array $l, array $accounts): array
    {
        $amount = (int) $l['amount_ore'];
        $text = trim($l['text'] . ($l['counterparty'] !== '' && stripos($l['text'], $l['counterparty']) === false ? ' ' . $l['counterparty'] : ''));
        $ok = fn (?array $p) => $p && isset($accounts[(int) $p['account']]) && (int) $p['account'] !== (int) $l['account_number'] ? $p : null;

        if ($kind === 'tax') {
            if ($p = $ok(self::taxRule($l['text'], (string) $tenant['legal_form'], $amount))) {
                return $p;
            }
        } else {
            if ($amount > 0 && ($m = self::matchInvoice($tenantId, $l))) {
                $inv = $m['invoice'];
                return ['account' => 1510, 'text' => 'Inbetalning faktura ' . $inv['number'] . ' ' . $inv['customer_name'], 'reason' => 'invoice',
                        'invoice_id' => (int) $inv['id'], 'match' => $m['how'], 'confident' => $m['confident']];
            }
            if ($amount < 0 && ($m = SupplierInvoiceService::matchPayment($tenantId, $l))) {
                $si = $m['invoice'];
                return ['account' => SupplierInvoiceService::DEBT_ACCOUNT, 'text' => trim('Betalning lev.faktura ' . $si['invoice_number'] . ' ' . $si['supplier_name']),
                        'reason' => 'supplier_invoice', 'supplier_invoice_id' => (int) $si['id'], 'match' => $m['how'], 'confident' => $m['confident']];
            }
            if (preg_match('/skatteverket|skattekonto|\bskv\b/iu', $text) && ($p = $ok(['account' => self::TAX_ACCOUNT, 'text' => 'Skattekonto', 'reason' => 'rule']))) {
                return $p;
            }
        }
        if ($p = $ok(self::fromHistory($tenantId, $l, $text))) {
            return $p;
        }
        if ($kind === 'bank') {
            $lt = mb_strtolower($text);
            if (preg_match('/ränta/u', $lt) && ($p = $ok(['account' => $amount > 0 ? 8310 : 8410, 'text' => $text, 'reason' => 'rule']))) {
                return $p;
            }
            if ($amount < 0 && preg_match('/avgift|pris för|prisavi|bankkostnad|årsavgift|månadsavgift|paketpris|kontoavgift|kortavgift/u', $lt) && ($p = $ok(['account' => 6570, 'text' => $text, 'reason' => 'rule']))) {
                return $p;
            }
        }
        return ['account' => null, 'text' => $text, 'reason' => 'none'];
    }

    /** The counter account used last time for the same counterparty: booked statement lines first, then verifikat texts. */
    private static function fromHistory(int $tenantId, array $l, string $text): ?array
    {
        $key = self::key($text);
        if ($key === '') {
            return null;
        }
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $key) . '%';
        $v = Db::one(
            "SELECT v.id, v.description FROM bookkeeping_statement_lines x JOIN bookkeeping_vouchers v ON v.id = x.voucher_id
             WHERE x.tenant_id = ? AND x.account_number = ? AND x.status = 'booked' AND x.id <> ? AND LOWER(CONCAT(x.text, ' ', x.counterparty)) LIKE ?
             ORDER BY v.voucher_date DESC, v.id DESC LIMIT 1",
            [$tenantId, $l['account_number'], $l['id'], $like]
        ) ?? Db::one(
            "SELECT v.id, v.description FROM bookkeeping_vouchers v
             WHERE v.tenant_id = ? AND v.status = 'posted' AND LOWER(v.description) LIKE ?
               AND EXISTS (SELECT 1 FROM bookkeeping_voucher_rows r WHERE r.voucher_id = v.id AND r.account_number = ?)
             ORDER BY v.voucher_date DESC, v.id DESC LIMIT 1",
            [$tenantId, $like, $l['account_number']]
        );
        if (!$v) {
            return null;
        }
        // The biggest row that is not the statement account and not VAT.
        $acc = Db::value(
            'SELECT account_number FROM bookkeeping_voucher_rows WHERE voucher_id = ? AND account_number IS NOT NULL AND account_number <> ?
             AND NOT (account_number BETWEEN 2600 AND 2699) ORDER BY (debit_ore + credit_ore) DESC LIMIT 1',
            [$v['id'], $l['account_number']]
        );
        return $acc ? ['account' => (int) $acc, 'text' => $text, 'reason' => 'history', 'from_voucher' => (int) $v['id']] : null;
    }

    /**
     * The customer invoice a deposit pays. Strong matches: the invoice's OCR or number in the text/reference (whatever
     * the amount), or the exact amount from a customer named in the text. Weaker: exact amount alone (one candidate),
     * or the only open invoice of a customer named in the text. Returns ['invoice', 'how', 'confident'] or null.
     */
    public static function matchInvoice(int $tenantId, array $l): ?array
    {
        try {
            $all = Db::all("SELECT id, number, ocr, customer_name, status, total_ore, paid_ore, total_ore - paid_ore AS remaining FROM bookkeeping_invoices
                            WHERE tenant_id = ? AND kind = 'invoice' AND status IN ('issued','paid') AND number IS NOT NULL ORDER BY id DESC LIMIT 2000", [$tenantId]);
        } catch (\PDOException) {
            return null;
        }
        $amount = (int) $l['amount_ore'];
        $digits = ' ' . preg_replace('/\D+/', ' ', $l['text'] . ' ' . $l['reference'] . ' ' . $l['counterparty']) . ' ';
        $words = ' ' . mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $l['text'] . ' ' . $l['counterparty'] . ' ' . $l['reference'])) . ' ';
        $named = function (array $inv) use ($words): bool {
            $name = mb_strtolower((string) preg_replace('/\b(ab|aktiebolag|hb|kb|ek för|i)\b/iu', ' ', (string) $inv['customer_name']));
            $parts = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $name) ?: [], fn ($w) => mb_strlen($w) >= 3);
            return $parts && !array_filter($parts, fn ($w) => !str_contains($words, ' ' . $w . ' '));
        };
        // 1. OCR or invoice number in the text: an open invoice first, else an already paid one (double payment).
        $byRef = array_values(array_filter($all, fn ($i) => ($i['ocr'] !== '' && str_contains($digits, ' ' . $i['ocr'] . ' '))
            || (strlen((string) $i['number']) >= 4 && str_contains($digits, ' ' . $i['number'] . ' '))
            || preg_match('/\b(faktura|fakt|fakturanr|fnr|inv|invoice|nr)\.?\s*#?\s*' . (int) $i['number'] . '\b/iu', $l['text'] . ' ' . $l['reference'])));
        usort($byRef, fn ($a, $b) => ($a['status'] === 'issued' ? 0 : 1) <=> ($b['status'] === 'issued' ? 0 : 1));
        if ($byRef) {
            return ['invoice' => $byRef[0], 'how' => 'reference', 'confident' => true];
        }
        $open = array_values(array_filter($all, fn ($i) => $i['status'] === 'issued' && (int) $i['remaining'] > 0));
        $exact = array_values(array_filter($open, fn ($i) => (int) $i['remaining'] === $amount));
        $exactNamed = array_values(array_filter($exact, $named));
        if (count($exactNamed) === 1) {
            return ['invoice' => $exactNamed[0], 'how' => 'amount_name', 'confident' => true];
        }
        if (count($exact) === 1) {
            return ['invoice' => $exact[0], 'how' => 'amount', 'confident' => false];
        }
        $namedOpen = array_values(array_filter($open, $named));
        if (count($namedOpen) === 1) {
            return ['invoice' => $namedOpen[0], 'how' => 'name', 'confident' => false];
        }
        return null;
    }

    /**
     * Register a deposit as payment of a customer invoice. Paid in full, part payment (the rest stays open),
     * overpayment (the excess on 2420 Förskott från kunder) or an invoice that was already paid (all on 2420).
     * The outcome is kept on the line for the summary. Returns the main voucher id.
     */
    public static function payInvoice(int $tenantId, array $l, int $invoiceId): int
    {
        return Db::transaction(function () use ($tenantId, $l, $invoiceId) {
            $series = InvoiceService::paymentSeries($tenantId);
            $inv = Db::one('SELECT * FROM bookkeeping_invoices WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $invoiceId]);
            if (!$inv) {
                throw new HttpException(404);
            }
            $amount = (int) $l['amount_ore'];
            $remaining = (int) $inv['total_ore'] - (int) $inv['paid_ore'];
            $applied = $inv['status'] === 'issued' && $remaining > 0 ? min($amount, $remaining) : 0;
            $vid = $excessVid = null;
            if ($applied > 0) {
                $pid = InvoiceService::registerPayment($tenantId, $invoiceId, $l['booking_date'], $applied, (int) $l['account_number'], 'Kontoutdrag');
                $vid = (int) Db::value('SELECT voucher_id FROM bookkeeping_invoice_payments WHERE id = ?', [$pid]);
            }
            $excess = $amount - $applied;
            if ($excess > 0) {
                $excessVid = VoucherService::createPosted($tenantId, [
                    'date' => $l['booking_date'], 'series' => $series,
                    'description' => ($applied ? 'Överbetalning faktura ' : 'Inbetalning, faktura redan betald ') . $inv['number'] . ' ' . $inv['customer_name'],
                    'rows' => [
                        ['account' => (string) $l['account_number'], 'debit' => Money::toDecimal($excess), 'credit' => ''],
                        ['account' => '2420', 'debit' => '', 'credit' => Money::toDecimal($excess)],
                    ],
                ], 'statement');
            }
            $result = [
                'invoice_id' => $invoiceId, 'number' => (int) $inv['number'], 'customer' => (string) $inv['customer_name'],
                'total' => (int) $inv['total_ore'], 'received' => $amount, 'applied' => $applied, 'excess' => $excess,
                'remaining' => $remaining - $applied, 'excess_voucher_id' => $excessVid,
                'outcome' => $applied === 0 ? 'already_paid' : ($excess > 0 ? 'overpaid' : ($applied < $remaining ? 'partial' : 'paid')),
            ];
            $p = json_decode((string) ($l['proposal_json'] ?? ''), true) ?: [];
            Db::update('bookkeeping_statement_lines', ['status' => 'booked', 'voucher_id' => $vid ?? $excessVid, 'invoice_id' => $invoiceId,
                'proposal_json' => json_encode(['invoice_result' => $result] + $p, JSON_UNESCAPED_UNICODE)], ['id' => $l['id']]);
            return (int) ($vid ?? $excessVid);
        });
    }

    /** Book the deposits that surely pay an invoice (OCR/number, or exact amount from the named customer). Returns how many. */
    public static function autoPayInvoices(int $tenantId, int $importId): int
    {
        $n = 0;
        foreach (Db::all("SELECT l.* FROM bookkeeping_statement_lines l JOIN bookkeeping_statement_imports i ON i.id = l.import_id
                          WHERE l.tenant_id = ? AND l.import_id = ? AND l.status = 'new' AND i.kind = 'bank' AND l.invoice_id IS NOT NULL AND l.amount_ore > 0
                          ORDER BY l.booking_date, l.id", [$tenantId, $importId]) as $l) {
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            if (empty($p['confident'])) {
                continue;
            }
            try {
                self::payInvoice($tenantId, $l, (int) $l['invoice_id']);
                $n++;
            } catch (ValidationException) {
                // e.g. a locked period: left open for the user.
            }
        }
        if ($n) {
            Audit::log($tenantId, 'statement', $importId, 'invoices_paid', null, ['count' => $n]);
        }
        return $n;
    }

    /** Book a withdrawal as the payment of a supplier invoice and link the line to the payment verifikat. */
    public static function paySupplierInvoice(int $tenantId, array $l, int $supplierInvoiceId): int
    {
        return Db::transaction(function () use ($tenantId, $l, $supplierInvoiceId) {
            $vid = SupplierInvoiceService::registerPayment($tenantId, $supplierInvoiceId, $l['booking_date'], (int) $l['account_number'], -(int) $l['amount_ore'], 'statement');
            Db::update('bookkeeping_statement_lines', ['status' => 'booked', 'voucher_id' => $vid], ['id' => $l['id']]);
            return $vid;
        });
    }

    /** Book the withdrawals that surely pay a supplier invoice (OCR/invoice number, or exact amount to the named supplier). */
    public static function autoPaySupplierInvoices(int $tenantId, int $importId): int
    {
        $n = 0;
        foreach (Db::all("SELECT l.* FROM bookkeeping_statement_lines l JOIN bookkeeping_statement_imports i ON i.id = l.import_id
                          WHERE l.tenant_id = ? AND l.import_id = ? AND l.status = 'new' AND i.kind = 'bank' AND l.amount_ore < 0
                          ORDER BY l.booking_date, l.id", [$tenantId, $importId]) as $l) {
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            if (($p['reason'] ?? '') !== 'supplier_invoice' || empty($p['confident']) || empty($p['supplier_invoice_id'])) {
                continue;
            }
            try {
                self::paySupplierInvoice($tenantId, $l, (int) $p['supplier_invoice_id']);
                $n++;
            } catch (ValidationException) {
                // e.g. already paid by hand, or a locked period: left open for the user.
            }
        }
        if ($n) {
            Audit::log($tenantId, 'statement', $importId, 'supplier_invoices_paid', null, ['count' => $n]);
        }
        return $n;
    }

    /** Invoice outcomes of an import's lines, for the summary: [outcome => [result, ...]]. */
    public static function invoiceSummary(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            if (!empty($p['invoice_result']) && $l['status'] === 'booked') {
                $out[$p['invoice_result']['outcome']][] = $p['invoice_result'] + ['date' => $l['booking_date']];
            } elseif ($l['status'] === 'new' && ($p['reason'] ?? '') === 'invoice' && empty($p['confident'])) {
                $out['to_check'][] = ['invoice_id' => (int) $p['invoice_id'], 'text' => $p['text'], 'received' => (int) $l['amount_ore'], 'date' => $l['booking_date'], 'match' => $p['match'] ?? ''];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ booking

    /**
     * Verifikat rows for a line: the statement account gets the amount, the counter account the opposite side,
     * split into net + VAT when the counter account has a VAT rate (bank lines in a VAT-registered company).
     */
    public static function rowsFor(int $tenantId, array $l, ?int $counter, string $kind): array
    {
        $amount = (int) $l['amount_ore'];
        $abs = abs($amount);
        $side = fn (int $ore, bool $debit) => ['debit' => $debit ? Money::toDecimal($ore) : '', 'credit' => $debit ? '' : Money::toDecimal($ore)];
        $rows = [['account' => (string) $l['account_number'], 'description' => ''] + $side($abs, $amount > 0)];
        $vat = 0;
        $vatAcc = null;
        if ($counter && $kind === 'bank') {
            $acc = AccountService::map($tenantId)[$counter] ?? null;
            $registered = (int) Db::value('SELECT vat_registered FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
            $rate = $acc && $acc['vat_rate'] !== null ? (int) $acc['vat_rate'] : 0;
            if ($registered && $rate > 0) {
                $vat = (int) round($abs * $rate / (100 + $rate));
                $vatAcc = AccountService::vatAccountFor($counter, $rate);
            }
        }
        $rows[] = ['account' => $counter ? (string) $counter : '', 'description' => ''] + $side($abs - $vat, $amount < 0);
        if ($vat) {
            $rows[] = ['account' => (string) $vatAcc, 'description' => ''] + $side($vat, $amount < 0);
        }
        return $rows;
    }

    /**
     * Create verifikat for lines. $choices: [lineId => ['account' => '6570', 'text' => '...']] (from the review table).
     * $post: book directly (complete lines) instead of drafts. Returns ['created' => n, 'posted' => n, 'errors' => [msg...]].
     */
    public static function book(int $tenantId, array $lineIds, array $choices, bool $post, ?string $series = null): array
    {
        $res = ['created' => 0, 'posted' => 0, 'errors' => []];
        foreach (array_unique(array_map('intval', $lineIds)) as $id) {
            $l = Db::one('SELECT l.*, i.kind FROM bookkeeping_statement_lines l JOIN bookkeeping_statement_imports i ON i.id = l.import_id WHERE l.tenant_id = ? AND l.id = ?', [$tenantId, $id]);
            if (!$l || $l['status'] !== 'new') {
                continue;
            }
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            $c = $choices[$id] ?? [];
            $accIn = trim((string) ($c['account'] ?? ($p['account'] ?? '')));
            $counter = ctype_digit($accIn) ? (int) $accIn : null;
            $text = trim((string) ($c['text'] ?? '')) ?: (string) ($p['text'] ?? $l['text']);
            try {
                // A payment of a supplier invoice marks the bill paid (series E, 2440 against the bank).
                if ($counter === SupplierInvoiceService::DEBT_ACCOUNT && ($p['reason'] ?? '') === 'supplier_invoice' && !empty($p['supplier_invoice_id'])
                    && (int) $l['amount_ore'] < 0 && $l['kind'] === 'bank') {
                    self::paySupplierInvoice($tenantId, $l, (int) $p['supplier_invoice_id']);
                    $res['posted']++;
                    $res['created']++;
                    continue;
                }
                // A customer payment goes through invoicing, so the invoice is marked paid as well.
                if ($l['invoice_id'] && $counter === 1510 && ($p['reason'] ?? '') === 'invoice' && (int) $l['amount_ore'] > 0) {
                    self::payInvoice($tenantId, $l, (int) $l['invoice_id']);
                    $res['posted']++;
                    $res['created']++;
                    continue;
                } else {
                    $rows = self::rowsFor($tenantId, $l, $counter, $l['kind']);
                    // Series by kind (supplier payment → E, customer payment → C, ...) unless the caller fixed one.
                    $input = ['date' => $l['booking_date'], 'series' => $series ?? VoucherSeries::pick($tenantId, VoucherSeries::classify($rows)),
                              'description' => mb_substr($text !== '' ? $text : 'Kontoutdrag', 0, 255), 'rows' => $rows];
                    if ($post && $counter) {
                        $vid = VoucherService::createPosted($tenantId, $input, 'statement');
                        $res['posted']++;
                    } else {
                        $vid = VoucherService::createDraft($tenantId, $input, true);
                        Db::update('bookkeeping_vouchers', ['source' => 'statement'], ['id' => $vid]);
                    }
                }
                Db::update('bookkeeping_statement_lines', ['status' => 'booked', 'voucher_id' => $vid], ['id' => $id]);
                $res['created']++;
            } catch (ValidationException $e) {
                $res['errors'][] = $l['booking_date'] . ' ' . money((int) $l['amount_ore']) . ': ' . \App\Core\I18n::get($e->messageKey, $e->params);
            }
        }
        if ($res['created']) {
            Audit::log($tenantId, 'statement', null, 'booked', null, ['lines' => $res['created'], 'posted' => $res['posted']]);
        }
        return $res;
    }

    public static function setStatus(int $tenantId, array $lineIds, string $status): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $lineIds)) as $id) {
            if ($status === 'ignored') {
                $n += Db::run("UPDATE bookkeeping_statement_lines SET status = 'ignored' WHERE tenant_id = ? AND id = ? AND status = 'new'", [$tenantId, $id])->rowCount();
            } else {
                // Back to open: ignored lines, and matches the user says are wrong (the verifikat itself is untouched).
                $n += Db::run("UPDATE bookkeeping_statement_lines SET status = 'new', voucher_id = NULL WHERE tenant_id = ? AND id = ? AND status IN ('ignored','matched')", [$tenantId, $id])->rowCount();
            }
        }
        return $n;
    }

    /** Store AI account proposals for open lines without one (in batches). Returns how many got a proposal. */
    public static function aiPropose(int $tenantId, int $importId): int
    {
        $import = self::findImport($tenantId, $importId);
        $lines = [];
        foreach (Db::all("SELECT * FROM bookkeeping_statement_lines WHERE tenant_id = ? AND import_id = ? AND status = 'new' ORDER BY booking_date, id", [$tenantId, $importId]) as $l) {
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            if (empty($p['account'])) {
                $lines[(int) $l['id']] = $l;
            }
        }
        // What the company chose before, so the AI follows its habits.
        $examples = Db::all(
            "SELECT x.text, x.counterparty, x.amount_ore, r.account_number FROM bookkeeping_statement_lines x
             JOIN bookkeeping_voucher_rows r ON r.voucher_id = x.voucher_id AND r.account_number <> x.account_number AND NOT (r.account_number BETWEEN 2600 AND 2699)
             WHERE x.tenant_id = ? AND x.account_number = ? AND x.status = 'booked' ORDER BY x.id DESC LIMIT 40",
            [$tenantId, $import['account_number']]
        );
        $n = 0;
        foreach (array_slice(array_chunk($lines, 120, true), 0, 4) as $chunk) {
            $out = StatementAiService::suggestAccounts($tenantId, $import['kind'], (int) $import['account_number'], $chunk, $examples);
            foreach ($out as $id => $s) {
                Db::update('bookkeeping_statement_lines', ['proposal_json' => json_encode(['account' => $s['account'], 'text' => $s['text'] ?: $chunk[$id]['text'], 'reason' => 'ai', 'note' => $s['note']], JSON_UNESCAPED_UNICODE)], ['id' => $id]);
                $n++;
            }
        }
        return $n;
    }

    /**
     * Lines that are "the same kind" and usually share a counter account: Swish/insättning by type,
     * everything else by counterparty, always split by direction (money in / out).
     */
    public static function groupKey(array $l): string
    {
        $t = mb_strtolower(trim($l['text'] . ' ' . $l['counterparty']));
        $dir = (int) $l['amount_ore'] > 0 ? 'in' : 'out';
        if (preg_match('/^(swish|insättning|överföring|lön|autogiro|e-faktura)\b/u', $t, $m)) {
            return $m[1] . '|' . $dir;
        }
        $k = self::key($t);
        return $k === '' ? '' : $k . '|' . $dir;
    }

    /** Groups of 2+ open lines sharing groupKey: [key => ['label','dir','ids'=>[], 'total','account'(most common proposal)]]. */
    public static function groups(array $lines): array
    {
        $g = [];
        foreach ($lines as $l) {
            if ($l['status'] !== 'new' || ($k = self::groupKey($l)) === '') {
                continue;
            }
            $g[$k] ??= ['label' => '', 'dir' => explode('|', $k)[1], 'ids' => [], 'total' => 0, 'accounts' => []];
            $g[$k]['ids'][] = (int) $l['id'];
            $g[$k]['total'] += (int) $l['amount_ore'];
            $g[$k]['label'] = $g[$k]['label'] ?: ucfirst(explode('|', $k)[0]);
            $p = json_decode((string) $l['proposal_json'], true) ?: [];
            if (!empty($p['account'])) {
                $g[$k]['accounts'][(int) $p['account']] = ($g[$k]['accounts'][(int) $p['account']] ?? 0) + 1;
            }
        }
        $g = array_filter($g, fn ($x) => count($x['ids']) >= 2);
        foreach ($g as &$x) {
            arsort($x['accounts']);
            $x['account'] = $x['accounts'] ? (int) array_key_first($x['accounts']) : null;
        }
        unset($x);
        uasort($g, fn ($a, $b) => count($b['ids']) <=> count($a['ids']));
        return $g;
    }

    // ------------------------------------------------------------------ reading

    public static function findImport(int $tenantId, int $id): array
    {
        $i = Db::one('SELECT * FROM bookkeeping_statement_imports WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
        if (!$i) {
            throw new HttpException(404);
        }
        return $i;
    }

    public static function imports(int $tenantId): array
    {
        return Db::all(
            "SELECT i.*, COUNT(l.id) AS lines_now, SUM(l.status = 'new') AS open_lines, SUM(l.status IN ('booked','matched')) AS done_lines
             FROM bookkeeping_statement_imports i LEFT JOIN bookkeeping_statement_lines l ON l.import_id = i.id
             WHERE i.tenant_id = ? GROUP BY i.id ORDER BY i.created_at DESC, i.id DESC",
            [$tenantId]
        );
    }

    public static function lines(int $tenantId, int $importId): array
    {
        return Db::all(
            'SELECT l.*, v.series, v.number, v.status AS voucher_status, v.description AS voucher_description
             FROM bookkeeping_statement_lines l LEFT JOIN bookkeeping_vouchers v ON v.id = l.voucher_id
             WHERE l.tenant_id = ? AND l.import_id = ? ORDER BY l.booking_date, l.id',
            [$tenantId, $importId]
        );
    }

    /**
     * Statement balance vs the books: account balance (IB + all verifikat incl. drafts from this file) at the last date,
     * and the opening balance vs IB when the file starts on the first day of a fiscal year.
     */
    public static function balanceCheck(int $tenantId, array $import): array
    {
        $out = ['closing' => null, 'opening' => null];
        $acc = (int) $import['account_number'];
        if ($import['period_to'] && ($year = FiscalYearService::forDate($tenantId, $import['period_to']))) {
            $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id'])[$acc] ?? 0;
            $sum = (int) Db::value(
                "SELECT COALESCE(SUM(r.debit_ore - r.credit_ore), 0) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
                 WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND r.account_number = ? AND v.voucher_date <= ? AND v.status = 'posted'",
                [$tenantId, $year['id'], $acc, $import['period_to']]
            );
            if ($import['closing_balance_ore'] !== null) {
                $out['closing'] = ['date' => $import['period_to'], 'file' => (int) $import['closing_balance_ore'], 'books' => $ib + $sum, 'year_id' => (int) $year['id']];
            }
        }
        if ($import['opening_balance_ore'] !== null && $import['period_from'] && ($year = FiscalYearService::forDate($tenantId, $import['period_from']))) {
            $before = (int) Db::value(
                "SELECT COALESCE(SUM(r.debit_ore - r.credit_ore), 0) FROM bookkeeping_voucher_rows r JOIN bookkeeping_vouchers v ON v.id = r.voucher_id
                 WHERE v.tenant_id = ? AND v.fiscal_year_id = ? AND r.account_number = ? AND v.voucher_date < ? AND v.status = 'posted'",
                [$tenantId, $year['id'], $acc, $import['period_from']]
            );
            $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id'])[$acc] ?? 0;
            $out['opening'] = ['date' => $import['period_from'], 'file' => (int) $import['opening_balance_ore'], 'books' => $ib + $before,
                               'year_id' => (int) $year['id'], 'year_start' => $before === 0];
        }
        return $out;
    }

    /** Remove an import and its open lines. Not allowed once a line has been booked from it. */
    public static function deleteImport(int $tenantId, int $id): void
    {
        $i = self::findImport($tenantId, $id);
        if (Db::value("SELECT COUNT(*) FROM bookkeeping_statement_lines WHERE import_id = ? AND status = 'booked'", [$id])) {
            throw new ValidationException('stmt.delete_booked');
        }
        Db::run('DELETE FROM bookkeeping_statement_imports WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($i['storage_path'] && !Db::value('SELECT COUNT(*) FROM bookkeeping_statement_imports WHERE storage_path = ?', [$i['storage_path']])) {
            @unlink(self::dir() . '/' . $i['storage_path']);
        }
        Audit::log($tenantId, 'statement', $id, 'deleted', ['file' => $i['original_name'], 'lines' => $i['line_count']], null);
    }
}
