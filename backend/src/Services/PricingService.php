<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Db;
use ObedPrint\Core\Validator;
use ObedPrint\Core\ValidationException;

/** Reads active price rules from the database and delegates the maths to PriceCalculator. */
final class PricingService
{
    public const MAX_PAGES = 10000;
    public const MAX_COPIES = 1000;

    /** Validates the print specification and returns a priced estimate plus the normalised spec. */
    public static function estimate(array $input): array
    {
        $v = new Validator($input);
        $serviceId = $v->int('service_id', 1, PHP_INT_MAX);
        $paperId = $v->int('paper_size_id', 1, PHP_INT_MAX);
        $colour = $v->enum('colour_mode', ['bw', 'colour']);
        $sides = $v->enum('sides', ['single', 'double']);
        $pages = $v->int('pages', 1, self::MAX_PAGES);
        $copies = $v->int('copies', 1, self::MAX_COPIES);
        $finishingIds = $v->ids('finishing_ids');
        $v->fail();

        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT service_id, service_name FROM services WHERE service_id = ? AND active = 1');
        $st->execute([$serviceId]);
        $service = $st->fetch();
        if (!$service) {
            throw new ValidationException(['service_id' => 'This service is not available.']);
        }
        $st = $pdo->prepare('SELECT code, label FROM paper_sizes WHERE paper_size_id = ? AND active = 1');
        $st->execute([$paperId]);
        $paper = $st->fetch();
        if (!$paper) {
            throw new ValidationException(['paper_size_id' => 'This paper size is not available.']);
        }
        $st = $pdo->prepare('SELECT price_id, unit_price, price_basis, sides, min_charge FROM price_rules
            WHERE service_id = ? AND paper_size_id = ? AND colour_mode = ? AND sides = ? AND active = 1 AND effective_from <= CURDATE()');
        $st->execute([$serviceId, $paperId, $colour, $sides]);
        $rule = $st->fetch();
        if (!$rule) {
            throw new ValidationException(['colour_mode' => 'This combination of paper size, colour and sides is not offered. Please choose another.']);
        }

        $finishing = [];
        if ($finishingIds) {
            $in = implode(',', array_fill(0, count($finishingIds), '?'));
            $st = $pdo->prepare("SELECT finishing_id, name, charge_type, charge FROM finishing_options WHERE active = 1 AND finishing_id IN ($in) ORDER BY sort_order, finishing_id");
            $st->execute($finishingIds);
            $finishing = $st->fetchAll();
            if (count($finishing) !== count($finishingIds)) {
                throw new ValidationException(['finishing_ids' => 'A selected finishing option is not available.']);
            }
        }

        $calc = PriceCalculator::calculate($rule, $finishing, $pages, $copies);
        return [
            'calc' => $calc,
            'spec' => [
                'service_id' => $serviceId, 'service_name' => $service['service_name'],
                'paper_size_id' => $paperId, 'paper_size' => $paper['code'],
                'colour_mode' => $colour, 'sides' => $sides, 'pages' => $pages, 'copies' => $copies,
                'finishing' => array_map(static fn ($f) => ['finishing_id' => (int) $f['finishing_id'], 'name' => $f['name']], $finishing),
            ],
        ];
    }
}
