<?php
declare(strict_types=1);

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Bokslut: the closing of a fiscal year. Holds the inputs (texts, board, tax adjustments), creates the
 * closing vouchers as drafts (periodiseringsfond, skatt, årets resultat), assembles the K2 årsredovisning,
 * and keeps earlier years' bokslut that were uploaded as help (SRU files parsed, PDFs read by AI).
 */
final class ClosingService
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    private const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'text/plain' => 'sru'];

    public const TEXT_FIELDS = ['business_description', 'significant_events', 'accounting_principles', 'extra_notes', 'registered_office',
        'board', 'signing_place', 'signing_date', 'employees', 'slr_percent'];
    public const MONEY_FIELDS = ['nondeductible_extra', 'taxfree_extra', 'loss_carryforward', 'dividend'];

    public static function defaultPrinciples(): string
    {
        return 'Årsredovisningen är upprättad i enlighet med årsredovisningslagen och BFNAR 2016:10 Årsredovisning i mindre företag (K2).';
    }

    public static function find(int $tenantId, int $yearId): ?array
    {
        $c = Db::one('SELECT * FROM bookkeeping_closings WHERE tenant_id = ? AND fiscal_year_id = ?', [$tenantId, $yearId]);
        if ($c) {
            $c['data'] = json_decode((string) $c['data_json'], true) ?: [];
        }
        return $c;
    }

    /**
     * "Skapa bokslut": start the closing of a year, prefilled from the previous year's closing in the system
     * or from the latest uploaded earlier bokslut (texts, board, principles, tax loss carried forward).
     */
    public static function create(int $tenantId, array $year): array
    {
        if ($c = self::find($tenantId, (int) $year['id'])) {
            return $c;
        }
        $data = [
            'accounting_principles' => self::defaultPrinciples(),
            'signing_date' => '',
            'prefilled_from' => null,
        ];
        $prev = FiscalYearService::previous($tenantId, $year);
        $prevClosing = $prev ? self::find($tenantId, (int) $prev['id']) : null;
        if ($prevClosing) {
            foreach (['business_description', 'accounting_principles', 'registered_office', 'board', 'signing_place', 'employees'] as $k) {
                if (($prevClosing['data'][$k] ?? '') !== '') {
                    $data[$k] = $prevClosing['data'][$k];
                }
            }
            $prevTax = Ink2Service::tax($tenantId, $prev, $prevClosing['data']);
            if ($prevTax['deficit'] > 0) {
                $data['loss_carryforward'] = $prevTax['deficit'];
            }
            $data['prefilled_from'] = 'year:' . YearCheckService::label($prev);
        } elseif ($arch = self::latestExtraction($tenantId, $year)) {
            $x = $arch['data'];
            foreach (['business_description', 'accounting_principles', 'registered_office'] as $k) {
                if (trim((string) ($x[$k] ?? '')) !== '') {
                    $data[$k] = trim((string) $x[$k]);
                }
            }
            if (!empty($x['board'])) {
                $data['board'] = implode("\n", array_map(fn ($b) => trim(($b['name'] ?? '') . (($b['role'] ?? '') !== '' ? ', ' . $b['role'] : '')), (array) $x['board']));
            }
            if (isset($x['average_employees']) && $x['average_employees'] !== null) {
                $data['employees'] = (string) $x['average_employees'];
            }
            $data['prefilled_from'] = 'doc:' . $arch['name'];
        }
        if (!isset($data['loss_carryforward']) && ($p = self::previousFromArchive($tenantId, $year)) && ($p['ink2s']['7770'] ?? 0) > 0) {
            $data['loss_carryforward'] = (int) $p['ink2s']['7770'] * 100;
        }
        $id = Db::insert('bookkeeping_closings', ['tenant_id' => $tenantId, 'fiscal_year_id' => $year['id'], 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_by' => Auth::id()]);
        Audit::log($tenantId, 'closing', $id, 'created', null, ['year' => $year['id'], 'prefilled_from' => $data['prefilled_from']]);
        return self::find($tenantId, (int) $year['id']);
    }

    /** Save the closing inputs (form values; money fields as strings in Swedish format). */
    public static function save(int $tenantId, array $year, array $input): void
    {
        $c = self::create($tenantId, $year);
        $data = $c['data'];
        foreach (self::TEXT_FIELDS as $k) {
            if (array_key_exists($k, $input)) {
                $data[$k] = mb_substr(trim((string) $input[$k]), 0, 20000);
            }
        }
        if (($data['slr_percent'] ?? '') !== '') {
            $data['slr_percent'] = str_replace(',', '.', (string) $data['slr_percent']);
            if (!is_numeric($data['slr_percent'])) {
                throw new ValidationException('error.invalid_amount');
            }
        }
        foreach (self::MONEY_FIELDS as $k) {
            if (array_key_exists($k, $input)) {
                $data[$k] = Money::parse((string) $input[$k]) ?? 0;
            }
        }
        if (($data['signing_date'] ?? '') !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['signing_date'])) {
            throw new ValidationException('error.invalid_date');
        }
        Db::update('bookkeeping_closings', ['data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_by' => Auth::id()], ['id' => $c['id'], 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'closing', (int) $c['id'], 'saved', $c['data'], $data);
    }

    // ---------------------------------------------------------------- closing vouchers

    /**
     * Create one closing voucher as a draft on the last day of the year. Kinds:
     *  allocation: avsättning till periodiseringsfond (8811 / 212x), amount in öre
     *  tax:        bolagsskatt (8910 / 2512) = calculated tax minus tax already booked
     *  result:     årets resultat to the balance sheet (8999 / 2099)
     *  dispose:    previous year's result from 2099 to balanserat resultat 2091 (in this year)
     */
    public static function createVoucher(int $tenantId, array $year, string $kind, ?int $amount = null): int
    {
        $c = self::create($tenantId, $year);
        $date = $year['end_date'];
        $rows = [];
        $text = '';
        switch ($kind) {
            case 'allocation':
                $tax = Ink2Service::tax($tenantId, $year, $c['data']);
                $amount ??= $tax['max_allocation'];
                if ($amount <= 0 || $amount > $tax['max_allocation']) {
                    throw new ValidationException('closing.allocation_invalid', ['max' => money($tax['max_allocation'])]);
                }
                $fund = 2120 + ((int) substr($year['end_date'], 0, 4)) % 10;
                AccountService::ensure($tenantId, $fund, 'Periodiseringsfond ' . substr($year['end_date'], 0, 4));
                $rows = [[8811, $amount, 0], [$fund, 0, $amount]];
                $text = 'Bokslut: avsättning till periodiseringsfond';
                break;
            case 'tax':
                $tax = Ink2Service::tax($tenantId, $year, $c['data']);
                $amount = $tax['tax_to_book'];
                if ($amount === 0) {
                    throw new ValidationException('closing.nothing_to_book');
                }
                $rows = $amount > 0 ? [[8910, $amount, 0], [2512, 0, $amount]] : [[2512, -$amount, 0], [8910, 0, -$amount]];
                $text = 'Bokslut: skatt på årets resultat';
                break;
            case 'result':
                $result = Ink2Service::fromBooks($tenantId, $year)['result'];
                if ($result === 0) {
                    throw new ValidationException('closing.nothing_to_book');
                }
                $rows = $result > 0 ? [[8999, $result, 0], [2099, 0, $result]] : [[2099, -$result, 0], [8999, 0, -$result]];
                $text = 'Bokslut: årets resultat';
                break;
            case 'dispose':
                $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
                $amt = $ib[2099] ?? 0; // credit (negative) = profit
                if ($amt === 0) {
                    throw new ValidationException('closing.nothing_to_book');
                }
                $date = max($year['start_date'], min($year['end_date'], date('Y-m-d')));
                $rows = $amt < 0 ? [[2099, -$amt, 0], [2091, 0, -$amt]] : [[2091, $amt, 0], [2099, 0, $amt]];
                $text = 'Disposition av föregående års resultat';
                break;
            default:
                throw new HttpException(404);
        }
        foreach ($rows as $r) {
            AccountService::ensure($tenantId, $r[0], (string) $r[0]);
        }
        return VoucherService::createDraft($tenantId, [
            'date' => $date,
            'series' => 'A',
            'description' => $text,
            'rows' => array_map(fn ($r) => ['account' => (string) $r[0], 'debit' => $r[1] ? Money::toDecimal($r[1]) : '', 'credit' => $r[2] ? Money::toDecimal($r[2]) : '', 'description' => ''], $rows),
        ]);
    }

    // ---------------------------------------------------------------- annual report

    /** Everything the K2 årsredovisning needs. */
    public static function annualReport(int $tenantId, array $year): array
    {
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $c = self::create($tenantId, $year);
        $books = Ink2Service::fromBooks($tenantId, $year);
        $cur = Ink2Service::statements($books['values']);

        // Comparison year: from the books if the previous year is in the system, else from an uploaded bokslut.
        $prevYear = FiscalYearService::previous($tenantId, $year);
        $prev = null;
        $prevLabel = null;
        if ($prevYear && (int) Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE fiscal_year_id = ? AND status = \'posted\'', [$prevYear['id']]) > 0) {
            $prev = Ink2Service::statements(Ink2Service::fromBooks($tenantId, $prevYear)['values']);
            $prevLabel = YearCheckService::label($prevYear);
        } elseif ($arch = self::previousFromArchive($tenantId, $year)) {
            $prev = Ink2Service::statements(array_map(fn ($kr) => (int) $kr * 100, $arch['values']));
            $prevLabel = $arch['label'];
        }

        // Flerårsöversikt: this year, then earlier years from the books or uploaded bokslut (up to 4).
        $multi = [['label' => YearCheckService::label($year), 'net_sales' => $cur['net_sales'], 'result_after_financial' => $cur['result_after_financial'], 'solidity' => Ink2Service::solidity($cur)]];
        if ($prev) {
            $multi[] = ['label' => $prevLabel, 'net_sales' => $prev['net_sales'], 'result_after_financial' => $prev['result_after_financial'], 'solidity' => Ink2Service::solidity($prev)];
        }
        $prevFromBooks = $prev && $prevYear && $prevLabel === YearCheckService::label($prevYear);
        foreach (self::extractions($tenantId) as $x) {
            foreach ((array) ($x['data']['multi_year'] ?? []) as $m) {
                $label = (string) ($m['year_label'] ?? '');
                if ($label === '' || $label >= YearCheckService::label($year)) {
                    continue;
                }
                $row = ['label' => $label, 'net_sales' => (int) round(((float) ($m['net_sales'] ?? 0)) * 100),
                    'result_after_financial' => (int) round(((float) ($m['result_after_financial'] ?? 0)) * 100),
                    'solidity' => isset($m['solidity_percent']) ? (float) $m['solidity_percent'] : null];
                $i = array_search($label, array_column($multi, 'label'), true);
                if ($i === false && count($multi) < 4) {
                    $multi[] = $row;
                } elseif ($i !== false && $i > 0 && !$prevFromBooks) {
                    // A year known only from an uploaded report: use the report's own key figures.
                    $multi[$i] = $row;
                }
            }
        }
        usort($multi, fn ($a, $b) => strcmp($b['label'], $a['label']));

        // Förändringar i eget kapital
        $ib = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
        $ub = FiscalYearService::closingBalances($tenantId, (int) $year['id']);
        $grp = function (array $bal, int $from, int $to): int {
            $s = 0;
            foreach ($bal as $acc => $amt) {
                if ($acc >= $from && $acc <= $to) {
                    $s -= $amt;
                }
            }
            return $s;
        };
        $result = $books['result'];
        $eq = [
            'start' => [$grp($ib, 2080, 2089), $grp($ib, 2000, 2079) + $grp($ib, 2090, 2098), $grp($ib, 2099, 2099)],
            'end' => [$grp($ub, 2080, 2089), $grp($ub, 2000, 2079) + $grp($ub, 2090, 2098), $grp($ub, 2099, 2099)],
        ];
        $eq['result'] = [0, 0, $result];
        $eq['change'] = [$eq['end'][0] - $eq['start'][0], $eq['end'][1] - $eq['start'][1], $eq['end'][2] - $eq['start'][2] - $result];

        $retained = $eq['end'][1] + $eq['end'][2] - $result;
        $dividend = (int) ($c['data']['dividend'] ?? 0);
        return [
            'tenant' => $tenant,
            'closing' => $c,
            'cur' => $cur,
            'prev' => $prev,
            'prevLabel' => $prevLabel,
            'multi' => $multi,
            'equity' => $eq,
            'disposition' => ['retained' => $retained, 'result' => $result, 'total' => $retained + $result, 'dividend' => $dividend, 'carried' => $retained + $result - $dividend],
            'board' => array_values(array_filter(array_map('trim', preg_split('/\r\n|\n/', (string) ($c['data']['board'] ?? ''))))),
        ];
    }

    // ---------------------------------------------------------------- earlier bokslut (uploads)

    public static function dir(): string
    {
        return rtrim((string) App::config('storage_path', App::root() . '/storage'), '/') . '/closing';
    }

    public static function documents(int $tenantId): array
    {
        $docs = Db::all('SELECT * FROM bookkeeping_closing_documents WHERE tenant_id = ? ORDER BY period_end DESC, id DESC', [$tenantId]);
        foreach ($docs as &$d) {
            $d['extracted'] = $d['extracted_json'] ? (json_decode((string) $d['extracted_json'], true) ?: null) : null;
            $d['usable'] = $d['extracted'] && (($d['extracted']['company_check'] ?? 'ok') !== 'mismatch' || !empty($d['extracted']['company_accepted']));
        }
        return $docs;
    }

    public static function document(int $tenantId, int $id): ?array
    {
        $d = Db::one('SELECT * FROM bookkeeping_closing_documents WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
        if ($d) {
            $d['extracted'] = $d['extracted_json'] ? (json_decode((string) $d['extracted_json'], true) ?: null) : null;
            $d['usable'] = $d['extracted'] && (($d['extracted']['company_check'] ?? 'ok') !== 'mismatch' || !empty($d['extracted']['company_accepted']));
        }
        return $d;
    }

    public static function path(array $doc): string
    {
        return self::dir() . '/' . $doc['storage_path'];
    }

    /** Store an uploaded earlier bokslut. SRU files are parsed at once; PDFs/images wait for the AI reading. */
    public static function upload(int $tenantId, string $tmpPath, string $originalName, ?string $periodEnd = null): int
    {
        $size = filesize($tmpPath) ?: 0;
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new ValidationException('error.attachment_size');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
        if (str_starts_with($mime, 'text/') || $mime === 'application/octet-stream' && preg_match('/\.sru$/i', $originalName)) {
            $mime = 'text/plain';
        }
        if (!isset(self::TYPES[$mime])) {
            throw new ValidationException('closing.upload_type');
        }
        $sha = hash_file('sha256', $tmpPath);
        // The same file uploaded twice: keep the first.
        if ($existing = Db::value('SELECT id FROM bookkeeping_closing_documents WHERE tenant_id = ? AND sha256 = ?', [$tenantId, $sha])) {
            return (int) $existing;
        }
        $rel = $tenantId . '/' . $sha . '.' . self::TYPES[$mime];
        $abs = self::dir() . '/' . $rel;
        if (!is_dir(dirname($abs)) && !mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) {
            throw new \RuntimeException('Cannot create directory');
        }
        if (!is_file($abs) && (is_uploaded_file($tmpPath) ? !move_uploaded_file($tmpPath, $abs) : !copy($tmpPath, $abs))) {
            throw new \RuntimeException('Cannot store file');
        }
        $kind = $mime === 'text/plain' ? 'sru' : 'annual_report';
        $extracted = null;
        $start = null;
        if ($kind === 'sru') {
            $sru = Ink2Service::parseSru((string) file_get_contents($abs));
            if (!$sru['forms']) {
                throw new ValidationException('closing.sru_empty');
            }
            $extracted = ['source' => 'sru', 'sru' => $sru, 'company_check' => self::companyCheck($tenantId, $sru['orgnr'], $sru['name'])];
            $start = $sru['start'];
            $periodEnd = $sru['end'] ?? $periodEnd;
        }
        if ($periodEnd !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $periodEnd)) {
            $periodEnd = null;
        }
        // Until the AI has read the document, guess the period from the file name ("…bokslut-2021-12.pdf", "ÅR 2023.pdf").
        $periodEnd ??= self::periodFromName($originalName);
        $name = mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 255) ?: 'file';
        $id = Db::insert('bookkeeping_closing_documents', [
            'tenant_id' => $tenantId, 'period_start' => $start, 'period_end' => $periodEnd, 'kind' => $kind,
            'original_name' => $name, 'mime_type' => $mime, 'size_bytes' => $size, 'sha256' => $sha, 'storage_path' => $rel,
            'extracted_json' => $extracted ? json_encode($extracted, JSON_UNESCAPED_UNICODE) : null, 'uploaded_by' => Auth::id(),
        ]);
        Audit::log($tenantId, 'closing_document', $id, 'uploaded', null, ['name' => $name, 'kind' => $kind]);
        return $id;
    }

    /**
     * Does a document belong to this company? Compares organisationsnummer (SRU identities carry a 16 prefix),
     * or the company name when either side has no org.nr (e.g. a test company). ok | mismatch | unknown.
     */
    public static function companyCheck(int $tenantId, ?string $orgNr, ?string $name): string
    {
        $t = Db::one('SELECT name, org_nr FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        // 556745-0589, 165567450589 (SRU) and SE556745058901 (VAT no.) all give 5567450589
        $digits = function (?string $s): string {
            $d = (string) preg_replace('/\D/', '', (string) $s);
            if (strlen($d) === 12 && str_ends_with($d, '01') && preg_match('/^\s*SE/i', (string) $s)) {
                $d = substr($d, 0, 10);
            }
            return substr($d, -10);
        };
        $a = $digits($t['org_nr'] ?? '');
        $b = $digits($orgNr);
        if (strlen($a) === 10 && strlen($b) === 10) {
            return $a === $b ? 'ok' : 'mismatch';
        }
        $norm = fn (?string $s) => trim((string) preg_replace(['/\b(aktiebolag|ab|hb|kb|publ)\b/u', '/[^\p{L}\p{N}]+/u'], ['', ' '], mb_strtolower((string) $s)));
        $na = $norm($t['name'] ?? '');
        $nb = $norm($name);
        if ($na === '' || $nb === '') {
            return 'unknown';
        }
        return $na === $nb ? 'ok' : 'mismatch';
    }

    /** Use a document even though it seems to belong to another company (e.g. after a name change). */
    public static function acceptCompany(int $tenantId, int $id): void
    {
        $d = self::document($tenantId, $id);
        if (!$d || !$d['extracted']) {
            throw new HttpException(404);
        }
        $x = $d['extracted'];
        $x['company_accepted'] = true;
        Db::update('bookkeeping_closing_documents', ['extracted_json' => json_encode($x, JSON_UNESCAPED_UNICODE)], ['id' => $id, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'closing_document', $id, 'company_mismatch_accepted');
    }

    /** Fiscal year end guessed from a file name: YYYY-MM -> last day of that month, a lone year -> 31 December. */
    public static function periodFromName(string $name): ?string
    {
        if (preg_match('/(?<!\d)(20\d{2})[-_ .]?(0[1-9]|1[0-2])(?!\d)/', $name, $m)) {
            return (new \DateTimeImmutable("$m[1]-$m[2]-01"))->modify('last day of this month')->format('Y-m-d');
        }
        if (preg_match_all('/(?<!\d)(20\d{2})(?!\d)/', $name, $m) && count(array_unique($m[1])) === 1) {
            return $m[1][0] . '-12-31';
        }
        return null;
    }

    public static function deleteDocument(int $tenantId, int $id): void
    {
        $d = self::document($tenantId, $id);
        if (!$d) {
            throw new HttpException(404);
        }
        Db::run('DELETE FROM bookkeeping_closing_documents WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        if (!Db::value('SELECT 1 FROM bookkeeping_closing_documents WHERE storage_path = ?', [$d['storage_path']]) && is_file(self::path($d))) {
            @unlink(self::path($d));
        }
        Audit::log($tenantId, 'closing_document', $id, 'deleted', ['name' => $d['original_name']], null);
    }

    /** AI-read documents (annual reports) with their extracted data, newest period first. */
    private static function extractions(int $tenantId): array
    {
        $out = [];
        foreach (self::documents($tenantId) as $d) {
            if (($d['extracted']['source'] ?? '') === 'ai' && $d['usable']) {
                $out[] = ['name' => $d['original_name'], 'period_end' => $d['period_end'], 'data' => $d['extracted']];
            }
        }
        return $out;
    }

    /** The newest AI-read earlier annual report that ends before this year starts. */
    private static function latestExtraction(int $tenantId, array $year): ?array
    {
        foreach (self::extractions($tenantId) as $x) {
            if ($x['period_end'] === null || $x['period_end'] < $year['start_date']) {
                return $x;
            }
        }
        return null;
    }

    /**
     * INK2R values (kronor) of the year just before $year, from uploaded documents: an SRU file wins over an
     * AI-read annual report; an annual report for the year after that also carries these figures as its comparison column.
     */
    public static function previousFromArchive(int $tenantId, array $year): ?array
    {
        $want = (new \DateTimeImmutable($year['start_date']))->modify('-1 day')->format('Y-m-d');
        $best = null;
        foreach (self::documents($tenantId) as $d) {
            $x = $d['extracted'];
            if (!$x || !$d['usable']) {
                continue;
            }
            if (($x['source'] ?? '') === 'sru' && $d['period_end'] === $want) {
                return ['values' => $x['sru']['forms']['INK2R'] ?? [], 'ink2s' => $x['sru']['forms']['INK2S'] ?? [], 'source' => $d['original_name'], 'label' => self::labelFor($d['period_start'], $want), 'doc_id' => (int) $d['id']];
            }
            if (($x['source'] ?? '') === 'ai' && !$best) {
                if ($d['period_end'] === $want && !empty($x['values'])) {
                    $best = ['values' => self::codeList($x['values']), 'ink2s' => [], 'source' => $d['original_name'], 'label' => self::labelFor($d['period_start'], $want), 'doc_id' => (int) $d['id']];
                } elseif ($d['period_end'] !== null && !empty($x['previous_values']) && (new \DateTimeImmutable($d['period_end']))->modify('-1 year')->format('Y-m-d') === $want) {
                    $best = ['values' => self::codeList($x['previous_values']), 'ink2s' => [], 'source' => $d['original_name'], 'label' => self::labelFor(null, $want), 'doc_id' => (int) $d['id']];
                }
            }
        }
        return $best;
    }

    /**
     * "Hämta IB från bokslutet": opening balances for $year built from the balance sheet of the uploaded
     * previous bokslut, one BAS account per field. Fritt eget kapital is split into the previous year's
     * result (2099) and earlier years' (2091). Rows: code, label, side (asset|liab), kr (as printed), account.
     * Null when there is no usable earlier bokslut, or when the previous year is in the books (carry over instead).
     */
    public static function openingFromArchive(int $tenantId, array $year): ?array
    {
        if (FiscalYearService::previous($tenantId, $year)) {
            return null;
        }
        $cmp = self::previousFromArchive($tenantId, $year);
        if (!$cmp) {
            return null;
        }
        $def = Ink2Service::def();
        $chart = AccountService::map($tenantId);
        $rows = [];
        foreach ($def['fields'] as $code => $f) {
            $code = (string) $code;
            $kr = (int) ($cmp['values'][$code] ?? 0);
            if ($kr === 0 || !in_array($f[3], ['asset', 'liab'], true)) {
                continue;
            }
            $row = ['code' => $code, 'ruta' => $f[0], 'label' => $f[1], 'side' => $f[3], 'kr' => $kr, 'account' => self::ibAccount($code, $chart)];
            if ($code === '7302') {
                $result = (int) ($cmp['values']['7450'] ?? 0) - (int) ($cmp['values']['7550'] ?? 0);
                if ($result !== 0 && $result !== $kr) {
                    $rows[] = array_merge($row, ['label' => t('closing.ib_prev_result'), 'kr' => $result, 'account' => 2099]);
                    $row['kr'] = $kr - $result;
                    $row['label'] = t('closing.ib_retained');
                }
            }
            $rows[] = $row;
        }
        if (!$rows) {
            return null;
        }
        $existing = FiscalYearService::openingBalances($tenantId, (int) $year['id']);
        return ['source' => $cmp['source'], 'doc_id' => $cmp['doc_id'] ?? null, 'label' => $cmp['label'], 'rows' => $rows, 'existing' => count(array_filter($existing))];
    }

    private static function ibAccount(string $code, array $chart): int
    {
        $want = (int) (Ink2Service::def()['ib_accounts'][$code] ?? 0);
        if ($want && Ink2Service::codeFor($want) === $code) {
            return $want;
        }
        foreach ($chart as $n => $a) {
            if (Ink2Service::codeFor((int) $n, $a['sru_code'] ?? null) === $code) {
                return (int) $n;
            }
        }
        foreach (Ink2Service::def()['ranges'] as [$from, , $c]) {
            if ($c === $code) {
                return (int) $from;
            }
        }
        return 0;
    }

    /**
     * Save opening balances from the preview: lines of [account, side asset|liab, amount as printed].
     * Replaces the year's whole IB. Returns the number of accounts set.
     */
    public static function applyOpening(int $tenantId, array $year, array $lines): int
    {
        if (FiscalYearService::previous($tenantId, $year)) {
            throw new ValidationException('closing.ib_use_carry_over');
        }
        $balances = [];
        foreach ($lines as $l) {
            $acc = (int) ($l['account'] ?? 0);
            $amt = Money::parse((string) ($l['amount'] ?? '')) ?? 0;
            if ($amt === 0 && $acc === 0) {
                continue;
            }
            if ($acc < 1000 || $acc > 2999) {
                throw new ValidationException('closing.ib_bad_account', ['account' => (string) ($l['account'] ?? '')]);
            }
            AccountService::ensure($tenantId, $acc, (string) $acc);
            $balances[$acc] = ($balances[$acc] ?? 0) + (($l['side'] ?? '') === 'liab' ? -$amt : $amt);
        }
        $balances = array_filter($balances);
        if (!$balances) {
            throw new ValidationException('closing.ib_nothing');
        }
        FiscalYearService::setOpeningBalances($tenantId, (int) $year['id'], $balances);
        return count($balances);
    }

    private static function labelFor(?string $start, string $end): string
    {
        $s = $start ?? (new \DateTimeImmutable($end))->modify('+1 day -1 year')->format('Y-m-d');
        return YearCheckService::label(['start_date' => $s, 'end_date' => $end]);
    }

    private static function codeList(array $list): array
    {
        $out = [];
        foreach ($list as $v) {
            $code = (string) ($v['code'] ?? '');
            if (isset(Ink2Service::def()['fields'][$code])) {
                $out[$code] = ($out[$code] ?? 0) + (int) round((float) ($v['amount'] ?? 0));
            }
        }
        return $out;
    }

    /**
     * Read an uploaded annual report (PDF or image, scanned or digital, e.g. downloaded from Allabolag) with Claude:
     * period, texts, board, and every figure mapped to INK2R field codes, for this year and the comparison year.
     */
    public static function extractWithAi(int $tenantId, int $docId): array
    {
        if (!ReceiptAiService::enabled()) {
            throw new ValidationException('ai.not_configured');
        }
        $doc = self::document($tenantId, $docId);
        if (!$doc || $doc['kind'] !== 'annual_report' || !is_file(self::path($doc))) {
            throw new HttpException(404);
        }
        $data = base64_encode((string) file_get_contents(self::path($doc)));
        $block = $doc['mime_type'] === 'application/pdf'
            ? ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $data]]
            : ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $doc['mime_type'], 'data' => $data]];

        $codes = [];
        foreach (Ink2Service::def()['fields'] as $code => $f) {
            $codes[] = "$code ({$f[0]}, {$f[3]}): {$f[1]}";
        }
        $system = "You read Swedish annual reports (årsredovisning, K2 or K3, often scanned copies downloaded from Allabolag or Bolagsverket) "
            . "and extract their content so next year's report can be prepared. Read every page carefully, including scanned images.\n\n"
            . "Map every amount in the resultaträkning and balansräkning to the INK2R field codes below. Rules:\n"
            . "- Amounts in whole SEK as plain numbers. If the report states amounts in tkr/KSEK, multiply by 1000.\n"
            . "- Each value is positive per the field's meaning: assets and liabilities as balances; income (type income) and costs (type cost) "
            . "as positive amounts. A cost shown with a minus sign in the report is still a positive cost value. Use a negative number only "
            . "when the item really has the opposite sign (e.g. a negative 'Resultat från andelar').\n"
            . "- Put the year's profit in 7450 or a loss in 7550. Split equity into 7301 (bundet: aktiekapital, reservfond) and 7302 (fritt: balanserat resultat + årets resultat).\n"
            . "- If a line combines several fields, use the most fitting single code. Do not invent lines that are not in the report.\n"
            . "- values = the report's own year; previous_values = the comparison column (föregående år), if present.\n"
            . "- multi_year: every year in the flerårsöversikt (year_label like '2024' or '2023/24'), net sales and result after financial items in SEK, soliditet in percent.\n"
            . "- Texts in Swedish, copied as written (business_description = 'Allmänt om verksamheten'; accounting_principles = the redovisningsprinciper note). "
            . "board = signatories (styrelse, VD) with role. notes = anything unreadable or uncertain.\n\n"
            . "INK2R field codes:\n" . implode("\n", $codes);
        $val = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string'], 'amount' => ['type' => 'number']], 'required' => ['code', 'amount'], 'additionalProperties' => false]];
        $schema = [
            'type' => 'object',
            'properties' => [
                'company_name' => ['type' => 'string'],
                'org_nr' => ['type' => 'string', 'description' => 'Organisationsnummer of the company the report is for, as printed (e.g. 556745-0589). Empty string if not shown.'],
                'period_start' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'period_end' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'business_description' => ['type' => 'string'],
                'significant_events' => ['type' => 'string'],
                'accounting_principles' => ['type' => 'string'],
                'registered_office' => ['type' => 'string'],
                'average_employees' => ['type' => ['number', 'null']],
                'board' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'role' => ['type' => 'string']], 'required' => ['name', 'role'], 'additionalProperties' => false]],
                'values' => $val,
                'previous_values' => $val,
                'multi_year' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'year_label' => ['type' => 'string'], 'net_sales' => ['type' => 'number'], 'result_after_financial' => ['type' => 'number'], 'solidity_percent' => ['type' => ['number', 'null']],
                ], 'required' => ['year_label', 'net_sales', 'result_after_financial', 'solidity_percent'], 'additionalProperties' => false]],
                'dividend' => ['type' => 'number', 'description' => 'Proposed dividend in SEK, 0 if none'],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['company_name', 'org_nr', 'period_start', 'period_end', 'business_description', 'significant_events', 'accounting_principles',
                'registered_office', 'average_employees', 'board', 'values', 'previous_values', 'multi_year', 'dividend', 'notes'],
            'additionalProperties' => false,
        ];

        AiUsageService::assertWithinLimit($tenantId);
        @set_time_limit(300);
        $opts = ['transporter' => new GuzzleClient(['timeout' => 280.0]), 'maxRetries' => 1];
        $client = new Client(apiKey: (string) App::config('anthropic_api_key'), baseUrl: ((string) App::config('anthropic_base_url', '')) ?: null, requestOptions: $opts);
        try {
            $msg = $client->beta->messages->create(
                model: (string) App::config('ai_model', 'claude-opus-5-5'),
                maxTokens: 32000,
                system: $system,
                messages: [['role' => 'user', 'content' => [$block, ['type' => 'text', 'text' => 'Extract this annual report.']]]],
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIStatusException $e) {
            throw new ValidationException('ai.api_error', ['error' => $e->getMessage()]);
        } catch (APIConnectionException) {
            throw new ValidationException('ai.timeout');
        }
        AiUsageService::record($tenantId, $msg->usage ?? null);
        if ($msg->stopReason === 'refusal') {
            throw new ValidationException('ai.refused');
        }
        $json = null;
        foreach ($msg->content as $b) {
            if ($b->type === 'text') {
                $json = json_decode($b->text, true);
                break;
            }
        }
        if (!is_array($json)) {
            throw new ValidationException('ai.unreadable');
        }
        $json['source'] = 'ai';
        $json['model'] = (string) $msg->model;
        $json['company_check'] = self::companyCheck($tenantId, $json['org_nr'] ?? null, $json['company_name'] ?? null);
        $date = fn ($s) => is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) ? $s : null;
        Db::update('bookkeeping_closing_documents', [
            'extracted_json' => json_encode($json, JSON_UNESCAPED_UNICODE),
            'period_start' => $date($json['period_start'] ?? null),
            'period_end' => $date($json['period_end'] ?? null) ?? $doc['period_end'],
        ], ['id' => $docId, 'tenant_id' => $tenantId]);
        Audit::log($tenantId, 'closing_document', $docId, 'ai_extracted', null, ['model' => $json['model'], 'values' => count((array) ($json['values'] ?? []))]);
        return $json;
    }
}
