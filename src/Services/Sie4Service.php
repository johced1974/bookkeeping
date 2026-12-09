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
        $res = ['orgnr' => null, 'name' => null, 'years' => [], 'accounts' => [], 'ib' => [], 'vouchers' => []];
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
                case '#FNAMN': $res['name'] = $t[1] ?? null; break;
                case '#RAR': $res['years'][(int) $t[1]] = [self::date($t[2] ?? ''), self::date($t[3] ?? '')]; break;
                case '#KONTO': $res['accounts'][(int) $t[1]] = $t[2] ?? ''; break;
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
     * Import a SIE4 file's current year (RAR 0) into the tenant: creates the year if missing,
     * missing accounts, opening balances and posted vouchers. Refuses if the year already has vouchers.
     */
    public static function import(int $tenantId, string $raw): array
    {
        $sie = self::parse($raw);
        if (!isset($sie['years'][0])) {
            throw new ValidationException('error.sie_invalid', ['detail' => '#RAR 0 missing']);
        }
        [$start, $end] = $sie['years'][0];
        return Db::transaction(function () use ($tenantId, $sie, $start, $end) {
            $year = FiscalYearService::forDate($tenantId, $start);
            if ($year && ($year['start_date'] !== $start || $year['end_date'] !== $end)) {
                throw new ValidationException('error.sie_year_mismatch');
            }
            if (!$year) {
                $yid = FiscalYearService::create($tenantId, $start, $end);
                $year = FiscalYearService::find($tenantId, $yid);
            }
            if (Db::value('SELECT COUNT(*) FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ?', [$tenantId, $year['id']])) {
                throw new ValidationException('error.sie_year_not_empty');
            }
            foreach ($sie['accounts'] as $num => $name) {
                if ($num >= 1000 && $num <= 9999) {
                    AccountService::ensure($tenantId, $num, $name);
                }
            }
            $ib = array_filter($sie['ib'], fn ($v, $k) => $v !== 0 && $k < 3000, ARRAY_FILTER_USE_BOTH);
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
            foreach ($sie['vouchers'] as $v) {
                $series = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $v['series']) ?: 'A', 0, 5));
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
            $summary = ['year' => "$start – $end", 'accounts' => count($sie['accounts']), 'opening_balances' => count($ib), 'vouchers' => $count];
            Audit::log($tenantId, 'sie', (int) $year['id'], 'imported', null, $summary);
            return $summary;
        });
    }
}
