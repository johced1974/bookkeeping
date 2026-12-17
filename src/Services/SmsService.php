<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Outgoing SMS through Cellsynt (the same provider the spider CRM uses). config.php:
 *   'sms' => [
 *     'username' => '...', 'password' => '...',
 *     'originator' => 'Cass',   // alphanumeric sender, max 11 characters (no replies possible)
 *     'transport' => 'cellsynt', // or 'log' to write to storage/logs/sms.log instead of sending (testing)
 *   ]
 * Not configured = SMS is off and the settings page says so.
 */
final class SmsService
{
    public static function enabled(): bool
    {
        $c = (array) App::config('sms', []);
        return ($c['transport'] ?? 'cellsynt') === 'log' || (($c['username'] ?? '') !== '' && ($c['password'] ?? '') !== '');
    }

    /** Swedish mobile numbers in any common form -> 0046XXXXXXXXX. Empty string if it is not a usable number. */
    public static function normalize(string $phone): string
    {
        $p = trim($phone);
        $digits = preg_replace('/\D/', '', $p);
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($p, '+')) {
            $digits = '00' . $digits;
        } elseif (str_starts_with($digits, '0') && !str_starts_with($digits, '00')) {
            $digits = '0046' . substr($digits, 1);
        } elseif (str_starts_with($digits, '46')) {
            $digits = '00' . $digits;
        }
        return strlen($digits) >= 11 && strlen($digits) <= 17 ? $digits : '';
    }

    /** Sends one SMS. Returns '' on success, otherwise the error text. Never throws. */
    public static function send(string $phone, string $text, ?callable $http = null): string
    {
        $to = self::normalize($phone);
        if ($to === '') {
            return 'invalid phone number';
        }
        if (!self::enabled()) {
            return 'sms not configured';
        }
        $c = (array) App::config('sms', []);
        if (($c['transport'] ?? 'cellsynt') === 'log') {
            $dir = rtrim((string) App::config('storage_path', ''), '/') . '/logs';
            @mkdir($dir, 0775, true);
            file_put_contents("$dir/sms.log", date('c') . " $to " . str_replace("\n", ' / ', $text) . "\n", FILE_APPEND);
            return '';
        }
        $originator = (string) ($c['originator'] ?? 'Cass');
        $params = [
            'username' => $c['username'], 'password' => $c['password'], 'destination' => $to,
            'type' => 'text', 'charset' => 'UTF-8', 'allowconcat' => 6, 'text' => $text,
            'originatortype' => ctype_digit($originator) ? 'numeric' : 'alpha', 'originator' => $originator,
        ];
        $url = 'https://se-1.cellsynt.net/sms.php?' . http_build_query($params);
        try {
            $body = $http ? (string) $http($url) : self::get($url);
        } catch (\Throwable $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }
        return str_starts_with(trim($body), 'OK') ? '' : mb_substr(trim($body) ?: 'no answer from Cellsynt', 0, 200);
    }

    private static function get(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException($err ?: 'curl failed');
        }
        return (string) $body;
    }
}
