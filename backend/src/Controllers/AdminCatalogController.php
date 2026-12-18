<?php
declare(strict_types=1);

namespace ObedPrint\Controllers;

use ObedPrint\Core\Db;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Request;
use ObedPrint\Core\ValidationException;
use ObedPrint\Core\Validator;
use ObedPrint\Services\OrderService;
use ObedPrint\Services\Settings;
use ObedPrint\Services\UploadService;
use PDO;

/** Administrator CRUD for services, pricing, finishing, paper sizes, products, categories, stock and settings. */
final class AdminCatalogController
{
    private static function exists(string $table, string $col, int $id): void
    {
        $st = Db::pdo()->prepare("SELECT 1 FROM $table WHERE $col = ?");
        $st->execute([$id]);
        if (!$st->fetchColumn()) {
            throw new HttpException(404, 'Record not found.');
        }
    }

    private static function dupe(\PDOException $e, string $field, string $message): never
    {
        if (($e->errorInfo[1] ?? 0) === 1062) {
            throw new ValidationException([$field => $message], $message);
        }
        throw $e;
    }

    // ---- Services, price rules, finishing, paper sizes -------------------------------------------------
    public static function services(Request $r): array
    {
        $pdo = Db::pdo();
        return [
            'services' => $pdo->query('SELECT * FROM services ORDER BY sort_order, service_id')->fetchAll(),
            'price_rules' => $pdo->query('SELECT r.*, p.code AS paper_size FROM price_rules r JOIN paper_sizes p ON p.paper_size_id = r.paper_size_id ORDER BY r.service_id, p.sort_order, r.colour_mode, r.sides')->fetchAll(),
            'finishing' => $pdo->query('SELECT * FROM finishing_options ORDER BY sort_order, finishing_id')->fetchAll(),
            'paper_sizes' => $pdo->query('SELECT * FROM paper_sizes ORDER BY sort_order, code')->fetchAll(),
        ];
    }

    public static function saveService(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $name = $v->str('service_name', true, 2, 120);
        $desc = $v->str('description', false, 0, 2000, true);
        $cat = $v->enum('category', ['printing', 'photocopying', 'special']);
        $sort = $v->int('sort_order', -9999, 9999, false) ?? 0;
        $active = $v->bool('active', true) ? 1 : 0;
        $v->fail();
        $pdo = Db::pdo();
        if (isset($p['id'])) {
            self::exists('services', 'service_id', (int) $p['id']);
            $pdo->prepare('UPDATE services SET service_name=?, description=?, category=?, sort_order=?, active=? WHERE service_id=?')
                ->execute([$name, $desc, $cat, $sort, $active, $p['id']]);
            return ['service_id' => (int) $p['id']];
        }
        $pdo->prepare('INSERT INTO services (service_name, description, category, sort_order, active) VALUES (?,?,?,?,?)')->execute([$name, $desc, $cat, $sort, $active]);
        return ['service_id' => (int) $pdo->lastInsertId()];
    }

    public static function savePriceRule(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $service = $v->int('service_id', 1, PHP_INT_MAX);
        $paper = $v->int('paper_size_id', 1, PHP_INT_MAX);
        $colour = $v->enum('colour_mode', ['bw', 'colour']);
        $sides = $v->enum('sides', ['single', 'double']);
        $basis = $v->enum('price_basis', ['page', 'sheet']);
        $price = $v->money('unit_price', true, true);
        $min = $v->money('min_charge', false) ?? '0.00';
        $from = (string) ($r->body['effective_from'] ?? '') ?: gmdate('Y-m-d');
        $d = \DateTime::createFromFormat('Y-m-d', $from);
        if (!$d || $d->format('Y-m-d') !== $from) {
            $v->error('effective_from', 'Use the format YYYY-MM-DD.');
        }
        $active = $v->bool('active', true) ? 1 : 0;
        $v->fail();
        self::exists('services', 'service_id', $service);
        self::exists('paper_sizes', 'paper_size_id', $paper);
        $pdo = Db::pdo();
        try {
            if (isset($p['id'])) {
                self::exists('price_rules', 'price_id', (int) $p['id']);
                $pdo->prepare('UPDATE price_rules SET service_id=?, paper_size_id=?, colour_mode=?, sides=?, price_basis=?, unit_price=?, min_charge=?, effective_from=?, active=? WHERE price_id=?')
                    ->execute([$service, $paper, $colour, $sides, $basis, $price, $min, $from, $active, $p['id']]);
                return ['price_id' => (int) $p['id']];
            }
            $pdo->prepare('INSERT INTO price_rules (service_id, paper_size_id, colour_mode, sides, price_basis, unit_price, min_charge, effective_from, active) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$service, $paper, $colour, $sides, $basis, $price, $min, $from, $active]);
            return ['price_id' => (int) $pdo->lastInsertId()];
        } catch (\PDOException $e) {
            self::dupe($e, 'colour_mode', 'A price rule for this service, paper size, colour and sides already exists. Edit it instead.');
        }
    }

    public static function saveFinishing(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $name = $v->str('name', true, 2, 120);
        $desc = $v->str('description', false, 0, 255);
        $type = $v->enum('charge_type', ['per_order', 'per_copy', 'per_page']);
        $charge = $v->money('charge', true, true);
        $sort = $v->int('sort_order', -9999, 9999, false) ?? 0;
        $active = $v->bool('active', true) ? 1 : 0;
        $v->fail();
        $pdo = Db::pdo();
        if (isset($p['id'])) {
            self::exists('finishing_options', 'finishing_id', (int) $p['id']);
            $pdo->prepare('UPDATE finishing_options SET name=?, description=?, charge_type=?, charge=?, sort_order=?, active=? WHERE finishing_id=?')
                ->execute([$name, $desc, $type, $charge, $sort, $active, $p['id']]);
            return ['finishing_id' => (int) $p['id']];
        }
        $pdo->prepare('INSERT INTO finishing_options (name, description, charge_type, charge, sort_order, active) VALUES (?,?,?,?,?,?)')->execute([$name, $desc, $type, $charge, $sort, $active]);
        return ['finishing_id' => (int) $pdo->lastInsertId()];
    }

    public static function savePaperSize(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $code = $v->str('code', true, 1, 20);
        $label = $v->str('label', true, 1, 60);
        $sort = $v->int('sort_order', -9999, 9999, false) ?? 0;
        $active = $v->bool('active', true) ? 1 : 0;
        $v->fail();
        $pdo = Db::pdo();
        try {
            if (isset($p['id'])) {
                self::exists('paper_sizes', 'paper_size_id', (int) $p['id']);
                $pdo->prepare('UPDATE paper_sizes SET code=?, label=?, sort_order=?, active=? WHERE paper_size_id=?')->execute([$code, $label, $sort, $active, $p['id']]);
                return ['paper_size_id' => (int) $p['id']];
            }
            $pdo->prepare('INSERT INTO paper_sizes (code, label, sort_order, active) VALUES (?,?,?,?)')->execute([$code, $label, $sort, $active]);
            return ['paper_size_id' => (int) $pdo->lastInsertId()];
        } catch (\PDOException $e) {
            self::dupe($e, 'code', 'A paper size with this code already exists.');
        }
    }

    // ---- Products, categories, stock -----------------------------------------------------------------
    public static function products(Request $r): array
    {
        $where = ['1=1'];
        $args = [];
        if (($q = trim((string) ($r->query['q'] ?? ''))) !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            $where[] = '(p.product_name LIKE ? OR p.sku LIKE ?)';
            array_push($args, $like, $like);
        }
        if (!empty($r->query['low'])) {
            $where[] = 'p.stock_qty <= p.low_stock_threshold';
        }
        $st = Db::pdo()->prepare('SELECT p.*, c.name AS category FROM products p LEFT JOIN product_categories c ON c.category_id = p.category_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY p.product_name LIMIT 500');
        $st->execute($args);
        return ['products' => $st->fetchAll(), 'categories' => Db::pdo()->query('SELECT * FROM product_categories ORDER BY sort_order, name')->fetchAll()];
    }

    public static function saveProduct(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $name = $v->str('product_name', true, 2, 160);
        $desc = $v->str('description', false, 0, 2000, true);
        $sku = $v->str('sku', false, 0, 40);
        $price = $v->money('unit_price', true, true);
        $threshold = $v->int('low_stock_threshold', 0, 100000, false) ?? 5;
        $cat = $v->int('category_id', 1, PHP_INT_MAX, false);
        $img = $v->str('image_url', false, 0, 255);
        if ($img !== null && !preg_match('#^(https://[^\s"\'<>]+|/[^\s"\'<>]*)$#', $img)) {
            $v->error('image_url', 'Use an https:// address or a site-relative path.');
        }
        $active = $v->bool('active', true) ? 1 : 0;
        $stock = isset($p['id']) ? null : ($v->int('stock_qty', 0, 10000000, false) ?? 0);
        $v->fail();
        if ($cat !== null) {
            self::exists('product_categories', 'category_id', $cat);
        }
        $pdo = Db::pdo();
        try {
            if (isset($p['id'])) {
                self::exists('products', 'product_id', (int) $p['id']);
                $pdo->prepare('UPDATE products SET category_id=?, sku=?, product_name=?, description=?, unit_price=?, low_stock_threshold=?, image_url=?, active=? WHERE product_id=?')
                    ->execute([$cat, $sku, $name, $desc, $price, $threshold, $img, $active, $p['id']]);
                return ['product_id' => (int) $p['id']];
            }
            $pdo->prepare('INSERT INTO products (category_id, sku, product_name, description, unit_price, stock_qty, low_stock_threshold, image_url, active) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$cat, $sku, $name, $desc, $price, $stock, $threshold, $img, $active]);
            $id = (int) $pdo->lastInsertId();
            if ($stock > 0) {
                $pdo->prepare("INSERT INTO stock_movements (product_id, admin_id, movement_type, quantity, reason) VALUES (?,?,'restock',?,'Initial stock')")->execute([$id, null, $stock]);
            }
            return ['product_id' => $id];
        } catch (\PDOException $e) {
            self::dupe($e, 'sku', 'This SKU is already used by another product.');
        }
    }

    public static function adjustStock(Request $r, array $p, array $admin): array
    {
        $v = new Validator($r->body);
        $type = $v->enum('movement_type', ['restock', 'adjustment']);
        $qty = $v->int('quantity', -10000000, 10000000);
        $reason = $v->str('reason', $type === 'adjustment', 3, 255);
        if ($qty !== null) {
            if ($qty === 0) {
                $v->error('quantity', 'Quantity cannot be zero.');
            } elseif ($type === 'restock' && $qty < 0) {
                $v->error('quantity', 'A restock quantity must be positive. Use "adjustment" to remove stock.');
            }
        }
        $v->fail();
        return Db::transaction(function (PDO $pdo) use ($p, $admin, $type, $qty, $reason) {
            $st = $pdo->prepare('SELECT stock_qty FROM products WHERE product_id = ? FOR UPDATE');
            $st->execute([(int) $p['id']]);
            $cur = $st->fetchColumn();
            if ($cur === false) {
                throw new HttpException(404, 'Product not found.');
            }
            if ((int) $cur + $qty < 0) {
                throw new ValidationException(['quantity' => 'This would make stock negative (current stock: ' . (int) $cur . ').']);
            }
            OrderService::moveStock($pdo, (int) $p['id'], $qty, $type, (int) $admin['id'], null, $reason);
            return ['product_id' => (int) $p['id'], 'stock_qty' => (int) $cur + $qty];
        });
    }

    public static function stockHistory(Request $r, array $p): array
    {
        $st = Db::pdo()->prepare('SELECT m.movement_type, m.quantity, m.reason, m.created_at, a.full_name AS admin_name, o.order_ref
            FROM stock_movements m LEFT JOIN admins a ON a.admin_id = m.admin_id LEFT JOIN orders o ON o.order_id = m.order_id
            WHERE m.product_id = ? ORDER BY m.movement_id DESC LIMIT 100');
        $st->execute([(int) $p['id']]);
        return $st->fetchAll();
    }

    public static function saveCategory(Request $r, array $p): array
    {
        $v = new Validator($r->body);
        $name = $v->str('name', true, 2, 80);
        $sort = $v->int('sort_order', -9999, 9999, false) ?? 0;
        $v->fail();
        $pdo = Db::pdo();
        try {
            if (isset($p['id'])) {
                self::exists('product_categories', 'category_id', (int) $p['id']);
                $pdo->prepare('UPDATE product_categories SET name=?, sort_order=? WHERE category_id=?')->execute([$name, $sort, $p['id']]);
                return ['category_id' => (int) $p['id']];
            }
            $pdo->prepare('INSERT INTO product_categories (name, sort_order) VALUES (?,?)')->execute([$name, $sort]);
            return ['category_id' => (int) $pdo->lastInsertId()];
        } catch (\PDOException $e) {
            self::dupe($e, 'name', 'A category with this name already exists.');
        }
    }

    // ---- Settings -------------------------------------------------------------------------------------
    public static function settings(Request $r): array
    {
        $rows = [];
        foreach (Settings::all() as $k => $s) {
            $rows[] = ['key' => $k, 'value' => (string) ($s['setting_value'] ?? ''), 'description' => $s['description']];
        }
        return ['settings' => $rows, 'supported_extensions' => array_keys(UploadService::TYPES)];
    }

    public static function saveSettings(Request $r): array
    {
        $known = Settings::all();
        $in = $r->body['settings'] ?? null;
        if (!is_array($in) || !$in) {
            throw new ValidationException(['settings' => 'No settings supplied.']);
        }
        $errors = [];
        $clean = [];
        foreach ($in as $key => $val) {
            if (!is_string($key) || !isset($known[$key]) || !is_scalar($val)) {
                $errors[(string) $key] = 'Unknown setting.';
                continue;
            }
            $val = Validator::clean((string) $val, true);
            switch ($key) {
                case 'max_upload_mb':
                    if (!ctype_digit($val) || (int) $val < 1 || (int) $val > 50) {
                        $errors[$key] = 'Enter a whole number from 1 to 50.';
                    }
                    break;
                case 'stock_policy':
                    if (!in_array($val, ['submission', 'confirmation'], true)) {
                        $errors[$key] = 'Choose "submission" or "confirmation".';
                    }
                    break;
                case 'order_ref_prefix':
                    if (!preg_match('/^[A-Za-z0-9]{1,6}$/', $val)) {
                        $errors[$key] = 'Use 1 to 6 letters or digits.';
                    }
                    break;
                case 'allowed_extensions':
                    $exts = array_filter(array_map('trim', explode(',', strtolower($val))));
                    if (!$exts || array_diff($exts, array_keys(UploadService::TYPES))) {
                        $errors[$key] = 'Supported: ' . implode(', ', array_keys(UploadService::TYPES));
                    }
                    $val = implode(',', $exts);
                    break;
                case 'currency_symbol':
                    if (mb_strlen($val) < 1 || mb_strlen($val) > 5) {
                        $errors[$key] = 'Use 1 to 5 characters.';
                    }
                    break;
                case 'payment_methods':
                    $m = array_filter(array_map('trim', explode(',', $val)));
                    if (!$m || count($m) > 10 || array_filter($m, static fn ($x) => mb_strlen($x) > 40)) {
                        $errors[$key] = 'Enter 1 to 10 methods separated by commas.';
                    }
                    $val = implode(',', $m);
                    break;
                case 'file_retention_days':
                    if ($val !== '' && (!ctype_digit($val) || (int) $val < 1)) {
                        $errors[$key] = 'Enter a number of days or leave blank.';
                    }
                    break;
                default:
                    if (mb_strlen($val) > 1000) {
                        $errors[$key] = 'Too long (max 1000 characters).';
                    }
            }
            $clean[$key] = $val;
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        $st = Db::pdo()->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?');
        foreach ($clean as $k => $val) {
            $st->execute([$val, $k]);
        }
        Settings::reset();
        return ['updated' => array_keys($clean)];
    }
}
