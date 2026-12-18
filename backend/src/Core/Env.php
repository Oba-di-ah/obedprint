<?php
declare(strict_types=1);

namespace ObedPrint\Core;

/** Reads configuration from real environment variables first, then backend/.env (never web-accessible). */
final class Env
{
    private static array $file = [];

    public static function load(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $v = trim($v);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            self::$file[trim($k)] = $v;
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $v = $_SERVER[$key] ?? getenv($key);
        if ($v !== false && $v !== null && $v !== '') {
            return (string) $v;
        }
        return self::$file[$key] ?? $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function set(string $key, string $value): void
    {
        self::$file[$key] = $value;
    }
}
