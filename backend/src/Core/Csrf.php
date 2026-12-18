<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function rotate(): void
    {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    /** Every state-changing request must carry the session's token in X-CSRF-Token. */
    public static function verify(Request $req): void
    {
        $sent = $req->header('X-CSRF-Token') ?? '';
        $known = $_SESSION['csrf'] ?? '';
        if ($known === '' || $sent === '' || !hash_equals($known, $sent)) {
            throw new HttpException(403, 'Security token missing or expired. Please refresh the page and try again.');
        }
    }
}
