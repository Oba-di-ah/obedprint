<?php
declare(strict_types=1);

namespace ObedPrint\Core;

/** LOG_CHANNEL=file writes to backend/storage/logs; LOG_CHANNEL=stderr writes to the server error stream. */
final class Logger
{
    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $line = sprintf("[%s] %s %s %s\n", gmdate('c'), $level, $message,
            $context ? json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '');
        if (Env::get('LOG_CHANNEL', 'file') === 'file') {
            $dir = Env::get('LOG_DIR', APP_ROOT . '/storage/logs');
            if (is_dir($dir) && is_writable($dir)
                && @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX) !== false) {
                return;
            }
        }
        error_log(rtrim($line));
    }
}
