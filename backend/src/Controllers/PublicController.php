<?php
declare(strict_types=1);

namespace ObedPrint\Controllers;

use ObedPrint\Core\Csrf;
use ObedPrint\Core\Db;
use ObedPrint\Core\Request;
use ObedPrint\Services\PricingService;
use ObedPrint\Services\Settings;
use ObedPrint\Core\Auth;

final class PublicController
{
    public static function health(Request $r): array
    {
        Db::pdo()->query('SELECT 1');
        return ['status' => 'ok', 'time' => gmdate('c')];
    }

    public static function csrf(Request $r): array
    {
        return ['csrf' => Csrf::token()];
    }

    public static function config(Request $r): array
    {
        $pdo = Db::pdo();
        return [
            'settings' => Settings::publicValues(),
            'allowed_extensions' => Settings::allowedExtensions(),
            'max_upload_bytes' => Settings::maxUploadBytes(),
            'paper_sizes' => $pdo->query('SELECT paper_size_id, code, label FROM paper_sizes WHERE active = 1 ORDER BY sort_order, code')->fetchAll(),
        ];
    }

    public static function services(Request $r): array
    {
        $pdo = Db::pdo();
        $services = $pdo->query('SELECT service_id, service_name, description, category FROM services WHERE active = 1 ORDER BY sort_order, service_id')->fetchAll();
        $rules = $pdo->query("SELECT r.service_id, r.paper_size_id, p.code AS paper_size, r.colour_mode, r.sides, r.price_basis, r.unit_price, r.min_charge
            FROM price_rules r JOIN paper_sizes p ON p.paper_size_id = r.paper_size_id
            WHERE r.active = 1 AND p.active = 1 AND r.effective_from <= CURDATE() ORDER BY p.sort_order, r.colour_mode, r.sides")->fetchAll();
        foreach ($services as &$s) {
            $s['rules'] = array_values(array_filter($rules, static fn ($x) => (int) $x['service_id'] === (int) $s['service_id']));
        }
        unset($s);
        return [
            'services' => $services,
            'finishing' => $pdo->query('SELECT finishing_id, name, description, charge_type, charge FROM finishing_options WHERE active = 1 ORDER BY sort_order, finishing_id')->fetchAll(),
            'paper_sizes' => $pdo->query('SELECT paper_size_id, code, label FROM paper_sizes WHERE active = 1 ORDER BY sort_order, code')->fetchAll(),
        ];
    }

    public static function categories(Request $r): array
    {
        return Db::pdo()->query('SELECT c.category_id, c.name FROM product_categories c
            WHERE EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.category_id AND p.active = 1) ORDER BY c.sort_order, c.name')->fetchAll();
    }

    public static function products(Request $r): array
    {
        $where = ['p.active = 1'];
        $args = [];
        if (($q = trim((string) ($r->query['q'] ?? ''))) !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            $where[] = '(p.product_name LIKE ? OR p.description LIKE ?)';
            array_push($args, $like, $like);
        }
        if (isset($r->query['category_id']) && ctype_digit((string) $r->query['category_id'])) {
            $where[] = 'p.category_id = ?';
            $args[] = (int) $r->query['category_id'];
        }
        $st = Db::pdo()->prepare('SELECT p.product_id, p.product_name, p.description, p.unit_price, p.stock_qty, p.low_stock_threshold, p.image_url, c.name AS category
            FROM products p LEFT JOIN product_categories c ON c.category_id = p.category_id WHERE ' . implode(' AND ', $where) . ' ORDER BY p.product_name LIMIT 200');
        $st->execute($args);
        return array_map(static function ($p) {
            $qty = (int) $p['stock_qty'];
            $p['availability'] = $qty <= 0 ? 'out_of_stock' : ($qty <= (int) $p['low_stock_threshold'] ? 'low_stock' : 'in_stock');
            unset($p['low_stock_threshold']);
            return $p;
        }, $st->fetchAll());
    }

    public static function estimate(Request $r): array
    {
        $e = PricingService::estimate($r->body);
        return ['calc' => $e['calc'], 'spec' => $e['spec']];
    }

    public static function me(Request $r): array
    {
        $u = Auth::user();
        return ['user' => $u ? ['type' => $u['type'], 'id' => (int) $u['id'], 'full_name' => $u['full_name'], 'phone' => $u['phone'] ?? null, 'email' => $u['email']] : null,
            'csrf' => Csrf::token()];
    }
}
