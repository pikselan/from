<?php

declare(strict_types=1);

namespace From\Services;

use From\Core\Database;

/**
 * GrowthService — anotasi (penanda deploy/kampanye), goal, dan funnel konversi
 * sederhana yang dihitung dari raw_events milik instalasi ini.
 */
final class GrowthService
{
    public const CATEGORIES = ['note', 'deploy', 'campaign', 'incident'];
    public const MATCH_TYPES = ['path' => 'Path halaman', 'event' => 'Nama event kustom'];

    public static function annotations(int $siteId, int $limit = 30): array
    {
        return Database::fetchAll(
            'SELECT id, label, category, happened_on, created_at FROM annotations WHERE site_id = ? ORDER BY happened_on DESC, id DESC LIMIT ' . max(1, $limit),
            [$siteId]
        );
    }

    /** @return array{ok: bool, error?: string, id?: int} */
    public static function addAnnotation(int $siteId, int $userId, string $label, string $category, string $happenedOn): array
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 160) {
            return ['ok' => false, 'error' => 'Label anotasi wajib diisi (maks 160 karakter).'];
        }
        $category = in_array($category, self::CATEGORIES, true) ? $category : 'note';
        $happenedOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $happenedOn) === 1 ? $happenedOn : gmdate('Y-m-d');
        Database::execute(
            'INSERT INTO annotations (site_id, user_id, label, category, happened_on, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$siteId, $userId, $label, $category, $happenedOn, Database::nowUtc()]
        );
        $id = (int) Database::fetchValue('SELECT MAX(id) FROM annotations WHERE site_id = ?', [$siteId]);
        AuditLogger::log($userId, 'growth.annotation_created', ['site_id' => $siteId, 'label' => $label, 'category' => $category]);
        return ['ok' => true, 'id' => $id];
    }

    public static function deleteAnnotation(int $siteId, int $id, int $userId): bool
    {
        $deleted = Database::execute('DELETE FROM annotations WHERE id = ? AND site_id = ?', [$id, $siteId]);
        if ($deleted > 0) {
            AuditLogger::log($userId, 'growth.annotation_deleted', ['site_id' => $siteId, 'annotation_id' => $id]);
        }
        return $deleted > 0;
    }

    public static function goals(int $siteId): array
    {
        return Database::fetchAll(
            'SELECT id, name, match_type, match_value, is_active, created_at FROM goals WHERE site_id = ? ORDER BY id DESC LIMIT 20',
            [$siteId]
        );
    }

    /** @return array{ok: bool, error?: string} */
    public static function addGoal(int $siteId, int $userId, string $name, string $matchType, string $matchValue): array
    {
        $name = trim($name);
        $matchValue = trim($matchValue);
        if ($name === '' || $matchValue === '') {
            return ['ok' => false, 'error' => 'Nama dan nilai pencocokan goal wajib diisi.'];
        }
        if (mb_strlen($name) > 120 || mb_strlen($matchValue) > 191) {
            return ['ok' => false, 'error' => 'Nama/nilai goal terlalu panjang.'];
        }
        $matchType = array_key_exists($matchType, self::MATCH_TYPES) ? $matchType : 'path';
        if ($matchType === 'path' && !str_starts_with($matchValue, '/')) {
            $matchValue = '/' . ltrim($matchValue, '/');
        }
        $count = (int) Database::fetchValue('SELECT COUNT(*) FROM goals WHERE site_id = ?', [$siteId]);
        if ($count >= 20) {
            return ['ok' => false, 'error' => 'Maksimal 20 goal per domain.'];
        }
        Database::execute(
            'INSERT INTO goals (site_id, name, match_type, match_value, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)',
            [$siteId, $name, $matchType, $matchValue, Database::nowUtc()]
        );
        AuditLogger::log($userId, 'growth.goal_created', ['site_id' => $siteId, 'name' => $name, 'match_type' => $matchType]);
        return ['ok' => true];
    }

    public static function deleteGoal(int $siteId, int $id, int $userId): bool
    {
        $deleted = Database::execute('DELETE FROM goals WHERE id = ? AND site_id = ?', [$id, $siteId]);
        if ($deleted > 0) {
            AuditLogger::log($userId, 'growth.goal_deleted', ['site_id' => $siteId, 'goal_id' => $id]);
        }
        return $deleted > 0;
    }

    /**
     * Funnel ringkas: total visitor periode + visitor yang menyentuh goal.
     *
     * @return array{visitors: int, goals: list<array{name: string, match_type: string, match_value: string, visitors: int, rate: float}>}
     */
    public static function funnel(int $siteId, string $startUtc, string $endUtc): array
    {
        $visitors = (int) Database::fetchValue(
            "SELECT COUNT(DISTINCT visitor_hash) FROM raw_events WHERE site_id = ? AND event_type = 'pageview' AND created_at >= ? AND created_at < ?",
            [$siteId, $startUtc, $endUtc]
        );
        $goals = Database::fetchAll('SELECT name, match_type, match_value FROM goals WHERE site_id = ? AND is_active = 1 ORDER BY id ASC', [$siteId]);
        $rows = [];
        foreach ($goals as $goal) {
            if ((string) $goal['match_type'] === 'event') {
                $reached = (int) Database::fetchValue(
                    "SELECT COUNT(DISTINCT visitor_hash) FROM raw_events WHERE site_id = ? AND event_type = 'custom' AND event_name = ? AND created_at >= ? AND created_at < ?",
                    [$siteId, (string) $goal['match_value'], $startUtc, $endUtc]
                );
            } else {
                $reached = (int) Database::fetchValue(
                    "SELECT COUNT(DISTINCT visitor_hash) FROM raw_events WHERE site_id = ? AND path = ? AND created_at >= ? AND created_at < ?",
                    [$siteId, (string) $goal['match_value'], $startUtc, $endUtc]
                );
            }
            $rows[] = [
                'name' => (string) $goal['name'],
                'match_type' => (string) $goal['match_type'],
                'match_value' => (string) $goal['match_value'],
                'visitors' => $reached,
                'rate' => $visitors > 0 ? round(($reached / $visitors) * 100, 1) : 0.0,
            ];
        }
        return ['visitors' => $visitors, 'goals' => $rows];
    }
}
