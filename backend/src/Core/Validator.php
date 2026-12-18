<?php
declare(strict_types=1);

namespace ObedPrint\Core;

final class Validator
{
    private array $errors = [];

    public function __construct(private array $data) {}

    public function raw(string $f): mixed
    {
        return $this->data[$f] ?? null;
    }

    public function error(string $field, string $message): void
    {
        $this->errors[$field] ??= $message;
    }

    public static function clean(string $s, bool $multiline = false): string
    {
        $s = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $s) ?? '';
        return trim($s);
    }

    public function str(string $f, bool $required = true, int $min = 0, int $max = 255, bool $multiline = false): ?string
    {
        $v = $this->data[$f] ?? null;
        $v = is_scalar($v) ? self::clean((string) $v, $multiline) : '';
        if ($v === '') {
            if ($required) {
                $this->error($f, 'This field is required.');
            }
            return null;
        }
        $len = mb_strlen($v);
        if ($len < $min) {
            $this->error($f, "Must be at least $min characters.");
        } elseif ($len > $max) {
            $this->error($f, "Must be at most $max characters.");
        }
        return $v;
    }

    public function email(string $f, bool $required = false): ?string
    {
        $v = $this->str($f, $required, 0, 190);
        if ($v !== null && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
            $this->error($f, 'Enter a valid email address.');
            return null;
        }
        return $v === null ? null : strtolower($v);
    }

    public static function normalizePhone(string $raw): ?string
    {
        $p = preg_replace('/[\s\-().]/', '', $raw) ?? '';
        if (!preg_match('/^\+?\d{7,15}$/', $p)) {
            return null;
        }
        return $p;
    }

    public function phone(string $f, bool $required = true): ?string
    {
        $v = $this->str($f, $required, 0, 30);
        if ($v === null) {
            return null;
        }
        $p = self::normalizePhone($v);
        if ($p === null) {
            $this->error($f, 'Enter a valid phone number (7 to 15 digits, optional leading +).');
        }
        return $p;
    }

    public function int(string $f, int $min, int $max, bool $required = true): ?int
    {
        $v = $this->data[$f] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->error($f, 'This field is required.');
            }
            return null;
        }
        if (is_bool($v) || !preg_match('/^-?\d{1,9}$/', (string) $v)) {
            $this->error($f, 'Enter a whole number.');
            return null;
        }
        $n = (int) $v;
        if ($n < $min || $n > $max) {
            $this->error($f, "Must be between $min and $max.");
            return null;
        }
        return $n;
    }

    /** Returns a normalised "12.50" string. */
    public function money(string $f, bool $required = true, bool $allowZero = true): ?string
    {
        $v = $this->data[$f] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->error($f, 'This field is required.');
            }
            return null;
        }
        $s = is_scalar($v) ? trim((string) $v) : '';
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $s)) {
            $this->error($f, 'Enter a valid amount, for example 12.50.');
            return null;
        }
        if (!$allowZero && (float) $s <= 0) {
            $this->error($f, 'Amount must be greater than zero.');
            return null;
        }
        return number_format((float) $s, 2, '.', '');
    }

    public function enum(string $f, array $allowed, bool $required = true): ?string
    {
        $v = $this->data[$f] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->error($f, 'This field is required.');
            }
            return null;
        }
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            $this->error($f, 'Choose a valid option.');
            return null;
        }
        return $v;
    }

    public function bool(string $f, bool $default = false): bool
    {
        $v = $this->data[$f] ?? null;
        if ($v === null) {
            return $default;
        }
        return in_array($v, [true, 1, '1', 'true', 'on', 'yes'], true);
    }

    /** @return int[] */
    public function ids(string $f): array
    {
        $v = $this->data[$f] ?? [];
        if (is_string($v)) {
            $v = $v === '' ? [] : explode(',', $v);
        }
        if (!is_array($v) || count($v) > 50) {
            $this->error($f, 'Invalid selection.');
            return [];
        }
        $out = [];
        foreach ($v as $x) {
            if (!preg_match('/^\d{1,9}$/', (string) $x)) {
                $this->error($f, 'Invalid selection.');
                return [];
            }
            $out[] = (int) $x;
        }
        return array_values(array_unique($out));
    }

    public function password(string $f, int $min = 8): ?string
    {
        $v = $this->data[$f] ?? null;
        if (!is_string($v) || $v === '') {
            $this->error($f, 'This field is required.');
            return null;
        }
        if (mb_strlen($v) < $min) {
            $this->error($f, "Password must be at least $min characters.");
        } elseif (strlen($v) > 200) {
            $this->error($f, 'Password is too long.');
        }
        return $v;
    }

    public function fail(): void
    {
        if ($this->errors) {
            throw new ValidationException($this->errors);
        }
    }
}
