<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;

/**
 * Verifikat. Lifecycle:
 *  - draft: freely editable (autosaved), no number, not part of any report.
 *  - posted: has a gapless number per series and fiscal year. Can still be corrected while its
 *    period is unlocked; every change is written to the audit log with before/after (BFL 5 kap 5 §).
 *    In a locked period it can only be corrected with a reversing voucher.
 */
final class VoucherService
{
    public const MAX_ROWS = 500;

    public static function find(int $tenantId, int $id): ?array
    {
        $v = Db::one('SELECT * FROM bookkeeping_vouchers WHERE tenant_id = ? AND id = ?', [$tenantId, $id]);
        if ($v) {
            $v['rows'] = Db::all('SELECT row_no, account_number, description, debit_ore, credit_ore FROM bookkeeping_voucher_rows WHERE voucher_id = ? ORDER BY row_no', [$id]);
        }
        return $v;
    }

    public static function label(array $v): string
    {
        return $v['number'] === null ? '—' : $v['series'] . $v['number'];
    }

    /**
     * Normalize client input into ['date','description','series','rows'=>[[account,description,debit,credit]]].
     * Empty rows are dropped. Throws ValidationException on malformed values.
     */
    public static function normalize(int $tenantId, array $in, bool $lenient = false, array &$warnings = []): array
    {
        $date = trim((string) ($in['date'] ?? ''));
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw new ValidationException('error.invalid_date');
        }
        $series = strtoupper(trim((string) ($in['series'] ?? 'A'))) ?: 'A';
        if (!Db::value('SELECT 1 FROM bookkeeping_voucher_series WHERE tenant_id = ? AND code = ?', [$tenantId, $series])) {
            throw new ValidationException('error.invalid_series');
        }
        $accounts = AccountService::map($tenantId);
        $rows = [];
        foreach (array_values((array) ($in['rows'] ?? [])) as $i => $r) {
            $acc = trim((string) ($r['account'] ?? ''));
            $debit = Money::parse($r['debit'] ?? null) ?? 0;
            $credit = Money::parse($r['credit'] ?? null) ?? 0;
            $text = mb_substr(trim((string) ($r['description'] ?? '')), 0, 255);
            if ($acc === '' && $debit === 0 && $credit === 0 && $text === '') {
                continue;
            }
            // A negative amount is moved to the other side.
            if ($debit < 0) { $credit -= $debit; $debit = 0; }
            if ($credit < 0) { $debit -= $credit; $credit = 0; }
            $accNum = null;
            if ($acc !== '') {
                if (!ctype_digit($acc) || !isset($accounts[(int) $acc])) {
                    if (!$lenient) {
                        throw new ValidationException('error.unknown_account', ['account' => $acc, 'row' => $i + 1]);
                    }
                    // Drafts are saved anyway; the unknown account is dropped and reported.
                    $warnings[] = \App\Core\I18n::get('error.unknown_account', ['account' => $acc, 'row' => $i + 1]);
                } else {
                    $accNum = (int) $acc;
                }
            }
            $rows[] = ['account_number' => $accNum, 'description' => $text, 'debit_ore' => $debit, 'credit_ore' => $credit];
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new ValidationException('error.too_many_rows');
        }
        return [
            'date' => $date,
            'series' => $series,
            'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 255),
            'rows' => $rows,
            'participants' => mb_substr(trim((string) ($in['participants'] ?? '')), 0, 2000),
            'purpose' => mb_substr(trim((string) ($in['purpose'] ?? '')), 0, 500),
        ];
    }

    /** Representation accounts (extern 607x, intern/personal 763x): participants and purpose should be documented. */
    public static function isRepresentationAccount(?int $n): bool
    {
        return $n !== null && (($n >= 6070 && $n <= 6079) || ($n >= 7630 && $n <= 7639));
    }

    public static function hasRepresentation(array $rows): bool
    {
        foreach ($rows as $r) {
            if (self::isRepresentationAccount(isset($r['account_number']) ? ($r['account_number'] === null ? null : (int) $r['account_number']) : null)) {
                return true;
            }
        }
        return false;
    }

    /** Errors that prevent posting; empty array when the voucher is complete and balanced. */
    public static function postingErrors(array $data): array
    {
        $errors = [];
        if ($data['description'] === '') {
            $errors[] = 'error.description_required';
        }
        $debit = $credit = 0;
        $withAmount = 0;
        foreach ($data['rows'] as $r) {
            $debit += $r['debit_ore'];
            $credit += $r['credit_ore'];
            if ($r['debit_ore'] || $r['credit_ore']) {
                $withAmount++;
                if ($r['account_number'] === null) {
                    $errors[] = 'error.row_missing_account';
                }
            }
            if ($r['debit_ore'] && $r['credit_ore']) {
                $errors[] = 'error.row_both_sides';
            }
        }
        if ($withAmount < 2) {
            $errors[] = 'error.min_two_rows';
        }
        if ($debit !== $credit) {
            $errors[] = 'error.unbalanced';
        }
        if ($debit === 0) {
            $errors[] = 'error.zero_voucher';
        }
        return array_values(array_unique($errors));
    }

    public static function totals(array $rows): array
    {
        $d = $c = 0;
        foreach ($rows as $r) {
            $d += (int) $r['debit_ore'];
            $c += (int) $r['credit_ore'];
        }
        return ['debit' => $d, 'credit' => $c, 'diff' => $d - $c];
    }

    private static function yearFor(int $tenantId, string $date): array
    {
        $year = FiscalYearService::forDate($tenantId, $date);
        if (!$year) {
            throw new ValidationException('error.no_year_for_date', ['date' => $date]);
        }
        return $year;
    }

    public static function createDraft(int $tenantId, array $input, bool $lenient = false): int
    {
        $data = self::normalize($tenantId, $input, $lenient);
        $year = self::yearFor($tenantId, $data['date']);
        FiscalYearService::assertWritable($year, $data['date']);
        return Db::transaction(function () use ($tenantId, $data, $year) {
            $id = Db::insert('bookkeeping_vouchers', [
                'tenant_id' => $tenantId,
                'fiscal_year_id' => $year['id'],
                'series' => $data['series'],
                'voucher_date' => $data['date'],
                'description' => $data['description'],
                'rep_participants' => $data['participants'] !== '' ? $data['participants'] : null,
                'rep_purpose' => $data['purpose'] !== '' ? $data['purpose'] : null,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
            self::writeRows($tenantId, $id, $data['rows']);
            Audit::log($tenantId, 'voucher', $id, 'draft_created', null, $data);
            return $id;
        });
    }

    /**
     * Autosave. Drafts are saved as-is. Posted vouchers are only saved when the result is
     * complete and balanced (otherwise nothing changes and the errors are returned).
     *
     * @return array{saved:bool, revision:int, errors:array}
     */
    public static function save(int $tenantId, int $id, array $input, ?int $expectedRevision = null): array
    {
        return Db::transaction(function () use ($tenantId, $id, $input, $expectedRevision) {
            $v = Db::one('SELECT * FROM bookkeeping_vouchers WHERE tenant_id = ? AND id = ? FOR UPDATE', [$tenantId, $id]);
            if (!$v) {
                throw new HttpException(404);
            }
            if ($expectedRevision !== null && $expectedRevision !== (int) $v['revision']) {
                throw new ValidationException('error.revision_conflict');
            }
            if ($v['reverses_voucher_id'] || $v['reversed_by_voucher_id']) {
                throw new ValidationException('error.reversal_locked');
            }
            $warnings = [];
            $data = self::normalize($tenantId, $input, $v['status'] === 'draft', $warnings);
            $oldYear = FiscalYearService::find($tenantId, (int) $v['fiscal_year_id']);
            FiscalYearService::assertWritable($oldYear, $v['voucher_date']);
            $year = self::yearFor($tenantId, $data['date']);
            FiscalYearService::assertWritable($year, $data['date']);

            if ($v['status'] === 'posted') {
                if ((int) $year['id'] !== (int) $v['fiscal_year_id']) {
                    throw new ValidationException('error.posted_change_year');
                }
                if ($data['series'] !== $v['series']) {
                    throw new ValidationException('error.posted_change_series');
                }
                $errors = self::postingErrors($data);
                if ($errors) {
                    return ['saved' => false, 'revision' => (int) $v['revision'], 'errors' => $errors];
                }
                $before = self::find($tenantId, $id);
                if (self::sameContent($before, $data)) {
                    return ['saved' => true, 'revision' => (int) $v['revision'], 'errors' => []];
                }
            }

            Db::update('bookkeeping_vouchers', [
                'fiscal_year_id' => $year['id'],
                'series' => $data['series'],
                'voucher_date' => $data['date'],
                'description' => $data['description'],
                'rep_participants' => $data['participants'] !== '' ? $data['participants'] : null,
                'rep_purpose' => $data['purpose'] !== '' ? $data['purpose'] : null,
                'updated_by' => Auth::id(),
                'revision' => (int) $v['revision'] + 1,
            ], ['id' => $id, 'tenant_id' => $tenantId]);
            self::writeRows($tenantId, $id, $data['rows']);
            if ($v['status'] === 'posted') {
                Audit::log($tenantId, 'voucher', $id, 'posted_changed', self::snapshot($before), $data);
            }
            return ['saved' => true, 'revision' => (int) $v['revision'] + 1, 'errors' => $v['status'] === 'draft' ? self::postingErrors($data) : [], 'warnings' => $warnings];
        });
    }

    /** Post a draft: validate, assign the next gapless number in its series and year. */
    public static function post(int $tenantId, int $id): array
    {
        return Db::transaction(function () use ($tenantId, $id) {
            $v = self::find($tenantId, $id);
            if (!$v) {
                throw new HttpException(404);
            }
            if ($v['status'] !== 'draft') {
                throw new ValidationException('error.already_posted');
            }
            // Lock the fiscal year row so numbering is serialized.
            $year = Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE id = ? AND tenant_id = ? FOR UPDATE', [$v['fiscal_year_id'], $tenantId]);
            FiscalYearService::assertWritable($year, $v['voucher_date']);
            $data = self::snapshot($v);
            $errors = self::postingErrors($data);
            if ($errors) {
                throw new ValidationException($errors[0]);
            }
            $number = self::nextNumber($tenantId, (int) $year['id'], $v['series']);
            Db::update('bookkeeping_vouchers', [
                'status' => 'posted',
                'number' => $number,
                'posted_by' => Auth::id(),
                'posted_at' => gmdate('Y-m-d H:i:s'),
                'revision' => (int) $v['revision'] + 1,
            ], ['id' => $id, 'tenant_id' => $tenantId]);
            // Remove empty helper rows on posting.
            Db::run('DELETE FROM bookkeeping_voucher_rows WHERE voucher_id = ? AND debit_ore = 0 AND credit_ore = 0', [$id]);
            Audit::log($tenantId, 'voucher', $id, 'posted', null, $data + ['number' => $v['series'] . $number]);
            return self::find($tenantId, $id);
        });
    }

    private static function nextNumber(int $tenantId, int $yearId, string $series): int
    {
        return (int) Db::value('SELECT COALESCE(MAX(number), 0) + 1 FROM bookkeeping_vouchers WHERE tenant_id = ? AND fiscal_year_id = ? AND series = ?', [$tenantId, $yearId, $series]);
    }

    /** Create and post a voucher in one step (used by VAT settlement, reversals and imports). */
    public static function createPosted(int $tenantId, array $input, string $source = 'manual', ?int $forceNumber = null): int
    {
        $data = self::normalize($tenantId, $input);
        $errors = self::postingErrors($data);
        if ($errors) {
            throw new ValidationException($errors[0]);
        }
        return Db::transaction(function () use ($tenantId, $data, $source, $forceNumber) {
            $year = self::yearFor($tenantId, $data['date']);
            $year = Db::one('SELECT * FROM bookkeeping_fiscal_years WHERE id = ? FOR UPDATE', [$year['id']]);
            FiscalYearService::assertWritable($year, $data['date']);
            $number = $forceNumber ?? self::nextNumber($tenantId, (int) $year['id'], $data['series']);
            $id = Db::insert('bookkeeping_vouchers', [
                'tenant_id' => $tenantId,
                'fiscal_year_id' => $year['id'],
                'series' => $data['series'],
                'number' => $number,
                'voucher_date' => $data['date'],
                'description' => $data['description'],
                'rep_participants' => $data['participants'] !== '' ? $data['participants'] : null,
                'rep_purpose' => $data['purpose'] !== '' ? $data['purpose'] : null,
                'status' => 'posted',
                'source' => $source,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
                'posted_by' => Auth::id(),
                'posted_at' => gmdate('Y-m-d H:i:s'),
            ]);
            self::writeRows($tenantId, $id, $data['rows']);
            Audit::log($tenantId, 'voucher', $id, 'posted', null, $data + ['number' => $data['series'] . $number, 'source' => $source]);
            return $id;
        });
    }

    /** Correct a posted voucher by creating a reversing voucher (works in any open period). */
    public static function reverse(int $tenantId, int $id, string $date): int
    {
        $v = self::find($tenantId, $id);
        if (!$v || $v['status'] !== 'posted') {
            throw new ValidationException('error.reverse_only_posted');
        }
        if ($v['reversed_by_voucher_id']) {
            throw new ValidationException('error.already_reversed');
        }
        $rows = array_map(fn ($r) => [
            'account' => (string) $r['account_number'],
            'description' => $r['description'],
            'debit' => Money::toDecimal((int) $r['credit_ore']),
            'credit' => Money::toDecimal((int) $r['debit_ore']),
        ], $v['rows']);
        return Db::transaction(function () use ($tenantId, $v, $rows, $date) {
            $newId = self::createPosted($tenantId, [
                'date' => $date,
                'series' => $v['series'],
                'description' => mb_substr('Rättelse av ' . self::label($v) . ': ' . $v['description'], 0, 255),
                'rows' => $rows,
            ], 'reversal');
            Db::update('bookkeeping_vouchers', ['reverses_voucher_id' => $v['id']], ['id' => $newId]);
            Db::update('bookkeeping_vouchers', ['reversed_by_voucher_id' => $newId], ['id' => $v['id'], 'tenant_id' => $tenantId]);
            Audit::log($tenantId, 'voucher', (int) $v['id'], 'reversed', null, ['by' => $newId]);
            return $newId;
        });
    }

    /** Only drafts can be deleted; posted vouchers must stay to keep numbering gapless. */
    public static function deleteDraft(int $tenantId, int $id): void
    {
        $v = self::find($tenantId, $id);
        if (!$v) {
            throw new HttpException(404);
        }
        if ($v['status'] !== 'draft') {
            throw new ValidationException('error.delete_posted');
        }
        Db::transaction(function () use ($tenantId, $id, $v) {
            foreach (Db::all('SELECT storage_path FROM bookkeeping_attachments WHERE voucher_id = ?', [$id]) as $a) {
                AttachmentService::deleteFile($a['storage_path']);
            }
            Db::run('DELETE FROM bookkeeping_vouchers WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
            Audit::log($tenantId, 'voucher', $id, 'draft_deleted', self::snapshot($v), null);
        });
    }

    private static function writeRows(int $tenantId, int $voucherId, array $rows): void
    {
        Db::run('DELETE FROM bookkeeping_voucher_rows WHERE voucher_id = ?', [$voucherId]);
        foreach ($rows as $i => $r) {
            Db::insert('bookkeeping_voucher_rows', [
                'voucher_id' => $voucherId,
                'tenant_id' => $tenantId,
                'row_no' => $i + 1,
                'account_number' => $r['account_number'],
                'description' => $r['description'],
                'debit_ore' => $r['debit_ore'],
                'credit_ore' => $r['credit_ore'],
            ]);
        }
    }

    public static function snapshot(array $v): array
    {
        return [
            'date' => $v['voucher_date'],
            'series' => $v['series'],
            'description' => $v['description'],
            'rows' => array_map(fn ($r) => [
                'account_number' => $r['account_number'] === null ? null : (int) $r['account_number'],
                'description' => $r['description'],
                'debit_ore' => (int) $r['debit_ore'],
                'credit_ore' => (int) $r['credit_ore'],
            ], $v['rows']),
            'participants' => (string) ($v['rep_participants'] ?? ''),
            'purpose' => (string) ($v['rep_purpose'] ?? ''),
        ];
    }

    private static function sameContent(array $v, array $data): bool
    {
        return self::snapshot($v) == $data;
    }

    /**
     * Possible duplicates of a receipt: other vouchers with the same attachment file (sha256),
     * or with about the same total (within 2 %, e.g. another exchange rate) dated within 3 days. Returns [{id, label, date, description, reason}].
     */
    public static function possibleDuplicates(int $tenantId, int $excludeVoucherId, ?string $sha256 = null, ?string $date = null, ?int $totalOre = null): array
    {
        $out = [];
        $label = fn (array $v) => $v['status'] === 'posted' ? $v['series'] . $v['number'] : \App\Core\I18n::get('vouchers.status_draft');
        if ($sha256) {
            foreach (Db::all(
                'SELECT DISTINCT v.id, v.series, v.number, v.status, v.voucher_date, v.description FROM bookkeeping_attachments a
                 JOIN bookkeeping_vouchers v ON v.id = a.voucher_id
                 WHERE a.tenant_id = ? AND a.sha256 = ? AND v.id <> ? ORDER BY v.id',
                [$tenantId, $sha256, $excludeVoucherId]
            ) as $v) {
                $out[(int) $v['id']] = ['id' => (int) $v['id'], 'label' => $label($v), 'date' => $v['voucher_date'], 'description' => (string) $v['description'], 'reason' => 'same_file'];
            }
        }
        if ($date && $totalOre) {
            foreach (Db::all(
                'SELECT v.id, v.series, v.number, v.status, v.voucher_date, v.description, SUM(r.debit_ore) AS total
                 FROM bookkeeping_vouchers v JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id
                 WHERE v.tenant_id = ? AND v.id <> ? AND v.voucher_date BETWEEN DATE_SUB(?, INTERVAL 3 DAY) AND DATE_ADD(?, INTERVAL 3 DAY)
                 GROUP BY v.id HAVING ABS(total - ?) <= GREATEST(100, ? * 0.02) ORDER BY v.voucher_date',
                [$tenantId, $excludeVoucherId, $date, $date, $totalOre, $totalOre]
            ) as $v) {
                $out[(int) $v['id']] ??= ['id' => (int) $v['id'], 'label' => $label($v), 'date' => $v['voucher_date'], 'description' => (string) $v['description'], 'reason' => 'same_amount'];
            }
        }
        return array_values($out);
    }

    /** List vouchers for a year with totals. */
    public static function list(int $tenantId, int $yearId, array $filter = []): array
    {
        $sql = 'SELECT v.*, COALESCE(SUM(r.debit_ore),0) AS total_debit, COALESCE(SUM(r.credit_ore),0) AS total_credit,
                       (SELECT COUNT(*) FROM bookkeeping_attachments a WHERE a.voucher_id = v.id) AS attachments
                FROM bookkeeping_vouchers v LEFT JOIN bookkeeping_voucher_rows r ON r.voucher_id = v.id
                WHERE v.tenant_id = ? AND v.fiscal_year_id = ?';
        $p = [$tenantId, $yearId];
        if (!empty($filter['status'])) {
            $sql .= ' AND v.status = ?';
            $p[] = $filter['status'];
        }
        if (!empty($filter['q'])) {
            $sql .= ' AND (v.description LIKE ? OR CONCAT(v.series, v.number) = ? OR EXISTS (SELECT 1 FROM bookkeeping_voucher_rows r2 WHERE r2.voucher_id = v.id AND r2.account_number = ?))';
            $p[] = '%' . $filter['q'] . '%';
            $p[] = strtoupper($filter['q']);
            $p[] = ctype_digit($filter['q']) ? (int) $filter['q'] : -1;
        }
        // Drafts (no number yet) always come first; then the chosen sort. Default: verifikat number, ascending.
        $dir = ($filter['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
        $order = match ($filter['sort'] ?? 'number') {
            'description' => "v.description $dir, v.series, v.number $dir",
            'date' => "v.voucher_date $dir, v.series, v.number $dir",
            'amount' => "total_debit $dir, v.series, v.number $dir",
            default => "v.series $dir, v.number $dir",
        };
        $sql .= " GROUP BY v.id ORDER BY v.status = 'draft' DESC, $order, v.id $dir";
        return Db::all($sql, $p);
    }

    public static function history(int $tenantId, int $id): array
    {
        return Db::all(
            'SELECT l.*, u.name AS user_name FROM bookkeeping_audit_log l LEFT JOIN bookkeeping_users u ON u.id = l.user_id
             WHERE l.tenant_id = ? AND l.entity = \'voucher\' AND l.entity_id = ? ORDER BY l.id DESC',
            [$tenantId, $id]
        );
    }
}
