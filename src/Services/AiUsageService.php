<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Db;
use App\Core\ValidationException;

/**
 * Monthly AI cost cap. Usage is counted per client (kund), so all of a client's companies share
 * one budget; a company without a client has its own. Limit: config ai_monthly_limit_usd (default 25, 0 = no limit).
 */
final class AiUsageService
{
    // USD per million tokens (Claude Opus 5.5): input, cache write, cache read, output.
    private const PRICE = ['in' => 4.0, 'cw' => 5.0, 'cr' => 0.20, 'out' => 20.0];

    public static function scope(int $tenantId): string
    {
        $clientId = Db::value('SELECT client_id FROM bookkeeping_tenants WHERE id = ?', [$tenantId]);
        return $clientId ? 'c' . (int) $clientId : 't' . $tenantId;
    }

    public static function limitUsd(): float
    {
        return (float) App::config('ai_monthly_limit_usd', 25);
    }

    /** This month's usage for the tenant's scope, with the cost in USD. */
    public static function current(int $tenantId): array
    {
        $u = Db::one('SELECT * FROM bookkeeping_ai_usage WHERE scope = ? AND month = ?', [self::scope($tenantId), date('Y-m')]) ?: [];
        $cost = ((int) ($u['input_tokens'] ?? 0) * self::PRICE['in'] + (int) ($u['cache_write_tokens'] ?? 0) * self::PRICE['cw']
            + (int) ($u['cache_read_tokens'] ?? 0) * self::PRICE['cr'] + (int) ($u['output_tokens'] ?? 0) * self::PRICE['out']) / 1e6;
        return ['requests' => (int) ($u['requests'] ?? 0), 'cost_usd' => round($cost, 4), 'limit_usd' => self::limitUsd()];
    }

    public static function assertWithinLimit(int $tenantId): void
    {
        $limit = self::limitUsd();
        if ($limit > 0 && self::current($tenantId)['cost_usd'] >= $limit) {
            throw new ValidationException('ai.limit_reached');
        }
    }

    /** Record one API call's usage (object from the SDK response, or null). */
    public static function record(int $tenantId, ?object $usage): void
    {
        $in = (int) ($usage->inputTokens ?? 0);
        $cw = (int) ($usage->cacheCreationInputTokens ?? 0);
        $cr = (int) ($usage->cacheReadInputTokens ?? 0);
        $out = (int) ($usage->outputTokens ?? 0);
        Db::run(
            'INSERT INTO bookkeeping_ai_usage (scope, month, requests, input_tokens, cache_write_tokens, cache_read_tokens, output_tokens)
             VALUES (?, ?, 1, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE requests = requests + 1, input_tokens = input_tokens + VALUES(input_tokens),
               cache_write_tokens = cache_write_tokens + VALUES(cache_write_tokens), cache_read_tokens = cache_read_tokens + VALUES(cache_read_tokens),
               output_tokens = output_tokens + VALUES(output_tokens)',
            [self::scope($tenantId), date('Y-m'), $in, $cw, $cr, $out]
        );
    }
}
