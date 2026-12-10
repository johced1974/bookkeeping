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
 * AI help in the voucher editor (Claude):
 *  - suggest(): read a receipt or invoice (image or PDF) and propose a balanced voucher.
 *  - instruct(): revise the voucher being edited from a plain-language instruction
 *    ("paid with my private AMEX card"), using the current rows and the attached receipts.
 * Suggestions are only filled into the editor; the user always reviews before posting.
 */
final class ReceiptAiService
{
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    private const MAX_ATTACHMENTS = 3;

    public static function enabled(): bool
    {
        return trim((string) App::config('anthropic_api_key', '')) !== '';
    }

    /** Read one attachment and propose a voucher. */
    public static function suggest(int $tenantId, int $attachmentId): array
    {
        self::requireEnabled();
        $att = AttachmentService::find($tenantId, $attachmentId);
        if (!$att) {
            throw new ValidationException('error.not_found');
        }
        $block = self::fileBlock($att);
        if (!$block) {
            throw new ValidationException('ai.unsupported_file');
        }
        $result = self::run($tenantId, [$block, ['type' => 'text', 'text' => 'Propose the verifikat for this document.']]);
        self::audit($tenantId, (int) $att['voucher_id'], 'ai_suggested', $result, ['attachment_id' => $attachmentId]);
        return $result['voucher'];
    }

    /**
     * Revise the voucher in the editor from an instruction.
     * $current: ['date' => ..., 'description' => ..., 'rows' => [['account','description','debit','credit'], ...]]
     */
    public static function instruct(int $tenantId, ?int $voucherId, array $current, string $instruction): array
    {
        self::requireEnabled();
        $instruction = trim($instruction);
        if ($instruction === '') {
            throw new ValidationException('ai.empty_instruction');
        }
        $content = [];
        if ($voucherId) {
            foreach (array_slice(AttachmentService::forVoucher($tenantId, $voucherId), 0, self::MAX_ATTACHMENTS) as $att) {
                if ($b = self::fileBlock($att)) {
                    $content[] = $b;
                }
            }
        }
        $rows = [];
        foreach ((array) ($current['rows'] ?? []) as $r) {
            $rows[] = sprintf('%s | %s | debit %s | credit %s', $r['account'] ?? '', $r['description'] ?? '', $r['debit'] ?? '', $r['credit'] ?? '');
        }
        $content[] = ['type' => 'text', 'text' =>
            "The verifikat currently in the editor:\n"
            . 'Date: ' . ($current['date'] ?? '') . "\n"
            . 'Description: ' . ($current['description'] ?? '') . "\n"
            . 'Representation participants: ' . ($current['participants'] ?? '') . "\n"
            . 'Representation purpose: ' . ($current['purpose'] ?? '') . "\n"
            . 'Document type in the editor: ' . (!empty($current['supplier_invoice']) ? 'supplier_invoice (unpaid bill)' : 'not marked as a supplier invoice') . "\n"
            . "Rows (account | text | debit | credit, Swedish number format):\n" . ($rows ? implode("\n", $rows) : '(no rows yet)') . "\n\n"
            . ($content ? "The attached document(s) above are the underlag for this verifikat.\n\n" : '')
            . "The user's instruction (follow it, and return the complete revised verifikat):\n" . mb_substr($instruction, 0, 2000)];
        $result = self::run($tenantId, $content);
        self::audit($tenantId, $voucherId, 'ai_instructed', $result, ['instruction' => mb_substr($instruction, 0, 500)]);
        return $result['voucher'];
    }

    private static function requireEnabled(): void
    {
        if (!self::enabled()) {
            throw new ValidationException('ai.not_configured');
        }
    }

    private static function fileBlock(array $att): ?array
    {
        if (!is_file(AttachmentService::path($att))) {
            return null;
        }
        $mime = (string) $att['mime_type'];
        $data = base64_encode((string) file_get_contents(AttachmentService::path($att)));
        if (in_array($mime, self::IMAGE_TYPES, true)) {
            return ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => $data]];
        }
        if ($mime === 'application/pdf') {
            return ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $data]];
        }
        return null;
    }

    /** Call Claude with the shared bookkeeping instructions and parse the proposed voucher. */
    private static function run(int $tenantId, array $userContent): array
    {
        $company = Db::one('SELECT * FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        $accounts = array_map(
            fn ($a) => $a['number'] . ' ' . $a['name_sv'] . ($a['vat_box'] ? ' [momsruta ' . $a['vat_box'] . ']' : ''),
            AccountService::all($tenantId, true)
        );

        $system = "You are an experienced Swedish bookkeeper (redovisningskonsult). You propose a single verifikat for the company "
            . "described below, following BAS and Swedish VAT rules. You either read a receipt or invoice, or revise the verifikat "
            . "in the editor according to the user's instruction.\n\n"
            . "Rules:\n"
            . "- Use ONLY account numbers from the company's chart of accounts listed below.\n"
            . "- The rows must balance: total debit equals total credit. Amounts in SEK with two decimals as plain numbers (e.g. 1234.50).\n"
            . "- Split VAT: book input VAT (ingående moms) on 2640/2641 when the company is VAT registered and the VAT is deductible; "
            . "otherwise include the VAT in the cost. Representation and private costs follow Swedish deduction rules.\n"
            . "- First decide document_type:\n"
            . "  * supplier_invoice: a bill (faktura) to the company that is still to be paid: it has payment details such as "
            . "förfallodatum/due date, betalningsvillkor (e.g. 30 dagar netto), OCR, bankgiro/plusgiro or IBAN to pay to, and is NOT marked as "
            . "already paid. Invoices from utilities, rent, accountants, telecom, consultants and wholesalers are usually this.\n"
            . "  * receipt: proof of a purchase that is already paid (kvitto, kassakvitto, kortköp, Swish, an online order or "
            . "invoice marked Betald/Paid/Betalt med kort, or 'Ingen betalning krävs').\n"
            . "  * sales_invoice: an invoice the company itself has issued to its customer. other: anything else.\n"
            . "  When in doubt between receipt and supplier_invoice, a document titled Faktura/Invoice with a due date and no paid marking is a supplier_invoice.\n"
            . "- supplier_invoice: ALWAYS credit 2440 Leverantörsskulder with the total to pay (whatever the accounting method: the app "
            . "books kontantmetoden companies on the payment day itself). date = the invoice date (fakturadatum). Fill the invoice object: "
            . "invoice_number, invoice_date, due_date (if only payment terms are given, invoice date + those days; empty if unknown), total "
            . "(amount to pay incl. VAT, in the invoice currency), vat (VAT amount), currency (ISO code), ocr (OCR/reference number to pay with, "
            . "digits only), bankgiro, plusgiro, supplier_orgnr. For a foreign currency, book the SEK amount if shown, else convert at a "
            . "reasonable rate and say so in notes.\n"
            . "- For every document type, also fill invoice_number (invoice/receipt/order number) and invoice_date when the document shows them; "
            . "the other invoice fields only when present.\n"
            . "- receipt (already paid): credit 1930 for the company's card or bank, 1910 for cash, unless the document or the user "
            . "says otherwise.\n"
            . "- When revising, the user may say what kind of document it is (e.g. 'detta är en lev. faktura', 'betald med kort'): "
            . "set document_type accordingly and rebook the payment side (2440 vs 1930/2893).\n"
            . "- Paid privately by the owner or an employee (utlägg, e.g. a private card): for a limited company (AB) credit a "
            . "short-term liability to that person (2893 or 2890) instead of 1930; for a sole trader (EF) credit 2018 Övriga egna insättningar.\n"
            . "- For a sales invoice issued by the company, debit 1510 (or 1930 if paid) and credit the matching sales and output VAT accounts.\n"
            . "- When revising, keep everything the instruction does not ask to change, and return the complete verifikat.\n"
            . "- date is the transaction or invoice date (YYYY-MM-DD). description is short, in Swedish: supplier + what was bought.\n"
            . "- notes: in Swedish, briefly say what you changed or anything uncertain (unreadable digits, guessed account, "
            . "non-deductible parts). Empty string if nothing.\n"
            . "- Representation (extern 6071/6072, intern/personal 7631/7632): put who took part (names and their companies) in participants "
            . "and the business purpose in purpose, when the document or the user's instruction says so. Keep earlier values unless asked to change them. "
            . "If they are unknown, leave them empty and say in notes that participants and purpose must be filled in for the deduction. "
            . "For other verifikat, participants and purpose are empty strings.\n"
            . "- If there is nothing to book, return no rows and explain in notes.";
        $context = "Company: " . $company['name'] . ' (legal form ' . $company['legal_form'] . ")\n"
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
                'document_type' => ['type' => 'string', 'enum' => ['receipt', 'supplier_invoice', 'sales_invoice', 'other']],
                'invoice' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_number' => ['type' => 'string'],
                        'invoice_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD or empty'],
                        'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD or empty'],
                        'total' => ['type' => 'number', 'description' => 'Amount to pay incl. VAT, 0 if unknown'],
                        'vat' => ['type' => 'number'],
                        'currency' => ['type' => 'string'],
                        'ocr' => ['type' => 'string'],
                        'bankgiro' => ['type' => 'string'],
                        'plusgiro' => ['type' => 'string'],
                        'supplier_orgnr' => ['type' => 'string'],
                    ],
                    'required' => ['invoice_number', 'invoice_date', 'due_date', 'total', 'vat', 'currency', 'ocr', 'bankgiro', 'plusgiro', 'supplier_orgnr'],
                    'additionalProperties' => false,
                ],
                'participants' => ['type' => 'string', 'description' => 'Representation: participants (names and companies), else empty'],
                'purpose' => ['type' => 'string', 'description' => 'Representation: purpose, else empty'],
            ],
            'required' => ['date', 'supplier', 'description', 'rows', 'notes', 'document_type', 'invoice', 'participants', 'purpose'],
            'additionalProperties' => false,
        ];

        AiUsageService::assertWithinLimit($tenantId);
        @set_time_limit(180);
        $client = new Client(
            apiKey: (string) App::config('anthropic_api_key'),
            baseUrl: ((string) App::config('anthropic_base_url', '')) ?: null,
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
                messages: [['role' => 'user', 'content' => $userContent]],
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

        AiUsageService::record($tenantId, $msg->usage ?? null);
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
        $unknown = array_values(array_filter(array_unique(array_column($rows, 'account')), fn ($n) => !isset($known[(int) $n])));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($json['date'] ?? '')) ? (string) $json['date'] : '';
        $docType = in_array($json['document_type'] ?? '', ['receipt', 'supplier_invoice', 'sales_invoice', 'other'], true) ? $json['document_type'] : 'receipt';
        $inv = (array) ($json['invoice'] ?? []);
        $ymd = fn ($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : '';
        // Kept for every document type: if the user later marks a receipt as a supplier invoice, the panel is filled from it.
        $invoice = [
            'supplier' => mb_substr(trim((string) ($json['supplier'] ?? '')), 0, 191),
            'number' => mb_substr(trim((string) ($inv['invoice_number'] ?? '')), 0, 64),
            'invoice_date' => $ymd($inv['invoice_date'] ?? '') ?: $date,
            'due_date' => $ymd($inv['due_date'] ?? ''),
            'total' => (float) ($inv['total'] ?? 0) > 0 ? number_format((float) $inv['total'], 2, ',', '') : '',
            'vat' => (float) ($inv['vat'] ?? 0) > 0 ? number_format((float) $inv['vat'], 2, ',', '') : '',
            'currency' => strtoupper(mb_substr(trim((string) ($inv['currency'] ?? '')), 0, 3)) ?: 'SEK',
            'ocr' => mb_substr(preg_replace('/\s+/', '', (string) ($inv['ocr'] ?? '')), 0, 64),
            'bankgiro' => mb_substr(trim((string) ($inv['bankgiro'] ?? '')), 0, 20),
            'plusgiro' => mb_substr(trim((string) ($inv['plusgiro'] ?? '')), 0, 20),
            'orgnr' => mb_substr(trim((string) ($inv['supplier_orgnr'] ?? '')), 0, 20),
        ];

        return [
            'voucher' => [
                'date' => $date,
                'supplier' => mb_substr(trim((string) ($json['supplier'] ?? '')), 0, 191),
                'description' => mb_substr(trim((string) ($json['description'] ?? '')), 0, 255),
                'rows' => $rows,
                'notes' => trim((string) ($json['notes'] ?? '')),
                'participants' => mb_substr(trim((string) ($json['participants'] ?? '')), 0, 2000),
                'purpose' => mb_substr(trim((string) ($json['purpose'] ?? '')), 0, 500),
                'unknown_accounts' => $unknown,
                'document_type' => $docType,
                'invoice' => $invoice,
            ],
            'model' => (string) $msg->model,
            'usage' => ['input_tokens' => $msg->usage->inputTokens ?? null, 'output_tokens' => $msg->usage->outputTokens ?? null],
        ];
    }

    private static function audit(int $tenantId, ?int $voucherId, string $action, array $result, array $extra): void
    {
        Audit::log($tenantId, 'voucher', $voucherId, $action, null, $extra + [
            'model' => $result['model'], 'rows' => count($result['voucher']['rows']),
        ] + $result['usage']);
    }
}
