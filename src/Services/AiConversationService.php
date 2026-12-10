<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * Saved AI assistant conversations. Always scoped to (company, user): a user only ever sees
 * their own conversations in the company that is open.
 */
final class AiConversationService
{
    private const MAX_MESSAGES = 200;

    public static function list(int $tenantId, int $userId, int $limit = 50): array
    {
        return array_map(fn ($r) => ['id' => (int) $r['id'], 'title' => $r['title'], 'messages' => (int) $r['message_count'], 'updated_at' => $r['updated_at']],
            Db::all('SELECT id, title, message_count, updated_at FROM bookkeeping_ai_conversations WHERE tenant_id = ? AND user_id = ? ORDER BY updated_at DESC, id DESC LIMIT ' . max(1, min(200, $limit)), [$tenantId, $userId]));
    }

    public static function find(int $tenantId, int $userId, int $id): ?array
    {
        $r = Db::one('SELECT * FROM bookkeeping_ai_conversations WHERE id = ? AND tenant_id = ? AND user_id = ?', [$id, $tenantId, $userId]);
        if (!$r) {
            return null;
        }
        return ['id' => (int) $r['id'], 'title' => $r['title'], 'updated_at' => $r['updated_at'], 'messages' => json_decode($r['messages_json'], true) ?: []];
    }

    /** Append one exchange (user question + assistant reply with its proposals). Creates the conversation when $id is null. */
    public static function append(int $tenantId, int $userId, ?int $id, string $question, string $reply, array $proposals, array $seed = []): int
    {
        $now = date('Y-m-d H:i:s');
        $conv = $id ? self::find($tenantId, $userId, $id) : null;
        // $seed: earlier turns from the browser for a chat started before conversations were saved.
        $messages = $conv['messages'] ?? self::cleanSeed($seed);
        $messages[] = ['role' => 'user', 'text' => $question];
        $messages[] = ['role' => 'assistant', 'text' => $reply, 'drafts' => array_values($proposals)];
        $messages = array_slice($messages, -self::MAX_MESSAGES);
        $json = json_encode($messages, JSON_UNESCAPED_UNICODE);
        if ($conv) {
            Db::update('bookkeeping_ai_conversations', ['messages_json' => $json, 'message_count' => count($messages), 'updated_at' => $now], ['id' => $conv['id']]);
            return $conv['id'];
        }
        $first = array_values(array_filter($messages, fn ($m) => $m['role'] === 'user'))[0]['text'] ?? $question;
        $title = trim(preg_replace('/\s+/u', ' ', $first));
        if (mb_strlen($title) > 120) {
            $title = rtrim(mb_substr($title, 0, 117)) . '…';
        }
        return Db::insert('bookkeeping_ai_conversations', ['tenant_id' => $tenantId, 'user_id' => $userId, 'title' => $title, 'messages_json' => $json,
            'message_count' => count($messages), 'created_at' => $now, 'updated_at' => $now]);
    }

    /** Keep only role, text and proposal cards from browser-supplied turns. */
    private static function cleanSeed(array $seed): array
    {
        $out = [];
        foreach (array_slice($seed, -self::MAX_MESSAGES) as $m) {
            $m = (array) $m;
            $text = mb_substr(trim((string) ($m['text'] ?? '')), 0, 20000);
            if ($text === '') {
                continue;
            }
            $row = ['role' => ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user', 'text' => $text];
            if ($row['role'] === 'assistant' && !empty($m['drafts']) && is_array($m['drafts'])) {
                $row['drafts'] = array_slice(array_values($m['drafts']), 0, 3);
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Remember that the user applied a proposal card (so it shows as done when reopened). */
    public static function markApplied(int $tenantId, int $userId, int $id, int $message, int $proposal): void
    {
        $conv = self::find($tenantId, $userId, $id);
        if (!$conv || !isset($conv['messages'][$message]['drafts'][$proposal])) {
            return;
        }
        $conv['messages'][$message]['drafts'][$proposal]['applied'] = true;
        Db::update('bookkeeping_ai_conversations', ['messages_json' => json_encode($conv['messages'], JSON_UNESCAPED_UNICODE)], ['id' => $id]);
    }

    public static function delete(int $tenantId, int $userId, int $id): bool
    {
        return Db::run('DELETE FROM bookkeeping_ai_conversations WHERE id = ? AND tenant_id = ? AND user_id = ?', [$id, $tenantId, $userId])->rowCount() > 0;
    }

    /**
     * The stored turns as plain text for the model, with proposal cards summarised
     * (and whether the user applied them).
     */
    public static function historyForModel(array $messages): array
    {
        return array_map(function ($m) {
            $text = (string) ($m['text'] ?? '');
            foreach ((array) ($m['drafts'] ?? []) as $p) {
                $done = !empty($p['applied']) ? ' (APPLIED by the user)' : ' (card shown, not applied)';
                if (($p['kind'] ?? '') === 'opening') {
                    $text .= "\n[Proposed IB change for " . ($p['year'] ?? '') . $done . ': '
                        . implode(', ', array_map(fn ($r) => $r['account'] . ' ' . $r['current'] . ' -> ' . $r['new'], (array) ($p['changes'] ?? []))) . ']';
                } else {
                    $text .= "\n[Proposed verifikat" . $done . ': ' . ($p['date'] ?? '') . ' ' . ($p['description'] ?? '') . '; '
                        . implode(', ', array_map(fn ($r) => $r['account'] . ' ' . (($r['debit'] ?? '') !== '' ? 'D ' . $r['debit'] : 'K ' . ($r['credit'] ?? '')), (array) ($p['rows'] ?? [])))
                        . (!empty($p['participants']) ? '; deltagare: ' . $p['participants'] : '') . (!empty($p['purpose']) ? '; syfte: ' . $p['purpose'] : '') . ']';
                }
            }
            return ['role' => $m['role'] ?? 'user', 'text' => $text];
        }, $messages);
    }
}
