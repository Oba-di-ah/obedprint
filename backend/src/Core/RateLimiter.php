<?php
declare(strict_types=1);

namespace ObedPrint\Core;

/** Database-backed throttling (serverless/shared-nothing friendly). */
final class RateLimiter
{
    public static function key(string $scope, string $identifier, string $ip): string
    {
        return hash('sha256', $scope . '|' . strtolower($identifier) . '|' . $ip);
    }

    public static function tooMany(string $key, int $max, int $windowSeconds): bool
    {
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM login_attempts WHERE throttle_key = ? AND attempted_at > ?');
        $st->execute([$key, gmdate('Y-m-d H:i:s', time() - $windowSeconds)]);
        return (int) $st->fetchColumn() >= $max;
    }

    public static function hit(string $key): void
    {
        Db::pdo()->prepare('INSERT INTO login_attempts (throttle_key, attempted_at) VALUES (?, ?)')
            ->execute([$key, gmdate('Y-m-d H:i:s')]);
        if (random_int(1, 50) === 1) { // opportunistic cleanup
            Db::pdo()->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')
                ->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
        }
    }

    public static function clear(string $key): void
    {
        Db::pdo()->prepare('DELETE FROM login_attempts WHERE throttle_key = ?')->execute([$key]);
    }
}
