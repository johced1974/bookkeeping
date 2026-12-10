<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;
use App\Services\OrgNr;

/**
 * Reads bank and Skattekonto statements without AI:
 *  - ISO 20022 camt.053 (XML), which every Swedish bank can export and open-banking feeds use,
 *  - CSV / TSV / semicolon files (Swedbank, SEB, Nordea, Handelsbanken, Länsförsäkringar, Skatteverket …),
 *  - Excel .xlsx, and "xls" files that are really HTML tables (common bank export).
 * Columns are found from the header row (Swedish and English names), so new banks usually work as-is.
 *
 * Result: ['format', 'kind_hint' (bank|tax|null), 'account_ref', 'opening' (öre|null), 'closing' (öre|null),
 *          'lines' => [['date','value_date','amount' (öre, + = money in),'balance','text','counterparty','reference','ref']]].
 * Throws ValidationException('stmt.unreadable') when the file is not one of these (PDF and images go to the AI).
 */
final class StatementParser
{
    /** Header names, lower case. The first matching column wins, so the order is the preference. */
    private const COLS = [
        'date' => ['bokföringsdag', 'bokföringsdatum', 'bokförd', 'bokf.dag', 'bokf. datum', 'booking date', 'bookingdate', 'transaktionsdag', 'transaktionsdatum', 'reskontradatum', 'datum', 'date', 'transaction date'],
        'value_date' => ['valutadag', 'valutadatum', 'value date', 'valuedate'],
        'amount' => ['belopp sek', 'belopp i sek', 'belopp', 'transaktionsbelopp', 'amount', 'summa', 'kronor'],
        'in' => ['insättning', 'insättningar', 'inbetalning', 'in', 'kredit', 'credit'],
        'out' => ['uttag', 'utbetalning', 'ut', 'debet', 'debit'],
        'balance' => ['bokfört saldo', 'saldo', 'balance', 'disponibelt belopp'],
        'text' => ['beskrivning', 'text/mottagare', 'text', 'transaktionstext', 'rubrik', 'transaktion', 'specifikation', 'transaktionstyp', 'description', 'transaction', 'händelse'],
        'counterparty' => ['namn', 'mottagare', 'avsändare', 'motpart', 'name', 'counterparty', 'payee'],
        'account' => ['kontonummer', 'account number', 'konto'],
        'clearing' => ['clearingnummer', 'clearing'],
        'reference' => ['referens', 'meddelande', 'ocr', 'reference', 'message', 'verifikationsnummer'],
    ];

    /** Typical Skattekonto texts. */
    public const TAX_HINT = '/debiterad preliminärskatt|preliminärskatt|arbetsgivaravgift|avdragen skatt|inbetalning bokförd|intäktsränta|kostnadsränta|slutlig skatt|skattekonto|moms (jan|feb|mar|apr|maj|jun|jul|aug|sep|okt|nov|dec)/iu';

    public static function parse(string $raw, string $filename = ''): array
    {
        $raw = (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $head = ltrim(substr($raw, 0, 4000));
        if (str_starts_with($raw, "PK\x03\x04")) {
            $out = self::fromRows(self::xlsxRows($raw), 'xlsx');
        } elseif (str_starts_with($head, '<?xml') || str_starts_with($head, '<Document')) {
            $out = self::camt($raw);
        } elseif (stripos($head, '<table') !== false || stripos($head, '<html') !== false) {
            $out = self::fromRows(self::htmlRows($raw), 'html');
        } elseif (str_starts_with($raw, '%PDF') || preg_match('/[\x00-\x08\x0E-\x1A]/', substr($raw, 0, 2000))) {
            throw new ValidationException('stmt.unreadable');
        } else {
            $out = self::fromRows(self::csvRows($raw), 'csv');
        }
        if (!$out['lines']) {
            throw new ValidationException('stmt.unreadable');
        }
        if ($out['kind_hint'] === null) {
            $hits = 0;
            foreach ($out['lines'] as $l) {
                $hits += preg_match(self::TAX_HINT, $l['text']) ? 1 : 0;
            }
            if (stripos($filename, 'skattekonto') !== false || $hits >= max(1, (int) ceil(count($out['lines']) * 0.3))) {
                $out['kind_hint'] = 'tax';
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ camt.053

    private static function camt(string $raw): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if (!$xml) {
            throw new ValidationException('stmt.unreadable');
        }
        // Namespaces differ between camt.053 versions: read by local name.
        $x = fn (\SimpleXMLElement $n, string $path) => $n->xpath(implode('/', array_map(fn ($p) => "*[local-name()='$p']", explode('/', $path)))) ?: [];
        $s = fn (\SimpleXMLElement $n, string $path) => ($r = $x($n, $path)) ? trim((string) $r[0]) : '';
        $stmts = $xml->xpath("//*[local-name()='Stmt']") ?: [];
        if (!$stmts) {
            throw new ValidationException('stmt.unreadable');
        }
        $out = ['format' => 'camt053', 'kind_hint' => 'bank', 'account_ref' => '', 'holder_name' => '', 'holder_orgnr' => '', 'opening' => null, 'closing' => null, 'lines' => []];
        foreach ($stmts as $st) {
            $out['account_ref'] = $out['account_ref'] ?: ($s($st, 'Acct/Id/IBAN') ?: $s($st, 'Acct/Id/Othr/Id'));
            $out['holder_name'] = $out['holder_name'] ?: $s($st, 'Acct/Ownr/Nm');
            $out['holder_orgnr'] = $out['holder_orgnr'] ?: (OrgNr::normalize($s($st, 'Acct/Ownr/Id/OrgId/Othr/Id')) ?? '');
            foreach ($x($st, 'Bal') as $bal) {
                $code = $s($bal, 'Tp/CdOrPrtry/Cd');
                $amt = self::amount($s($bal, 'Amt'));
                if ($amt === null) {
                    continue;
                }
                $amt = $s($bal, 'CdtDbtInd') === 'DBIT' ? -$amt : $amt;
                if (in_array($code, ['OPBD', 'PRCD'], true) && $out['opening'] === null) {
                    $out['opening'] = $amt;
                } elseif (in_array($code, ['CLBD'], true)) {
                    $out['closing'] = $amt;
                }
            }
            foreach ($x($st, 'Ntry') as $n) {
                if (in_array($s($n, 'Sts') ?: $s($n, 'Sts/Cd'), ['PDNG', 'INFO'], true)) {
                    continue; // not booked yet
                }
                $amt = self::amount($s($n, 'Amt'));
                $date = self::date($s($n, 'BookgDt/Dt') ?: substr($s($n, 'BookgDt/DtTm'), 0, 10));
                if ($amt === null || !$date) {
                    continue;
                }
                $credit = $s($n, 'CdtDbtInd') === 'CRDT';
                $amt = $credit ? $amt : -$amt;
                $party = $credit ? ($s($n, 'NtryDtls/TxDtls/RltdPties/Dbtr/Nm') ?: $s($n, 'NtryDtls/TxDtls/RltdPties/Dbtr/Pty/Nm'))
                    : ($s($n, 'NtryDtls/TxDtls/RltdPties/Cdtr/Nm') ?: $s($n, 'NtryDtls/TxDtls/RltdPties/Cdtr/Pty/Nm'));
                $ref = $s($n, 'NtryDtls/TxDtls/RmtInf/Strd/CdtrRefInf/Ref') ?: $s($n, 'NtryDtls/TxDtls/RmtInf/Ustrd');
                $text = $s($n, 'AddtlNtryInf') ?: ($s($n, 'NtryDtls/TxDtls/AddtlTxInf') ?: ($party ?: $ref));
                $out['lines'][] = [
                    'date' => $date,
                    'value_date' => self::date($s($n, 'ValDt/Dt')),
                    'amount' => $amt,
                    'balance' => null,
                    'text' => $text,
                    'counterparty' => $party,
                    'reference' => $ref,
                    'ref' => $s($n, 'AcctSvcrRef') ?: $s($n, 'NtryRef'),
                ];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ tables

    /** Turn rows of cells into statement lines using the header row. */
    private static function fromRows(array $rows, string $format): array
    {
        $out = ['format' => $format, 'kind_hint' => null, 'account_ref' => '', 'holder_name' => '', 'holder_orgnr' => '', 'opening' => null, 'closing' => null, 'lines' => []];
        $map = null;
        foreach ($rows as $i => $row) {
            $cells = array_map(fn ($c) => trim((string) $c), $row);
            if ($map === null) {
                $map = self::headerMap($cells);
                if ($map === null) {
                    // Lines above the header: look for an account number or "Skattekonto".
                    $joined = implode(' ', $cells);
                    if (stripos($joined, 'skattekonto') !== false) {
                        $out['kind_hint'] = 'tax';
                    }
                    // Org.nr / personnummer of the holder ("Skattekonto 556677-8899 Testbolaget AB").
                    if (!$out['holder_orgnr'] && preg_match_all('/(?<![\d-])(\d{6}|\d{8})-?(\d{4})(?![\d-])/', $joined, $mm, PREG_SET_ORDER)) {
                        foreach ($mm as $m) {
                            if ($n = OrgNr::normalize($m[1] . $m[2])) {
                                $out['holder_orgnr'] = $n;
                                $rest = trim((string) preg_replace('/^.*?' . preg_quote($m[0], '/') . '[\s,:;-]*/u', '', $joined));
                                if ($rest !== '' && preg_match('/\p{L}/u', $rest)) {
                                    $out['holder_name'] = mb_substr($rest, 0, 120);
                                }
                                break;
                            }
                        }
                    }
                    if (!$out['account_ref'] && preg_match('/\b(SE\d{2}[\d ]{10,30}|\d{4}[- ,]\d[\d -]{5,14}\d)\b/', $joined, $m)) {
                        $out['account_ref'] = trim($m[1]);
                    }
                    if ($i > 40) {
                        break;
                    }
                }
                continue;
            }
            $get = fn (string $k) => isset($map[$k]) ? ($cells[$map[$k]] ?? '') : '';
            if (!$out['account_ref'] && $get('account') !== '') {
                $out['account_ref'] = trim(($get('clearing') !== '' ? $get('clearing') . '-' : '') . $get('account'));
            }
            $text = $get('text');
            $date = self::date($get('date'));
            $balance = self::amount($get('balance'));
            if (isset($map['amount'])) {
                $amount = self::amount($get('amount'));
            } else {
                $in = self::amount($get('in'));
                $outAmt = self::amount($get('out'));
                $amount = $in === null && $outAmt === null ? null : (int) $in - abs((int) $outAmt);
            }
            // "Ingående saldo" / "Utgående saldo" rows hold the balances, not transactions.
            if (preg_match('/^(ingående|utgående) saldo|^(opening|closing) balance/iu', $text)) {
                $val = $balance ?? $amount;
                if (preg_match('/^(ingående|opening)/iu', $text)) {
                    $out['opening'] ??= $val;
                } else {
                    $out['closing'] = $val;
                }
                continue;
            }
            if (!$date || $amount === null || $amount === 0) {
                continue;
            }
            $out['lines'][] = [
                'date' => $date,
                'value_date' => self::date($get('value_date')),
                'amount' => $amount,
                'balance' => $balance,
                'text' => $text,
                'counterparty' => $get('counterparty'),
                'reference' => $get('reference'),
                'ref' => '',
            ];
        }
        if ($map === null) {
            throw new ValidationException('stmt.unreadable');
        }
        // Most banks list the newest first: keep the file order for the balance, but sort by date.
        if (count($out['lines']) > 1 && $out['lines'][0]['date'] > end($out['lines'])['date']) {
            $out['lines'] = array_reverse($out['lines']);
        }
        $withBal = array_values(array_filter($out['lines'], fn ($l) => $l['balance'] !== null));
        if ($withBal) {
            $out['closing'] ??= end($withBal)['balance'];
            $out['opening'] ??= $withBal[0]['balance'] - $withBal[0]['amount'];
        }
        return $out;
    }

    /** Column index per field, or null when this row is not a header (needs a date and an amount column). */
    private static function headerMap(array $cells): ?array
    {
        $norm = array_map(fn ($c) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $c), " \"'*:")), $cells);
        $map = [];
        foreach (self::COLS as $field => $names) {
            foreach ($names as $name) {
                foreach ($norm as $idx => $c) {
                    if ($c === $name && !in_array($idx, $map, true)) {
                        $map[$field] = $idx;
                        break 2;
                    }
                }
            }
        }
        if (!isset($map['text'])) {
            foreach ($norm as $idx => $c) {
                if ($c !== '' && !in_array($idx, $map, true) && preg_match('/text|beskriv|meddel|mottag/u', $c)) {
                    $map['text'] = $idx;
                    break;
                }
            }
        }
        $hasAmount = isset($map['amount']) || (isset($map['in']) && isset($map['out']));
        return isset($map['date']) && $hasAmount ? $map : null;
    }

    private static function csvRows(string $raw): array
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        $sample = implode("\n", array_slice($lines, 0, 30));
        $counts = ['tab' => substr_count($sample, "\t"), ';' => substr_count($sample, ';'), ',' => substr_count($sample, ',')];
        arsort($counts);
        $delim = array_key_first($counts) === 'tab' ? "\t" : array_key_first($counts);
        // Comma-decimal files are separated by ; or tab; only pick comma when nothing else is there.
        if ($delim === ',' && $counts[';'] > 0) {
            $delim = ';';
        }
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $rows[] = str_getcsv($line, $delim, '"', '');
        }
        return $rows;
    }

    private static function htmlRows(string $raw): array
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $raw, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        $rows = [];
        foreach ($doc->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $td) {
                if ($td instanceof \DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent));
                }
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        return $rows;
    }

    /** First worksheet of an .xlsx file as rows of strings (dates as YYYY-MM-DD where the cell is a date). */
    private static function xlsxRows(string $raw): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'bkx');
        file_put_contents($tmp, $raw);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new ValidationException('stmt.unreadable');
        }
        try {
            $load = function (string $name) use ($zip): ?\SimpleXMLElement {
                $s = $zip->getFromName($name);
                return $s === false ? null : (simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET) ?: null);
            };
            $strings = [];
            if ($ss = $load('xl/sharedStrings.xml')) {
                foreach ($ss->si as $si) {
                    $t = (string) $si->t;
                    foreach ($si->r as $r) {
                        $t .= (string) $r->t;
                    }
                    $strings[] = $t;
                }
            }
            // Date styles: numFmt ids 14-22 and custom formats containing d/m/y.
            $dateStyles = [];
            if ($st = $load('xl/styles.xml')) {
                $custom = [];
                foreach ($st->numFmts->numFmt ?? [] as $f) {
                    $custom[(int) $f['numFmtId']] = (string) $f['formatCode'];
                }
                $i = 0;
                foreach ($st->cellXfs->xf ?? [] as $xf) {
                    $id = (int) $xf['numFmtId'];
                    $dateStyles[$i++] = ($id >= 14 && $id <= 22) || (isset($custom[$id]) && preg_match('/[dy]/i', preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $custom[$id])));
                }
            }
            $sheet = 'xl/worksheets/sheet1.xml';
            $wb = $load('xl/workbook.xml');
            $rels = $load('xl/_rels/workbook.xml.rels');
            if ($wb && $rels && isset($wb->sheets->sheet[0])) {
                $rid = (string) $wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rels->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = ltrim((string) $rel['Target'], '/');
                        $sheet = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
                    }
                }
            }
            $ws = $load($sheet);
            if (!$ws) {
                throw new ValidationException('stmt.unreadable');
            }
            $rows = [];
            foreach ($ws->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $col = 0;
                    foreach (str_split(preg_replace('/\d+/', '', (string) $c['r'])) as $ch) {
                        $col = $col * 26 + (ord($ch) - 64);
                    }
                    $type = (string) $c['t'];
                    $v = (string) $c->v;
                    if ($type === 's') {
                        $v = $strings[(int) $v] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $v = (string) $c->is->t;
                    } elseif ($v !== '' && is_numeric($v) && !empty($dateStyles[(int) $c['s']])) {
                        $v = gmdate('Y-m-d', (int) round(((float) $v - 25569) * 86400));
                    } elseif ($v !== '' && is_numeric($v)) {
                        $v = (string) round((float) $v, 2);
                    }
                    $cells[max(0, $col - 1)] = $v;
                }
                if ($cells) {
                    $max = max(array_keys($cells));
                    $rows[] = array_map(fn ($i) => $cells[$i] ?? '', range(0, $max));
                }
            }
            return $rows;
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    // ------------------------------------------------------------------ values

    /** "2026-01-31", "20260131", "2026/01/31", "31.01.2026", "31/01/2026", "26-01-31" → YYYY-MM-DD, else null. */
    public static function date(string $s): ?string
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        $patterns = [
            '/^(\d{4})-(\d{1,2})-(\d{1,2})/' => [1, 2, 3],
            '/^(\d{4})\/(\d{1,2})\/(\d{1,2})/' => [1, 2, 3],
            '/^(\d{4})(\d{2})(\d{2})$/' => [1, 2, 3],
            '/^(\d{1,2})[.\/](\d{1,2})[.\/](\d{4})/' => [3, 2, 1],
            '/^(\d{2})-(\d{2})-(\d{2})$/' => [1, 2, 3],
        ];
        foreach ($patterns as $re => [$yi, $mi, $di]) {
            if (preg_match($re, $s, $m)) {
                $y = (int) $m[$yi];
                $y = $y < 100 ? 2000 + $y : $y;
                if (checkdate((int) $m[$mi], (int) $m[$di], $y)) {
                    return sprintf('%04d-%02d-%02d', $y, (int) $m[$mi], (int) $m[$di]);
                }
            }
        }
        return null;
    }

    /** Amount in öre from "1 234,50", "-1234.5", "1.234,50", "1234,50-", "(12,00)", "12 kr". Null when empty or not a number. */
    public static function amount(string $s): ?int
    {
        $s = str_replace(["\u{00A0}", "\u{202F}", ' ', "'", 'kr', 'SEK', '−', '–'], ['', '', '', '', '', '', '-', '-'], trim($s));
        if ($s === '') {
            return null;
        }
        $neg = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $s = $m[1];
            $neg = true;
        }
        if (str_ends_with($s, '-')) {
            $s = substr($s, 0, -1);
            $neg = true;
        }
        if (str_starts_with($s, '+')) {
            $s = substr($s, 1);
        }
        if (str_starts_with($s, '-')) {
            $s = substr($s, 1);
            $neg = !$neg;
        }
        $comma = substr_count($s, ',');
        $dot = substr_count($s, '.');
        if ($comma && $dot) {
            $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
        } elseif ($comma > 1) {
            $s = str_replace(',', '', $s);
        } elseif ($dot > 1) {
            $s = str_replace('.', '', $s);
        } else {
            $s = str_replace(',', '.', $s);
        }
        if (!preg_match('/^\d+(\.\d+)?$/', $s)) {
            return null;
        }
        $ore = (int) round((float) $s * 100);
        return $neg ? -$ore : $ore;
    }
}
