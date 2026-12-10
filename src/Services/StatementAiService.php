<?php
declare(strict_types=1);

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Core\App;
use App\Core\Audit;
use App\Core\Db;
use App\Core\ValidationException;
use GuzzleHttp\Client as GuzzleClient;

/**
 * AI help for kontoutdrag (Claude):
 *  - extract(): read a statement the parser cannot (PDF, photo, odd spreadsheet) into lines.
 *  - suggestAccounts(): propose the counter account for lines that no rule or earlier booking covers.
 * Nothing is booked here; the user reviews every line.
 */
final class StatementAiService
{
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Read a statement file. Returns the same shape as StatementParser::parse(). */
    public static function extract(int $tenantId, string $raw, string $mime, string $filename): array
    {
        self::requireEnabled();
        $data = base64_encode($raw);
        if (in_array($mime, self::IMAGE_TYPES, true)) {
            $block = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => $data]];
        } elseif ($mime === 'application/pdf') {
            $block = ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $data]];
        } elseif (mb_check_encoding($raw, 'UTF-8') || str_starts_with($mime, 'text/')) {
            $text = mb_check_encoding($raw, 'UTF-8') ? $raw : (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
            $block = ['type' => 'text', 'text' => "The statement file \"" . $filename . "\":\n\n" . mb_substr($text, 0, 200000)];
        } else {
            throw new ValidationException('stmt.unreadable');
        }
        $system = "You read Swedish account statements and list their transactions exactly as printed. The document is either a bank "
            . "statement (kontoutdrag) or a statement of the company's tax account at Skatteverket (skattekonto).\n"
            . "Rules:\n"
            . "- kind: 'tax' for a Skatteverket skattekonto statement, otherwise 'bank'.\n"
            . "- One line per booked transaction. Skip 'Ingående saldo'/'Utgående saldo' rows; put those values in opening_balance and closing_balance.\n"
            . "- amount is signed from the account holder's view: money into the account (insättning, inbetalning to the skattekonto, "
            . "intäktsränta, refund) is positive; money out (uttag, card purchase, debiterad skatt, avgift, moms to pay) is negative. "
            . "Plain numbers with two decimals, e.g. -1234.50.\n"
            . "- date: booking date YYYY-MM-DD. text: the transaction text as printed. counterparty and reference when shown, else empty.\n"
            . "- balance: the running balance after the line when printed, else null.\n"
            . "- account_ref: the account number or IBAN shown on the statement, else empty.\n"
            . "- holder_name and holder_orgnr: the account holder (company or person) and its organisationsnummer/personnummer as printed, else empty.\n"
            . "- Never invent lines. If a digit is unreadable, give your best reading and mention it in notes.";
        $schema = [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['bank', 'tax']],
                'account_ref' => ['type' => 'string'],
                'holder_name' => ['type' => 'string'],
                'holder_orgnr' => ['type' => 'string'],
                'opening_balance' => ['type' => ['number', 'null']],
                'closing_balance' => ['type' => ['number', 'null']],
                'lines' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => ['type' => 'string'],
                        'amount' => ['type' => 'number'],
                        'text' => ['type' => 'string'],
                        'counterparty' => ['type' => 'string'],
                        'reference' => ['type' => 'string'],
                        'balance' => ['type' => ['number', 'null']],
                    ],
                    'required' => ['date', 'amount', 'text', 'counterparty', 'reference', 'balance'],
                    'additionalProperties' => false,
                ]],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['kind', 'account_ref', 'holder_name', 'holder_orgnr', 'opening_balance', 'closing_balance', 'lines', 'notes'],
            'additionalProperties' => false,
        ];
        $json = self::call($tenantId, $system, null, [$block, ['type' => 'text', 'text' => 'List the transactions of this statement.']], $schema);
        $ore = fn ($v) => $v === null || $v === '' ? null : (int) round((float) $v * 100);
        $lines = [];
        foreach ((array) ($json['lines'] ?? []) as $l) {
            $date = StatementParser::date((string) ($l['date'] ?? ''));
            $amt = $ore($l['amount'] ?? null);
            if (!$date || !$amt) {
                continue;
            }
            $lines[] = [
                'date' => $date, 'value_date' => null, 'amount' => $amt, 'balance' => $ore($l['balance'] ?? null),
                'text' => mb_substr(trim((string) ($l['text'] ?? '')), 0, 255),
                'counterparty' => mb_substr(trim((string) ($l['counterparty'] ?? '')), 0, 191),
                'reference' => mb_substr(trim((string) ($l['reference'] ?? '')), 0, 100), 'ref' => '',
            ];
        }
        usort($lines, fn ($a, $b) => strcmp($a['date'], $b['date']));
        Audit::log($tenantId, 'statement', null, 'ai_read', null, ['file' => $filename, 'lines' => count($lines)]);
        return [
            'format' => 'ai', 'kind_hint' => ($json['kind'] ?? 'bank') === 'tax' ? 'tax' : 'bank',
            'account_ref' => mb_substr(trim((string) ($json['account_ref'] ?? '')), 0, 64),
            'holder_name' => mb_substr(trim((string) ($json['holder_name'] ?? '')), 0, 120),
            'holder_orgnr' => OrgNr::normalize((string) ($json['holder_orgnr'] ?? '')) ?? '',
            'opening' => $ore($json['opening_balance'] ?? null), 'closing' => $ore($json['closing_balance'] ?? null),
            'lines' => $lines, 'notes' => trim((string) ($json['notes'] ?? '')),
        ];
    }

    /**
     * Propose counter accounts. $lines: [id => line row]. Returns [id => ['account' => int, 'text' => string, 'note' => string]].
     */
    public static function suggestAccounts(int $tenantId, string $kind, int $account, array $lines, array $examples = []): array
    {
        self::requireEnabled();
        if (!$lines) {
            return [];
        }
        $company = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $accounts = array_map(fn ($a) => $a['number'] . ' ' . $a['name_sv'] . ($a['vat_rate'] !== null ? ' [moms ' . $a['vat_rate'] . '%]' : ''), AccountService::all($tenantId, true));
        $system = "You are an experienced Swedish bookkeeper. Each line below is a transaction on the company's "
            . ($kind === 'tax' ? 'skattekonto (account ' . $account . ')' : 'bank account (account ' . $account . ')')
            . ". For each line, choose the ONE counter account (motkonto) from the chart of accounts that the amount should be booked against. "
            . "Positive amounts are money in, negative money out. The system adds VAT rows itself for accounts marked [moms x%], so give "
            . "the cost or revenue account, never a 26xx VAT account, unless the line is a VAT payment or refund (then 2650). "
            . "Payments to or from Skatteverket go to 1630. Owner's private withdrawals/deposits: 2893 (AB) or 2013/2018 (EF). "
            . "Lines of the same kind (e.g. many Swish deposits, the same supplier) should get the same account unless their text shows otherwise. "
            . "Follow the company's earlier choices listed below when a line is similar. "
            . "text: a short Swedish voucher description. note: brief Swedish note when unsure, else empty.";
        $context = 'Company: ' . $company['name'] . ' (legal form ' . $company['legal_form'] . ")\n"
            . 'VAT registered: ' . ((int) $company['vat_registered'] ? 'yes' : 'no') . "\n\nChart of accounts:\n" . implode("\n", $accounts);
        $list = [];
        foreach ($lines as $id => $l) {
            $list[] = $id . ' | ' . $l['booking_date'] . ' | ' . number_format(((int) $l['amount_ore']) / 100, 2, '.', '') . ' | ' . $l['text']
                . ($l['counterparty'] !== '' ? ' | ' . $l['counterparty'] : '') . ($l['reference'] !== '' ? ' | ref ' . $l['reference'] : '');
        }
        $schema = [
            'type' => 'object',
            'properties' => ['lines' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer'], 'account' => ['type' => 'integer'], 'text' => ['type' => 'string'], 'note' => ['type' => 'string']],
                'required' => ['id', 'account', 'text', 'note'],
                'additionalProperties' => false,
            ]]],
            'required' => ['lines'],
            'additionalProperties' => false,
        ];
        $earlier = array_map(fn ($e) => number_format(((int) $e['amount_ore']) / 100, 2, '.', '') . ' | ' . trim($e['text'] . ' ' . $e['counterparty']) . ' -> ' . $e['account_number'], $examples);
        $json = self::call($tenantId, $system, $context, [['type' => 'text', 'text' =>
            ($earlier ? "The company's earlier choices (amount | text -> account):\n" . implode("\n", $earlier) . "\n\n" : '')
            . "Lines (id | date | amount | text | counterparty | reference):\n" . implode("\n", $list)]], $schema);
        $known = AccountService::map($tenantId);
        $out = [];
        foreach ((array) ($json['lines'] ?? []) as $r) {
            $id = (int) ($r['id'] ?? 0);
            $acc = (int) ($r['account'] ?? 0);
            if (isset($lines[$id]) && isset($known[$acc]) && $acc !== $account) {
                $out[$id] = ['account' => $acc, 'text' => mb_substr(trim((string) ($r['text'] ?? '')), 0, 255), 'note' => mb_substr(trim((string) ($r['note'] ?? '')), 0, 500)];
            }
        }
        Audit::log($tenantId, 'statement', null, 'ai_accounts', null, ['lines' => count($lines), 'proposed' => count($out)]);
        return $out;
    }

    private static function requireEnabled(): void
    {
        if (!ReceiptAiService::enabled()) {
            throw new ValidationException('ai.not_configured');
        }
    }

    private static function call(int $tenantId, string $system, ?string $context, array $content, array $schema): array
    {
        AiUsageService::assertWithinLimit($tenantId);
        @set_time_limit(300);
        $client = new Client(
            apiKey: (string) App::config('anthropic_api_key'),
            baseUrl: ((string) App::config('anthropic_base_url', '')) ?: null,
            requestOptions: ['transporter' => new GuzzleClient(['timeout' => 240.0]), 'maxRetries' => 1],
        );
        $sys = [['type' => 'text', 'text' => $system]];
        if ($context !== null) {
            $sys[] = ['type' => 'text', 'text' => $context, 'cacheControl' => ['type' => 'ephemeral']];
        }
        try {
            $msg = $client->beta->messages->create(
                model: (string) App::config('ai_model', 'claude-opus-5-5'),
                maxTokens: 32000,
                system: $sys,
                messages: [['role' => 'user', 'content' => $content]],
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
        foreach ($msg->content as $block) {
            if ($block->type === 'text') {
                $json = json_decode($block->text, true);
                if (is_array($json)) {
                    return $json;
                }
            }
        }
        throw new ValidationException('ai.unreadable');
    }
}
