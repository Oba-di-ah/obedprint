<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Session
{
    private static bool $started = false;
    public const COOKIE = 'obedprint_sid';

    public static function start(Request $req): void
    {
        if (self::$started) {
            return;
        }
        $lifetime = max(5, (int) Env::get('SESSION_LIFETIME_MINUTES', '120')) * 60;
        $sameSite = ucfirst(strtolower(Env::get('SESSION_SAMESITE', 'Lax')));
        if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
            $sameSite = 'Lax';
        }
        $secureSetting = strtolower(Env::get('SESSION_SECURE', 'auto'));
        $secure = $secureSetting === 'auto' ? $req->isHttps() : in_array($secureSetting, ['1', 'true', 'yes'], true);
        if ($sameSite === 'None') {
            $secure = true; // browsers reject SameSite=None cookies that are not Secure
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $lifetime);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_name(self::COOKIE);
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => $sameSite,
        ]);
        session_set_save_handler(new DbSessionHandler(), true);
        session_start();
        self::$started = true;

        // Idle timeout (shorter for administrators).
        $now = time();
        $idle = (($_SESSION['auth']['type'] ?? '') === 'admin')
            ? max(5, (int) Env::get('ADMIN_IDLE_MINUTES', '30')) * 60
            : $lifetime;
        if (isset($_SESSION['last']) && $now - (int) $_SESSION['last'] > $idle) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last'] = $now;
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        if (self::$started) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['last'] = time();
        }
    }
}
