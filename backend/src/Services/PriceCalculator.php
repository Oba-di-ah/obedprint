<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Money;

/**
 * Pure price maths (no database, no HTTP) so it can be unit tested.
 *
 * Printing subtotal = billable units x copies x unit price, where billable units are
 * pages (price_basis = page) or sheets (price_basis = sheet; double-sided = ceil(pages / 2)).
 * A minimum charge, if configured (> 0), raises a smaller printing subtotal to that minimum.
 * Finishing: per_order (once), per_copy (x copies), per_page (x pages x copies).
 */
final class PriceCalculator
{
    /**
     * @param array{unit_price:string|float,price_basis:string,sides:string,min_charge?:string|float} $rule
     * @param list<array{finishing_id?:int,name:string,charge_type:string,charge:string|float}> $finishing
     */
    public static function calculate(array $rule, array $finishing, int $pages, int $copies): array
    {
        if ($pages < 1 || $copies < 1) {
            throw new \InvalidArgumentException('Pages and copies must be at least 1.');
        }
        $units = $pages;
        if (($rule['price_basis'] ?? 'page') === 'sheet' && ($rule['sides'] ?? 'single') === 'double') {
            $units = intdiv($pages + 1, 2);
        }
        $unit = Money::cents($rule['unit_price']);
        $printing = $units * $copies * $unit;
        $min = Money::cents($rule['min_charge'] ?? 0);
        $minApplied = $min > 0 && $printing < $min;
        if ($minApplied) {
            $printing = $min;
        }

        $lines = [];
        $finishTotal = 0;
        foreach ($finishing as $f) {
            $charge = Money::cents($f['charge']);
            $amount = match ($f['charge_type']) {
                'per_order' => $charge,
                'per_copy' => $charge * $copies,
                'per_page' => $charge * $pages * $copies,
                default => throw new \InvalidArgumentException('Unknown charge type.'),
            };
            $finishTotal += $amount;
            $lines[] = ['label' => $f['name'], 'amount' => Money::fmt($amount), 'finishing_id' => $f['finishing_id'] ?? null];
        }

        return [
            'billable_units' => $units,
            'unit_basis' => $rule['price_basis'] ?? 'page',
            'unit_price' => Money::fmt($unit),
            'printing_subtotal' => Money::fmt($printing),
            'minimum_charge_applied' => $minApplied,
            'finishing_lines' => $lines,
            'finishing_subtotal' => Money::fmt($finishTotal),
            'total' => Money::fmt($printing + $finishTotal),
            'total_cents' => $printing + $finishTotal,
        ];
    }
}
