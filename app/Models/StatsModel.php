<?php
declare(strict_types=1);
/** StatsModel — bandwidth_daily / disk_daily reads for the usage graphs. */
class StatsModel {
    public static function bandwidthDays(int $uid): array {
        return Database::query(
            "SELECT day, SUM(bytes) b FROM bandwidth_daily WHERE user_id=? AND day >= (CURDATE() - INTERVAL 29 DAY) GROUP BY day ORDER BY day", [$uid]
        )->fetchAll();
    }
    public static function diskDays(int $uid): array {
        return Database::query(
            "SELECT day, mb FROM disk_daily WHERE user_id=? AND day >= (CURDATE() - INTERVAL 29 DAY) ORDER BY day", [$uid]
        )->fetchAll();
    }
    public static function monthBytes(int $uid): int {
        return (int)(Database::query(
            "SELECT COALESCE(SUM(bytes),0) b FROM bandwidth_daily WHERE user_id=? AND day >= DATE_FORMAT(CURDATE(),'%Y-%m-01')", [$uid]
        )->fetch()['b'] ?? 0);
    }
    public static function monthByDomain(int $uid): array {
        return Database::query(
            "SELECT domain, SUM(bytes) b FROM bandwidth_daily WHERE user_id=? AND day >= DATE_FORMAT(CURDATE(),'%Y-%m-01') GROUP BY domain ORDER BY b DESC LIMIT 12",
            [$uid]
        )->fetchAll();
    }

    // ---- stats_daily: per-day parsed access-log aggregates (one row per
    // domain+day, JSON payload). Past days only — today is always re-parsed
    // live from the log. Schema: database/migrations/067_stats_rollup.sql.
    /** @return array<string,array<string,mixed>> [Y-m-d => bucket] for every cached day in the inclusive range */
    public static function rollups(string $domain, string $from, string $to): array {
        $rows = Database::query(
            "SELECT day, payload FROM stats_daily WHERE domain=? AND day BETWEEN ? AND ?", [$domain, $from, $to]
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $j = json_decode((string)$r['payload'], true);
            if (is_array($j)) $out[date('Y-m-d', (int)strtotime((string)$r['day']))] = $j;
        }
        return $out;
    }
    /** @param array<string,mixed> $payload */
    public static function rollupSave(string $domain, string $day, array $payload): void {
        Database::query(
            "INSERT INTO stats_daily (domain, day, payload) VALUES (?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)",
            [$domain, $day, (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
    }
    /** History older than $before (Y-m-d) is past every retention window. */
    public static function rollupPrune(string $before): void {
        Database::query("DELETE FROM stats_daily WHERE day < ?", [$before]);
    }
}
