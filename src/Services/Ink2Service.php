<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;

/**
 * INK2 figures from the books: INK2R (räkenskapsschema), INK2S (skattemässiga justeringar), INK2 (huvudblankett),
 * the K2 annual report statements built from the same INK2R codes, and the SRU files (INFO.SRU + BLANKETTER.SRU)
 * that Skatteverket's "Filöverföring" e-service accepts. All amounts are öre unless the name says kronor.
 */
final class Ink2Service
{
    private static ?array $def = null;

    public static function def(): array
    {
        return self::$def ??= require App::root() . '/data/ink2.php';
    }

    /** INK2R field code for an account: its own SRU code when it is a known INK2R code, else the BAS range. */
    public static function codeFor(int $account, ?string $sru = null): ?string
    {
        $d = self::def();
        if ($sru !== null && isset($d['fields'][$sru]) && !in_array($d['fields'][$sru][3], ['result'], true)) {
            return $sru;
        }
        if ($account >= 8990) {
            return null; // 8999 Årets resultat is the result itself
        }
        foreach ($d['ranges'] as [$from, $to, $code]) {
            if ($account >= $from && $account <= $to) {
                return $code;
            }
        }
        return null;
    }

    /**
     * INK2R values per field code for a fiscal year, positive per the field's meaning (öre),
     * plus the per-account breakdown and the year's result.
     */
    public static function fromBooks(int $tenantId, array $year): array
    {
        $d = self::def();
        $sru = [];
        foreach (Db::all('SELECT number, sru_code FROM bookkeeping_accounts WHERE tenant_id = ?', [$tenantId]) as $a) {
            $sru[(int) $a['number']] = $a['sru_code'] !== null && $a['sru_code'] !== '' ? (string) $a['sru_code'] : null;
        }
        $net = []; // code => signed net (debit - credit)
        $accounts = []; // code => [account => debit - credit]
        $add = function (string $code, int $acc, int $amt) use (&$net, &$accounts) {
            $net[$code] = ($net[$code] ?? 0) + $amt;
            $accounts[$code][$acc] = ($accounts[$code][$acc] ?? 0) + $amt;
        };
        $unmapped = [];
        foreach (FiscalYearService::closingBalances($tenantId, (int) $year['id']) as $acc => $amt) {
            $code = self::codeFor($acc, $sru[$acc] ?? null);
            $code === null ? $unmapped[$acc] = $amt : $add($code, $acc, $amt);
        }
        $result = 0;
        foreach (ReportService::movements($tenantId, (int) $year['id'], $year['start_date'], $year['end_date']) as $acc => $m) {
            if ($acc < 3000 || $acc >= 8990) {
                continue;
            }
            $amt = $m['d'] - $m['c'];
            $result -= $amt;
            $code = self::codeFor($acc, $sru[$acc] ?? null);
            $code === null ? $unmapped[$acc] = $amt : $add($code, $acc, $amt);
        }
        // A booked 8999 (result moved to 2099) makes closingBalances put the result in 2099 already;
        // without it closingBalances adds the result to 2099 too, so 7302 always includes the year's result.
        $values = [];
        foreach ($net as $code => $n) {
            $code = (string) $code;
            $type = $d['fields'][$code][3];
            if (isset($d['pairs'][$code]) || in_array($code, $d['pairs'], true)) {
                $first = isset($d['pairs'][$code]) ? $code : (string) array_search($code, $d['pairs'], true);
                $second = $d['pairs'][$first];
                $values[$first] ??= 0;
                $values[$second] ??= 0;
                // Credit net (income) to the first code, debit net (cost) to the second.
                $n < 0 ? $values[$first] += -$n : $values[$second] += $n;
                continue;
            }
            $values[$code] = ($values[$code] ?? 0) + match ($type) {
                'asset', 'cost' => $n,
                default => -$n, // liab, income
            };
        }
        // Collapse pairs to one side
        foreach ($d['pairs'] as $first => $second) {
            if (isset($values[$first]) || isset($values[$second])) {
                $diff = ($values[$first] ?? 0) - ($values[$second] ?? 0);
                $values[$first] = max(0, $diff);
                $values[$second] = max(0, -$diff);
            }
        }
        $values[$result >= 0 ? '7450' : '7550'] = abs($result);
        $values = array_filter($values, fn ($v) => $v !== 0);
        return ['values' => $values, 'accounts' => $accounts, 'result' => $result, 'unmapped' => $unmapped];
    }

    /** Signed amount of a code for the statements: income/asset/liab positive, cost negative. */
    private static function signed(string|int $code, array $values): int
    {
        $code = (string) $code;
        $type = self::def()['fields'][$code][3] ?? 'asset';
        $v = $values[$code] ?? 0;
        return $type === 'cost' ? -$v : $v;
    }

    /**
     * K2 statements from INK2R values (from the books or from an uploaded earlier bokslut).
     * Returns ['income' => rows, 'balance' => rows, 'result' => öre, 'assets' => öre, 'liab' => öre].
     * Each row: [type, key, amount].
     */
    public static function statements(array $values): array
    {
        $d = self::def();
        $sum = fn (array $codes) => array_sum(array_map(fn ($c) => self::signed($c, $values), $codes));
        $result = ($values['7450'] ?? 0) - ($values['7550'] ?? 0);
        $codesOf = fn (string $type) => array_keys(array_filter($d['fields'], fn ($f) => $f[3] === $type));
        $fin = ['7414', '7415', '7423', '7416', '7417', '7521', '7522'];
        $op = ['7410', '7411', '7412', '7413', '7511', '7512', '7513', '7514', '7515', '7516', '7517'];
        $appr = ['7419', '7524', '7420', '7525', '7421', '7526', '7422', '7527'];
        $special = [
            '*fin' => $sum(array_merge($op, $fin)),
            '*bt' => $sum(array_merge($op, $fin, $appr)),
            '*all' => $result,
            '*assets' => $sum($codesOf('asset')),
            '*liab' => $sum($codesOf('liab')),
            '*result' => $result,
            '*retained' => ($values['7302'] ?? 0) - $result,
        ];
        $build = function (array $layout) use ($sum, $special) {
            $rows = [];
            foreach ($layout as $item) {
                [$type, $key] = $item;
                $codes = $item[2] ?? [];
                $amt = 0;
                foreach ($codes as $c) {
                    $amt += str_starts_with($c, '*') ? $special[$c] : $sum([$c]);
                }
                $rows[] = ['type' => $type, 'key' => $key, 'amount' => $amt, 'codes' => $codes];
            }
            return $rows;
        };
        return [
            'income' => $build($d['k2_income']),
            'balance' => $build($d['k2_balance']),
            'result' => $result,
            'assets' => $special['*assets'],
            'liab' => $special['*liab'],
            'equity' => ($values['7301'] ?? 0) + ($values['7302'] ?? 0),
            'untaxed' => ($values['7321'] ?? 0) + ($values['7322'] ?? 0) + ($values['7323'] ?? 0),
            'net_sales' => $values['7410'] ?? 0,
            'result_after_financial' => $special['*fin'],
        ];
    }

    /** Soliditet (%): (eget kapital + 79,4 % av obeskattade reserver) / balansomslutning. */
    public static function solidity(array $st): ?float
    {
        if ($st['assets'] <= 0) {
            return null;
        }
        return round(100 * ($st['equity'] + (1 - self::def()['tax_rate']) * $st['untaxed']) / $st['assets'], 1);
    }

    /**
     * Tax calculation (INK2S) from the books and the closing inputs.
     * $in: nondeductible_extra, taxfree_extra (öre), slr_percent (statslåneränta 30 nov året före), loss_carryforward (öre).
     */
    public static function tax(int $tenantId, array $year, array $in): array
    {
        $d = self::def();
        $mv = ReportService::movements($tenantId, (int) $year['id'], $year['start_date'], $year['end_date']);
        $inRanges = function (int $acc, array $ranges): bool {
            foreach ($ranges as [$f, $t]) {
                if ($acc >= $f && $acc <= $t) {
                    return true;
                }
            }
            return false;
        };
        $resultBeforeTax = 0;
        $bookedTax = 0;
        $nondeductible = 0;
        $taxfree = 0;
        $allocation = 0; // net allocation to periodiseringsfond booked this year (8810-8819 debit)
        foreach ($mv as $acc => $m) {
            if ($acc < 3000 || $acc >= 8990) {
                continue;
            }
            $net = $m['d'] - $m['c'];
            if ($acc >= 8900) {
                $bookedTax += $net;
                continue;
            }
            $resultBeforeTax -= $net;
            if ($inRanges($acc, $d['nondeductible_accounts'])) {
                $nondeductible += $net;
            }
            if ($inRanges($acc, $d['taxfree_accounts'])) {
                $taxfree -= $net;
            }
            if ($acc >= 8810 && $acc <= 8819) {
                $allocation += $net;
            }
        }
        $nondeductible += (int) ($in['nondeductible_extra'] ?? 0);
        $taxfree += (int) ($in['taxfree_extra'] ?? 0);

        // Schablonintäkt: periodiseringsfonder at the start of the year × statslåneräntan (lägst 0,5 %).
        $funds = 0;
        foreach (FiscalYearService::openingBalances($tenantId, (int) $year['id']) as $acc => $amt) {
            if ($acc >= 2110 && $acc <= 2149) {
                $funds -= $amt;
            }
        }
        $slr = isset($in['slr_percent']) && $in['slr_percent'] !== '' ? max(0.5, (float) $in['slr_percent']) : null;
        $schablon = $funds > 0 && $slr !== null ? (int) round($funds * $slr / 100) : 0;
        $loss = max(0, (int) ($in['loss_carryforward'] ?? 0));

        $bookResult = $resultBeforeTax - $bookedTax;
        $taxable = $bookResult + $bookedTax + $nondeductible - $taxfree + $schablon - $loss;
        $surplus = max(0, $taxable);
        $deficit = max(0, -$taxable);
        // Skatten beräknas på överskottet avrundat nedåt till helt hundratal kronor.
        $surplusRounded = intdiv(intdiv($surplus, 100), 100) * 100 * 100;
        $tax = intdiv((int) floor($surplusRounded * $d['tax_rate']), 100) * 100;
        // Max avsättning till periodiseringsfond: 25 % av överskottet före avsättningen.
        $beforeAllocation = $taxable + $allocation;
        $maxAllocation = $beforeAllocation > 0 ? intdiv(intdiv($beforeAllocation, 4), 100) * 100 : 0;

        $kr = fn (int $ore) => (int) round($ore / 100);
        $ink2s = array_filter([
            '7650' => $bookResult > 0 ? $kr($bookResult) : 0,
            '7750' => $bookResult < 0 ? $kr(-$bookResult) : 0,
            '7651' => $bookedTax > 0 ? $kr($bookedTax) : 0,
            '7653' => $nondeductible > 0 ? $kr($nondeductible) : 0,
            '7755' => $taxfree > 0 ? $kr($taxfree) : 0,
            '7654' => $kr($schablon),
            '7763' => $kr($loss),
            '7670' => $kr($surplus),
            '7770' => $kr($deficit),
        ]);
        $ink2 = array_filter(['7104' => $kr($surplus), '7114' => $kr($deficit)]);

        return [
            'result_before_tax' => $resultBeforeTax,
            'booked_tax' => $bookedTax,
            'book_result' => $bookResult,
            'nondeductible' => $nondeductible,
            'taxfree' => $taxfree,
            'tax_allocation_funds' => $funds,
            'slr_percent' => $slr,
            'schablon' => $schablon,
            'loss_carryforward' => $loss,
            'taxable' => $taxable,
            'surplus' => $surplus,
            'deficit' => $deficit,
            'tax' => $tax,
            'tax_to_book' => $tax - $bookedTax,
            'allocation_booked' => $allocation,
            'max_allocation' => max(0, $maxAllocation - $allocation),
            'ink2s' => $ink2s,
            'ink2' => $ink2,
        ];
    }

    /** Skatteverket's beskattningsperiod for a fiscal year, e.g. 2025P4 (year ending Sep–Dec 2025). */
    public static function period(array $year): string
    {
        $m = (int) substr($year['end_date'], 5, 2);
        $p = $m <= 4 ? 1 : ($m <= 6 ? 2 : ($m <= 8 ? 3 : 4));
        return substr($year['end_date'], 0, 4) . 'P' . $p;
    }

    /** 12-digit identity used in SRU files: 16 + organisationsnummer for legal persons. */
    public static function sruIdentity(string $orgNr): string
    {
        $digits = preg_replace('/\D/', '', $orgNr);
        return strlen($digits) === 10 ? '16' . $digits : $digits;
    }

    /**
     * INFO.SRU and BLANKETTER.SRU (ISO 8859-1, CRLF). Amounts in whole kronor.
     * @return array{info:string, blanketter:string}
     */
    public static function sruFiles(array $tenant, array $year, array $ink2r, array $tax, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $id = self::sruIdentity((string) $tenant['org_nr']);
        $stamp = $now->format('Ymd') . ' ' . $now->format('His');
        $period = self::period($year);
        $clean = fn (string $s) => trim(preg_replace('/[\r\n#]+/', ' ', $s));
        $info = [
            '#DATABESKRIVNING_START',
            '#PRODUKT SRU',
            '#SKAPAD ' . $stamp,
            '#PROGRAM CASSBOOKKEEPING 1.0',
            '#FILNAMN BLANKETTER.SRU',
            '#DATABESKRIVNING_SLUT',
            '#MEDIELEV_START',
            '#ORGNR ' . $id,
            '#NAMN ' . $clean((string) $tenant['name']),
        ];
        if (trim((string) $tenant['address_line1']) !== '') {
            $info[] = '#ADRESS ' . $clean((string) $tenant['address_line1']);
        }
        if (trim((string) $tenant['postal_code']) !== '') {
            $info[] = '#POSTNR ' . preg_replace('/\D/', '', (string) $tenant['postal_code']);
        }
        if (trim((string) $tenant['city']) !== '') {
            $info[] = '#POSTORT ' . $clean((string) $tenant['city']);
        }
        if (trim((string) $tenant['email']) !== '') {
            $info[] = '#EMAIL ' . $clean((string) $tenant['email']);
        }
        $info[] = '#MEDIELEV_SLUT';

        $dates = ['7011' => str_replace('-', '', $year['start_date']), '7012' => str_replace('-', '', $year['end_date'])];
        $block = function (string $form, array $fields) use ($id, $stamp, $tenant, $clean, $dates): array {
            $out = ['#BLANKETT ' . $form, '#IDENTITET ' . $id . ' ' . $stamp, '#NAMN ' . $clean((string) $tenant['name'])];
            foreach ($dates as $k => $v) {
                $out[] = "#UPPGIFT $k $v";
            }
            foreach ($fields as $code => $kr) {
                if ($kr !== 0) {
                    $out[] = "#UPPGIFT $code $kr";
                }
            }
            $out[] = '#BLANKETTSLUT';
            return $out;
        };
        $kr = array_map(fn ($ore) => (int) round($ore / 100), $ink2r);
        ksort($kr, SORT_STRING);
        $ink2s = $tax['ink2s'];
        ksort($ink2s, SORT_STRING);
        $blanketter = array_merge(
            $block('INK2-' . $period, $tax['ink2']),
            $block('INK2R-' . $period, $kr),
            $block('INK2S-' . $period, $ink2s),
            ['#FIL_SLUT']
        );
        $enc = fn (array $lines) => (string) (@iconv('UTF-8', 'ISO-8859-1//TRANSLIT', implode("\r\n", $lines) . "\r\n") ?: implode("\r\n", $lines) . "\r\n");
        return ['info' => $enc($info), 'blanketter' => $enc($blanketter)];
    }

    /**
     * Parse an SRU file (BLANKETTER.SRU, or INFO.SRU which yields no forms).
     * Returns ['orgnr' => ?, 'forms' => ['INK2R' => [code => kronor], ...], 'period' => '2025P4'|null, 'start' => ?, 'end' => ?].
     */
    public static function parseSru(string $raw): array
    {
        $text = mb_check_encoding($raw, 'UTF-8') ? $raw : (string) @iconv('ISO-8859-1', 'UTF-8', $raw);
        $out = ['orgnr' => null, 'forms' => [], 'period' => null, 'start' => null, 'end' => null, 'name' => null];
        $form = null;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $p = preg_split('/\s+/', trim($line), 3);
            switch (strtoupper($p[0] ?? '')) {
                case '#BLANKETT':
                    $full = $p[1] ?? '';
                    $form = preg_replace('/-.*$/', '', $full);
                    if (preg_match('/-(\d{4}P\d)$/', $full, $m)) {
                        $out['period'] = $m[1];
                    }
                    $out['forms'][$form] ??= [];
                    break;
                case '#IDENTITET':
                    $out['orgnr'] ??= $p[1] ?? null;
                    break;
                case '#ORGNR':
                    $out['orgnr'] ??= $p[1] ?? null;
                    break;
                case '#NAMN':
                    $out['name'] ??= trim(($p[1] ?? '') . ' ' . ($p[2] ?? ''));
                    break;
                case '#UPPGIFT':
                    if ($form !== null && isset($p[1], $p[2])) {
                        $val = trim($p[2]);
                        if ($p[1] === '7011' || $p[1] === '7012') {
                            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $val, $m)) {
                                $out[$p[1] === '7011' ? 'start' : 'end'] = "$m[1]-$m[2]-$m[3]";
                            }
                        } elseif (preg_match('/^-?\d+$/', $val)) {
                            $out['forms'][$form][$p[1]] = (int) $val;
                        }
                    }
                    break;
                case '#BLANKETTSLUT':
                    $form = null;
                    break;
            }
        }
        return $out;
    }
}
