<?php
declare(strict_types=1);

namespace ObedPrint\Core;

use SessionHandlerInterface;

/** Sessions are stored in MySQL so they work on any host (no dependence on writable local session dirs). */
final class DbSessionHandler implements SessionHandlerInterface
{
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $st = Db::pdo()->prepare('SELECT data FROM sessions WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        return $row ? (string) $row['data'] : '';
    }

    public function write(string $id, string $data): bool
    {
        $st = Db::pdo()->prepare('INSERT INTO sessions (id, data, last_activity) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE data = VALUES(data), last_activity = VALUES(last_activity)');
        return $st->execute([$id, $data, time()]);
    }

    public function destroy(string $id): bool
    {
        return Db::pdo()->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $st = Db::pdo()->prepare('DELETE FROM sessions WHERE last_activity < ?');
        $st->execute([time() - $max_lifetime]);
        return $st->rowCount();
    }
}
