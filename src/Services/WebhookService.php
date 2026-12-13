<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;
use App\Core\ValidationException;

/**
 * Tells the external system that created an invoice when it is settled:
 *   invoice.paid      paid in full with money
 *   invoice.credited  settled by a credit invoice, nothing was received
 *   invoice.reopened  a payment was removed again and the invoice is open
 *
 * queue() writes to an outbox in the same transaction as the payment. deliverPending() runs after the response
 * has been sent and retries with growing intervals, so a receiver that is down never blocks or loses a payment.
 * The URL belongs to the API key. The body is signed: X-Bookkeeping-Signature = HMAC-SHA256(body, sha256(API key)).
 */
final class WebhookService
{
    /** Minutes until the next attempt after attempt 1, 2, 3 … After the last one the event is given up. */
    private const RETRY_MINUTES = [1, 5, 30, 120, 720, 1440, 1440];

    public static function validateUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_USER) !== null || !($scheme === 'https' || ($scheme === 'http' && App::isDev()))) {
            throw new ValidationException('api.webhook_invalid');
        }
        return $url;
    }

    public static function queue(int $tenantId, array $inv, string $event): void
    {
        if (empty($inv['external_id']) || !self::keyFor($tenantId, $inv)) {
            return;
        }
        Db::run('INSERT INTO bookkeeping_webhook_events (tenant_id, invoice_id, event, next_attempt_at) VALUES (?, ?, ?, UTC_TIMESTAMP())', [$tenantId, $inv['id'], $event]);
    }

    /** The key that created the invoice, or when it has been replaced, the company's newest invoicing key with a webhook. */
    private static function keyFor(int $tenantId, array $inv): ?array
    {
        return Db::one(
            "SELECT * FROM bookkeeping_api_keys WHERE tenant_id = ? AND revoked_at IS NULL AND allow_invoices = 1 AND webhook_url <> ''
             ORDER BY id = ? DESC, id DESC LIMIT 1",
            [$tenantId, (int) ($inv['api_key_id'] ?? 0)]
        );
    }

    /** Deliver due events. $post(url, body, headers): int HTTP status, 0 on failure; replaceable in tests. */
    public static function deliverPending(int $limit = 5, ?callable $post = null): int
    {
        $sent = 0;
        foreach (Db::all('SELECT * FROM bookkeeping_webhook_events WHERE next_attempt_at <= UTC_TIMESTAMP() ORDER BY id LIMIT ' . $limit) as $e) {
            $attempt = (int) $e['attempts'] + 1;
            $retry = self::RETRY_MINUTES[$attempt - 1] ?? null;
            // Claim it: the retry time is set before sending, and only one request gets to do it.
            $claimed = Db::run(
                'UPDATE bookkeeping_webhook_events SET attempts = ?, next_attempt_at = ' . ($retry ? "DATE_ADD(UTC_TIMESTAMP(), INTERVAL $retry MINUTE)" : 'NULL') . ' WHERE id = ? AND attempts = ?',
                [$attempt, $e['id'], $e['attempts']]
            )->rowCount();
            if ($claimed !== 1) {
                continue;
            }
            $inv = InvoiceService::find((int) $e['tenant_id'], (int) $e['invoice_id']);
            $key = $inv ? self::keyFor((int) $e['tenant_id'], $inv) : null;
            if (!$key) {
                Db::update('bookkeeping_webhook_events', ['last_result' => 'no webhook', 'next_attempt_at' => null], ['id' => $e['id']]);
                continue;
            }
            $body = (string) json_encode(['id' => (int) $e['id'], 'event' => $e['event'], 'invoice' => InvoiceApiService::out($inv)], JSON_UNESCAPED_UNICODE);
            $code = ($post ?? self::post(...))($key['webhook_url'], $body, [
                'Content-Type: application/json',
                'User-Agent: Bookkeeping-Webhook',
                'X-Bookkeeping-Signature: ' . hash_hmac('sha256', $body, $key['key_hash']),
            ]);
            if ($code >= 200 && $code < 300) {
                Db::run('UPDATE bookkeeping_webhook_events SET delivered_at = UTC_TIMESTAMP(), next_attempt_at = NULL, last_result = ? WHERE id = ?', ["HTTP $code", $e['id']]);
                $sent++;
            } else {
                Db::update('bookkeeping_webhook_events', ['last_result' => $code ? "HTTP $code" : 'no answer'], ['id' => $e['id']]);
            }
        }
        return $sent;
    }

    private static function post(string $url, string $body, array $headers): int
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        // The address is typed in by a company owner: never let it reach the server's own network.
        if (!App::isDev() && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 0;
        }
        $port = parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'https') ? 443 : 80);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => ["$host:$port:$ip"], // the address that was checked above
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
        ]);
        curl_exec($ch);
        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }
}
