<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Auth
{
    private static ?array $cache = null;

    public static function login(string $type, int $id): void
    {
        Session::regenerate();
        $_SESSION['auth'] = ['type' => $type, 'id' => $id];
        Csrf::rotate();
        self::$cache = null;
    }

    public static function logout(): void
    {
        $_SESSION['auth'] = null;
        unset($_SESSION['auth']);
        Session::destroy();
        Csrf::rotate();
        self::$cache = null;
    }

    /** Returns ['type' => 'customer'|'admin', ...record] for the current, still-active account, or null. */
    public static function user(): ?array
    {
        if (self::$cache !== null) {
            return self::$cache ?: null;
        }
        $a = $_SESSION['auth'] ?? null;
        if (!is_array($a) || !isset($a['type'], $a['id'])) {
            self::$cache = [];
            return null;
        }
        $pdo = Db::pdo();
        if ($a['type'] === 'customer') {
            $st = $pdo->prepare("SELECT customer_id AS id, full_name, phone, email, account_status AS status FROM customers WHERE customer_id = ?");
        } elseif ($a['type'] === 'admin') {
            $st = $pdo->prepare("SELECT admin_id AS id, full_name, email, status FROM admins WHERE admin_id = ?");
        } else {
            self::$cache = [];
            return null;
        }
        $st->execute([(int) $a['id']]);
        $row = $st->fetch();
        if (!$row || $row['status'] !== 'active') {
            unset($_SESSION['auth']);
            self::$cache = [];
            return null;
        }
        $row['type'] = $a['type'];
        self::$cache = $row;
        return $row;
    }

    public static function require(string $role): array
    {
        $u = self::user();
        if ($u === null) {
            throw new HttpException(401, 'Please log in to continue.');
        }
        if ($u['type'] !== $role) {
            throw new HttpException(403, 'You do not have permission to do that.');
        }
        return $u;
    }

    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_DEFAULT);
    }

    /** Constant-ish time check that also burns time when the account does not exist. */
    public static function verify(string $plain, ?string $hash): bool
    {
        static $dummy = null;
        $dummy ??= password_hash('dummy-password-for-timing', PASSWORD_DEFAULT);
        $ok = password_verify($plain, $hash ?? $dummy);
        return $hash !== null && $ok;
    }
}
