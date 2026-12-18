<?php
declare(strict_types=1);

namespace ObedPrint\Core;

/** All money maths is done in integer cents to avoid float drift. */
final class Money
{
    public static function cents(string|int|float $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    public static function fmt(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
