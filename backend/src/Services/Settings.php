<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Db;

final class Settings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Db::pdo()->query('SELECT setting_key, setting_value, description, is_public FROM settings') as $r) {
                self::$cache[$r['setting_key']] = $r;
            }
        }
        return self::$cache;
    }

    public static function get(string $key, string $default = ''): string
    {
        $v = self::all()[$key]['setting_value'] ?? null;
        return ($v === null || $v === '') ? $default : (string) $v;
    }

    public static function publicValues(): array
    {
        $out = [];
        foreach (self::all() as $k => $r) {
            if ((int) $r['is_public'] === 1) {
                $out[$k] = (string) ($r['setting_value'] ?? '');
            }
        }
        return $out;
    }

    public static function reset(): void
    {
        self::$cache = null;
    }

    public static function allowedExtensions(): array
    {
        $exts = array_filter(array_map('trim', explode(',', strtolower(self::get('allowed_extensions', 'pdf')))));
        return array_values(array_intersect($exts, array_keys(UploadService::TYPES)));
    }

    public static function maxUploadBytes(): int
    {
        return max(1, min(50, (int) self::get('max_upload_mb', '5'))) * 1048576;
    }
}
