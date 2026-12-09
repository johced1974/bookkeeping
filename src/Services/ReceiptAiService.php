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
 * Reads a receipt or invoice (image or PDF) with Claude and suggests a balanced voucher
 * (date, description, rows with accounts from the company's chart and the VAT split).
 * The suggestion is only filled into the draft; the user always reviews before posting.
 */
final class ReceiptAiService
{
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public static function enabled(): bool
    {
        return trim((string) App::config('anthropic_api_key', '')) !== '';
    }

    /** @return array{date: string, description: string, rows: list<array{account: string, description: string, debit: string, credit: string}>, notes: string, supplier: string} */
    public static function suggest(int $tenantId, int $attachmentId): array
    {
        if (!self::enabled()) {
            throw new ValidationException('ai.not_configured');
        }
        $att = AttachmentService::find($tenantId, $attachmentId);
        if (!$att || !is_file(AttachmentService::path($att))) {
            throw new ValidationException('error.not_found');
        }
        $mime = (string) $att['mime_type'];
        $data = base64_encode((string) file_get_contents(AttachmentService::path($att)));
        if (in_array($mime, self::IMAGE_TYPES, true)) {
            $fileBlock = ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => $data]];
        } elseif ($mime === 'application/pdf') {
            $fileBlock = ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $data]];
        } else {
            throw new ValidationException('ai.unsupported_file');
        }

        $company = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $accounts = array_map(
            fn ($a) => $a['number'] . ' ' . $a['name_sv'] . ($a['vat_box'] ? ' [momsruta ' . $a['vat_box'] . ']' : ''),
            AccountService::all($tenantId, true)
        );

        $system = "You are an experienced Swedish bookkeeper (redovisningskonsult). You read one receipt or invoice and propose "
            . "a single verifikat for the company described below, following BAS and Swedish VAT rules.\n\n"
            . "Rules:\n"
            . "- Use ONLY account numbers from the company's chart of accounts listed below.\n"
            . "- The rows must balance: total debit equals total credit. Amounts in SEK with two decimals as plain numbers (e.g. 1234.50).\n"
            . "- Split VAT: book input VAT (ingående moms) on 2640/2641 when the company is VAT registered and the VAT is deductible; "
            . "otherwise include the VAT in the cost. Representation and private costs follow Swedish deduction rules.\n"
            . "- For a purchase paid by card or bank, credit 1930 unless the document shows another payment method "
            . "(e.g. 2440 for an unpaid supplier invoice when the company uses the invoice method, 1910 for cash).\n"
            . "- For a sales invoice issued by the company, debit 1510 (or 1930 if paid) and credit the matching sales and output VAT accounts.\n"
            . "- If the currency is not SEK, convert at a reasonable rate and say so in notes.\n"
            . "- date is the transaction or invoice date (YYYY-MM-DD). description is short, in Swedish: supplier + what was bought.\n"
            . "- Put anything uncertain (unreadable digits, guessed account, non-deductible parts) in notes, in Swedish, briefly. Empty string if nothing.\n"
            . "- If the file is not a receipt or invoice, return no rows and explain in notes.";
        $context = "Company: " . $company['name'] . ' (' . $company['legal_form'] . ")\n"
            . 'VAT registered: ' . ((int) $company['vat_registered'] ? 'yes' : 'no') . "\n"
            . 'Accounting method: ' . ($company['accounting_method'] === 'cash' ? 'kontantmetoden' : 'faktureringsmetoden') . "\n\n"
            . "Chart of accounts:\n" . implode("\n", $accounts);

        $schema = [
            'type' => 'object',
            'properties' => [
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'supplier' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'rows' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'account' => ['type' => 'integer'],
                            'debit' => ['type' => 'number'],
                            'credit' => ['type' => 'number'],
                            'text' => ['type' => 'string'],
                        ],
                        'required' => ['account', 'debit', 'credit', 'text'],
                        'additionalProperties' => false,
                    ],
                ],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['date', 'supplier', 'description', 'rows', 'notes'],
            'additionalProperties' => false,
        ];

        @set_time_limit(180);
        $client = new Client(
            apiKey: (string) App::config('anthropic_api_key'),
            requestOptions: ['transporter' => new GuzzleClient(['timeout' => 150.0]), 'maxRetries' => 1],
        );
        try {
            $msg = $client->beta->messages->create(
                model: (string) App::config('ai_model', 'claude-opus-5-5'),
                maxTokens: 16000,
                system: [
                    ['type' => 'text', 'text' => $system],
                    ['type' => 'text', 'text' => $context, 'cacheControl' => ['type' => 'ephemeral']],
                ],
                messages: [[
                    'role' => 'user',
                    'content' => [$fileBlock, ['type' => 'text', 'text' => 'Propose the verifikat for this document.']],
                ]],
                outputConfig: [
                    'effort' => 'medium',
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIStatusException $e) {
            throw new ValidationException('ai.api_error', ['error' => $e->getMessage()]);
        } catch (APIConnectionException $e) {
            throw new ValidationException('ai.timeout');
        }

        if ($msg->stopReason === 'refusal') {
            throw new ValidationException('ai.refused');
        }
        $json = null;
        foreach ($msg->content as $block) {
            if ($block->type === 'text') {
                $json = json_decode($block->text, true);
                break;
            }
        }
        if (!is_array($json)) {
            throw new ValidationException('ai.unreadable');
        }

        $known = AccountService::map($tenantId);
        $rows = [];
        foreach ((array) ($json['rows'] ?? []) as $r) {
            $debit = round((float) ($r['debit'] ?? 0), 2);
            $credit = round((float) ($r['credit'] ?? 0), 2);
            if ($debit == 0.0 && $credit == 0.0) {
                continue;
            }
            $rows[] = [
                'account' => (string) (int) ($r['account'] ?? 0),
                'description' => mb_substr(trim((string) ($r['text'] ?? '')), 0, 255),
                'debit' => $debit != 0.0 ? number_format($debit, 2, ',', '') : '',
                'credit' => $credit != 0.0 ? number_format($credit, 2, ',', '') : '',
            ];
        }
        $notes = trim((string) ($json['notes'] ?? ''));
        $unknown = array_values(array_filter(array_unique(array_column($rows, 'account')), fn ($n) => !isset($known[(int) $n])));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($json['date'] ?? '')) ? (string) $json['date'] : '';

        Audit::log($tenantId, 'voucher', (int) $att['voucher_id'], 'ai_suggested', null, [
            'attachment_id' => $attachmentId, 'model' => (string) $msg->model, 'rows' => count($rows),
            'input_tokens' => $msg->usage->inputTokens ?? null, 'output_tokens' => $msg->usage->outputTokens ?? null,
        ]);

        return [
            'date' => $date,
            'supplier' => mb_substr(trim((string) ($json['supplier'] ?? '')), 0, 191),
            'description' => mb_substr(trim((string) ($json['description'] ?? '')), 0, 255),
            'rows' => $rows,
            'notes' => $notes,
            'unknown_accounts' => $unknown,
        ];
    }
}
