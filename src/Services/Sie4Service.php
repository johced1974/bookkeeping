<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Money;
use App\Core\ValidationException;

/** SIE type 4 (SIE4E) import and export. Files use the PC8 (CP437) encoding. */
final class Sie4Service
{
    public static function export(array $tenant, array $year): string
    {
        $tid = (int) $tenant['id'];
        $q = fn (string $s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        $d = fn (string $date) => str_replace('-', '', $date);
        $out = [];
        $out[] = '#FLAGGA 0';
        $out[] = '#PROGRAM ' . $q('Cass Bookkeeping') . ' 1.0';
        $out[] = '#FORMAT PC8';
        $out[] = '#GEN ' . date('Ymd');
        $out[] = '#SIETYP 4';
        $out[] = '#ORGNR ' . $tenant['org_nr'];
        $out[] = '#FNAMN ' . $q($tenant['name']);
        if ($tenant['address_line1'] !== '') {
            $out[] = '#ADRESS ' . $q($tenant['contact_person']) . ' ' . $q($tenant['address_line1']) . ' ' . $q(trim($tenant['postal_code'] . ' ' . $tenant['city'])) . ' ' . $q($tenant['phone']);
        }
        $out[] = '#RAR 0 ' . $d($year['start_date']) . ' ' . $d($year['end_date']);
        $prev = FiscalYearService::previous($tid, $year);
        if ($prev) {
            $out[] = '#RAR -1 ' . $d($prev['start_date']) . ' ' . $d($prev['end_date']);
        }
        $out[] = '#KPTYP BAS2014';
        foreach (AccountService::all($tid) as $a) {
            $out[] = '#KONTO ' . $a['number'] . ' ' . $q($a['name_sv']);
            $type = match (true) {
                $a['number'] < 2000 => 'T',
                $a['number'] < 3000 => 'S',
                $a['number'] < 4000 => 'I',
                default => 'K',
            };
            $out[] = '#KTYP ' . $a['number'] . ' ' . $type;
            if ($a['sru_code']) {
                $out[] = '#SRU ' . $a['number'] . ' ' . $a['sru_code'];
            }
        }
        foreach (FiscalYearService::openingBalances($tid, (int) $year['id']) as $acc => $amt) {
            $out[] = "#IB 0 $acc " . Money::toDecimal($amt);
        }
        foreach (FiscalYearService::closingBalances($tid, (int) $year['id']) as $acc => $amt) {
            $out[] = "#UB 0 $acc " . Money::toDecimal($amt);
        }
        foreach (ReportService::movements($tid, (int) $year['id'], $year['start_date'], $year['end_date']) as $acc => $m) {
            if ($acc >= 3000 && $m['d'] - $m['c'] !== 0) {
                $out[] = "#RES 0 $acc " . Money::toDecimal($m['d'] - $m['c']);
            }
        }
        foreach (ReportService::journal($tid, (int) $year['id'], $year['start_date'], $year['end_date']) as $v) {
            $out[] = '#VER ' . $q($v['series']) . ' ' . $v['number'] . ' ' . $d($v['voucher_date']) . ' ' . $q($v['description']) . ' ' . $d(substr((string) $v['posted_at'], 0, 10));
            $out[] = '{';
            foreach ($v['rows'] as $r) {
                $amt = (int) $r['debit_ore'] - (int) $r['credit_ore'];
                $out[] = '   #TRANS ' . $r['account_number'] . ' {} ' . Money::toDecimal($amt) . ($r['description'] !== '' ? ' "" ' . $q($r['description']) : '');
            }
            $out[] = '}';
        }
        $text = implode("\r\n", $out) . "\r\n";
        $conv = @iconv('UTF-8', 'CP437//TRANSLIT', $text);
        return $conv === false ? $text : $conv;
    }

    /** Tokenize one SIE line: handles quoted strings with escapes and {} object lists. */
    public static function tokenize(string $line): array
    {
        $tokens = [];
        $len = strlen($line);
        $i = 0;
        while ($i < $len) {
            $ch = $line[$i];
            if ($ch === ' ' || $ch === "\t") {
                $i++;
                continue;
            }
            if ($ch === '"') {
                $i++;
                $s = '';
                while ($i < $len && $line[$i] !== '"') {
                    if ($line[$i] === '\\' && $i + 1 < $len) {
                        $i++;
                    }
                    $s .= $line[$i++];
                }
                $i++;
                $tokens[] = $s;
                continue;
            }
            if ($ch === '{') {
                $end = strpos($line, '}', $i);
                $end = $end === false ? $len : $end;
                $tokens[] = trim(substr($line, $i + 1, $end - $i - 1));
                $i = $end + 1;
                continue;
            }
            $s = '';
            while ($i < $len && $line[$i] !== ' ' && $line[$i] !== "\t") {
                $s .= $line[$i++];
            }
            $tokens[] = $s;
        }
        return $tokens;
    }

    public static function decode(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            return substr($raw, 3);
        }
        if (mb_check_encoding($raw, 'UTF-8') && preg_match('/[\x80-\xFF]/', $raw) && !preg_match('/#FORMAT\s+PC8/i', $raw)) {
            return $raw;
        }
        $conv = @iconv('CP437', 'UTF-8//IGNORE', $raw);
        return $conv === false ? $raw : $conv;
    }

    /** Parse a SIE4 file into a structure. */
    public static function parse(string $raw): array
    {
        $text = self::decode($raw);
        $res = ['orgnr' => null, 'name' => null, 'program' => null, 'years' => [], 'accounts' => [], 'ib' => [], 'ub' => [], 'vouchers' => [], 'sru' => []];
        $cur = null;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line === '{') {
                continue;
            }
            if ($line === '}') {
                if ($cur) {
                    $res['vouchers'][] = $cur;
                    $cur = null;
                }
                continue;
            }
            $t = self::tokenize($line);
            $tag = strtoupper($t[0] ?? '');
            switch ($tag) {
                case '#ORGNR': $res['orgnr'] = $t[1] ?? null; break;
                case '#PROGRAM': $res['program'] = trim(($t[1] ?? '') . ' ' . ($t[2] ?? '')); break;
                case '#UB':
                    if ((int) ($t[1] ?? -1) === 0) {
                        $res['ub'][(int) $t[2]] = self::amount($t[3] ?? '0');
                    }
                    break;
                case '#FNAMN': $res['name'] = $t[1] ?? null; break;
                case '#RAR': $res['years'][(int) $t[1]] = [self::date($t[2] ?? ''), self::date($t[3] ?? '')]; break;
                case '#KONTO': $res['accounts'][(int) $t[1]] = $t[2] ?? ''; break;
                case '#SRU':
                    if (isset($t[2]) && preg_match('/^\d{4}$/', $t[2])) {
                        $res['sru'][(int) $t[1]] = $t[2];
                    }
                    break;
                case '#IB':
                    if ((int) $t[1] === 0) {
                        $res['ib'][(int) $t[2]] = self::amount($t[3] ?? '0');
                    }
                    break;
                case '#VER':
                    $cur = [
                        'series' => ($t[1] ?? '') !== '' ? $t[1] : 'A',
                        'number' => isset($t[2]) && ctype_digit($t[2]) ? (int) $t[2] : null,
                        'date' => self::date($t[3] ?? ''),
                        'description' => $t[4] ?? '',
                        'rows' => [],
                    ];
                    break;
                case '#TRANS':
                    if ($cur) {
                        $cur['rows'][] = ['account' => (int) $t[1], 'amount' => self::amount($t[3] ?? '0'), 'description' => $t[5] ?? ''];
                    }
                    break;
            }
        }
        return $res;
    }

    private static function date(string $s): string
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})$/', $s, $m)) {
            throw new ValidationException('error.sie_invalid', ['detail' => "date '$s'"]);
        }
        return "$m[1]-$m[2]-$m[3]";
    }

    private static function amount(string $s): int
    {
        return Money::parse($s) ?? 0;
    }

    /**
     * Read a SIE4 file and work out exactly what an import would do, without writing anything.
     * Returns a summary, warnings (import still possible) and errors (import blocked), plus the
     * prepared vouchers that import() books.
     */
    public static function analyze(int $tenantId, string $raw): array
    {
        $sie = self::parse($raw);
        if (!isset($sie['years'][0])) {
            throw new ValidationException('error.sie_invalid', ['detail' => '#RAR 0 missing']);
        }
        [$start, $end] = $sie['years'][0];
        $warnings = $errors = [];
        $tenant = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $norm = fn ($o) => preg_replace('/\D/', '', (string) $o);
        if ($sie['orgnr'] && ($tenant['org_nr'] ?? '') !== '' && $norm($sie['orgnr']) !== $norm($tenant['org_nr'])) {
            $warnings[] = ['sie.w_orgnr', ['file' => $sie['orgnr'], 'company' => $tenant['org_nr']]];
        }

        $year = FiscalYearService::forDate($tenantId, $start) ?: FiscalYearService::forDate($tenantId, $end);
        if ($year && ($year['start_date'] !== $start || $year['end_date'] !== $end)) {
            $errors[] = ['error.sie_year_mismatch', []];
        } elseif ($year) {
            if (($year['status'] ?? '') === 'closed') {
                $errors[] = ['sie.e_year_closed', []];
            } elseif (!empty($year['locked_through']) && $year['locked_through'] >= $start) {
                $errors[] = ['sie.e_year_locked', ['date' => $year['locked_through']]];
            }
            if (Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ?', [$tenantId, $year['id']])) {
                $errors[] = ['error.sie_year_not_empty', []];
            }
        }

        $existing = array_flip(array_map('intval', array_column(Db::all('SELECT number FROM bookkeeping_accounts WHERE tenant_id = ?', [$tenantId]), 'number')));
        $fileAccounts = array_filter($sie['accounts'], fn ($n) => $n >= 1000 && $n <= 9999, ARRAY_FILTER_USE_KEY);
        $newAccounts = array_diff_key($fileAccounts, $existing);

        $ib = array_filter($sie['ib'], fn ($v, $k) => $v !== 0 && $k < 3000, ARRAY_FILTER_USE_BOTH);
        if (array_sum($ib) !== 0) {
            $warnings[] = ['sie.w_ib_unbalanced', ['diff' => Money::format(array_sum($ib))]];
        }

        $plan = $skipped = $bySeries = $seen = [];
        $droppedRows = 0;
        $droppedList = [];
        $debitTotal = 0;
        $movements = [];
        foreach ($sie['vouchers'] as $v) {
            $series = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $v['series']) ?: 'A', 0, 5));
            $label = $series . ($v['number'] ?? '?');
            $rows = array_values(array_filter($v['rows'], fn ($r) => $r['amount'] !== 0));
            if ($rows) {
                $droppedRows += count($v['rows']) - count($rows);
                foreach ($v['rows'] as $r) {
                    if ($r['amount'] === 0) {
                        $droppedList[] = ['label' => $label, 'date' => $v['date'], 'account' => $r['account'], 'name' => $sie['accounts'][$r['account']] ?? '', 'description' => $v['description']];
                    }
                }
            }
            if (!$rows) {
                $skipped[] = ['label' => $label, 'date' => $v['date'], 'description' => $v['description']];
                continue;
            }
            $sum = array_sum(array_column($rows, 'amount'));
            if (count($rows) < 2 || $sum !== 0) {
                $errors[] = ['sie.e_unbalanced', ['ver' => $label, 'diff' => Money::format($sum)]];
            }
            if ($v['date'] < $start || $v['date'] > $end) {
                $errors[] = ['sie.e_date_outside', ['ver' => $label, 'date' => $v['date']]];
            }
            foreach ($rows as $r) {
                if ($r['account'] < 1000 || $r['account'] > 9999) {
                    $errors[] = ['sie.e_bad_account', ['ver' => $label, 'account' => $r['account']]];
                }
                $movements[$r['account']] = ($movements[$r['account']] ?? 0) + $r['amount'];
                if ($r['amount'] > 0) {
                    $debitTotal += $r['amount'];
                }
            }
            if ($v['number'] !== null && isset($seen[$label])) {
                $errors[] = ['sie.e_duplicate_number', ['ver' => $label]];
            }
            $seen[$label] = true;
            $b = &$bySeries[$series];
            $b['count'] = ($b['count'] ?? 0) + 1;
            if ($v['number'] !== null) {
                $b['first'] = min($b['first'] ?? PHP_INT_MAX, $v['number']);
                $b['last'] = max($b['last'] ?? 0, $v['number']);
            }
            unset($b);
            $plan[] = ['series' => $series, 'number' => $v['number'], 'date' => $v['date'], 'description' => $v['description'], 'rows' => $rows];
        }
        ksort($bySeries);
        if ($skipped) {
            $warnings[] = ['sie.w_skipped_zero', ['count' => count($skipped), 'list' => implode(', ', array_column($skipped, 'label'))]];
        }
        if ($droppedRows) {
            $warnings[] = ['sie.w_zero_rows', ['count' => $droppedRows]];
        }

        // Check our own closing balances against the file's #UB lines.
        $ubMismatch = [];
        foreach ($sie['ub'] as $acc => $ub) {
            if ($acc >= 3000) {
                continue;
            }
            $calc = ($sie['ib'][$acc] ?? 0) + ($movements[$acc] ?? 0);
            if ($calc !== $ub) {
                $ubMismatch[] = $acc;
            }
        }
        if ($ubMismatch) {
            $warnings[] = ['sie.w_ub_mismatch', ['list' => implode(', ', array_slice($ubMismatch, 0, 10))]];
        }
        $result = 0;
        foreach ($movements as $acc => $m) {
            if ($acc >= 3000) {
                $result -= $m;
            }
        }
        if (!$plan && !$ib) {
            $errors[] = ['sie.e_nothing', []];
        }

        return [
            'company' => ['name' => $sie['name'], 'orgnr' => $sie['orgnr'], 'program' => $sie['program']],
            'year' => ['start' => $start, 'end' => $end, 'exists' => (bool) $year],
            'accounts' => ['in_file' => count($fileAccounts), 'new' => count($newAccounts), 'new_list' => $newAccounts],
            'ib' => ['count' => count($ib), 'assets' => array_sum(array_filter($ib, fn ($v, $k) => $k < 2000, ARRAY_FILTER_USE_BOTH))],
            'vouchers' => ['in_file' => count($sie['vouchers']), 'import' => count($plan), 'skipped' => $skipped, 'dropped_rows' => $droppedList, 'by_series' => $bySeries, 'debit_total' => $debitTotal],
            'ub' => ['checked' => count(array_filter(array_keys($sie['ub']), fn ($a) => $a < 3000)), 'mismatch' => $ubMismatch],
            'result' => $result,
            'warnings' => $warnings,
            'errors' => $errors,
            '_sie' => $sie,
            '_plan' => $plan,
            '_ib' => $ib,
        ];
    }

    /**
     * Import a SIE4 file's current year (RAR 0) into the tenant: creates the year if missing,
     * missing accounts, opening balances and posted vouchers. Vouchers whose rows are all zero
     * are skipped and zero rows dropped (Fortnox writes both). Refuses if analyze() found errors.
     */
    public static function import(int $tenantId, string $raw): array
    {
        $a = self::analyze($tenantId, $raw);
        if ($a['errors']) {
            [$key, $params] = $a['errors'][0];
            throw new ValidationException($key, $params);
        }
        $sie = $a['_sie'];
        $ib = $a['_ib'];
        $start = $a['year']['start'];
        $end = $a['year']['end'];
        return Db::transaction(function () use ($tenantId, $sie, $ib, $a, $start, $end) {
            $year = FiscalYearService::forDate($tenantId, $start);
            if (!$year) {
                $yid = FiscalYearService::create($tenantId, $start, $end);
                $year = FiscalYearService::find($tenantId, $yid);
            }
            foreach ($sie['accounts'] as $num => $name) {
                if ($num >= 1000 && $num <= 9999) {
                    AccountService::ensure($tenantId, $num, $name);
                }
            }
            // SRU codes from the old system (e.g. Fortnox) drive the INK2 mapping; only fill accounts that have none.
            foreach ($sie['sru'] ?? [] as $num => $code) {
                Db::run('UPDATE bookkeeping_accounts SET sru_code = ? WHERE tenant_id = ? AND number = ? AND (sru_code IS NULL OR sru_code = \'\')', [$code, $tenantId, $num]);
            }
            if ($ib) {
                foreach (array_keys($ib) as $acc) {
                    AccountService::ensure($tenantId, $acc, $sie['accounts'][$acc] ?? (string) $acc);
                }
                Db::run('DELETE FROM bookkeeping_opening_balances WHERE fiscal_year_id = ?', [$year['id']]);
                foreach ($ib as $acc => $amt) {
                    Db::insert('bookkeeping_opening_balances', ['fiscal_year_id' => $year['id'], 'tenant_id' => $tenantId, 'account_number' => $acc, 'amount_ore' => $amt]);
                }
            }
            $count = 0;
            foreach ($a['_plan'] as $v) {
                $series = $v['series'];
                Db::run('INSERT IGNORE INTO bookkeeping_voucher_series (tenant_id, code, name) VALUES (?,?,?)', [$tenantId, $series, "Serie $series"]);
                $rows = [];
                foreach ($v['rows'] as $r) {
                    AccountService::ensure($tenantId, $r['account'], $sie['accounts'][$r['account']] ?? (string) $r['account']);
                    $rows[] = [
                        'account' => (string) $r['account'],
                        'description' => $r['description'],
                        'debit' => $r['amount'] > 0 ? Money::toDecimal($r['amount']) : '',
                        'credit' => $r['amount'] < 0 ? Money::toDecimal(-$r['amount']) : '',
                    ];
                }
                VoucherService::createPosted($tenantId, [
                    'date' => $v['date'],
                    'series' => $series,
                    'description' => $v['description'] !== '' ? $v['description'] : 'SIE',
                    'rows' => $rows,
                ], 'sie_import', $v['number']);
                $count++;
            }
            $summary = ['year' => "$start – $end", 'accounts' => count($sie['accounts']), 'opening_balances' => count($ib), 'vouchers' => $count, 'skipped' => count($a['vouchers']['skipped'])];
            Audit::log($tenantId, 'sie', (int) $year['id'], 'imported', null, $summary);
            return $summary;
        });
    }
}
