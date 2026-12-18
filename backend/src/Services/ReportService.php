<?php
declare(strict_types=1);

namespace ObedPrint\Services;

use ObedPrint\Core\Db;

final class ReportService
{
    /** @param string $from Y-m-d  @param string $to Y-m-d (inclusive) */
    public static function summary(string $from, string $to): array
    {
        $pdo = Db::pdo();
        $a = $from . ' 00:00:00';
        $b = $to . ' 23:59:59';

        $st = $pdo->prepare('SELECT status, COUNT(*) AS n FROM orders WHERE order_date BETWEEN ? AND ? GROUP BY status');
        $st->execute([$a, $b]);
        $byStatus = array_fill_keys(OrderService::STATUSES, 0);
        foreach ($st->fetchAll() as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }

        $st = $pdo->prepare("SELECT order_type, COUNT(*) AS n, COALESCE(SUM(COALESCE(final_total, estimated_total)),0) AS value
            FROM orders WHERE order_date BETWEEN ? AND ? AND status <> 'cancelled' GROUP BY order_type");
        $st->execute([$a, $b]);
        $byType = $st->fetchAll();

        $st = $pdo->prepare('SELECT COALESCE(SUM(amount),0) AS received, COUNT(*) AS n FROM payments WHERE paid_at BETWEEN ? AND ?');
        $st->execute([$a, $b]);
        $payments = $st->fetch();

        $st = $pdo->prepare("SELECT COALESCE(SUM(COALESCE(final_total, estimated_total)),0) FROM orders
            WHERE order_date BETWEEN ? AND ? AND status <> 'cancelled'");
        $st->execute([$a, $b]);
        $orderValue = $st->fetchColumn();

        $st = $pdo->prepare("SELECT DATE(o.order_date) AS day, COUNT(*) AS orders, COALESCE(SUM(COALESCE(o.final_total, o.estimated_total)),0) AS value
            FROM orders o WHERE o.order_date BETWEEN ? AND ? AND o.status <> 'cancelled' GROUP BY DATE(o.order_date) ORDER BY day");
        $st->execute([$a, $b]);
        $daily = $st->fetchAll();

        $st = $pdo->prepare("SELECT COALESCE(s.service_name, i.description) AS name, SUM(i.quantity) AS qty, SUM(i.line_total) AS revenue
            FROM order_items i JOIN orders o ON o.order_id = i.order_id LEFT JOIN services s ON s.service_id = i.service_id
            WHERE o.order_date BETWEEN ? AND ? AND o.status <> 'cancelled' AND i.service_id IS NOT NULL
            GROUP BY i.service_id, s.service_name, i.description ORDER BY revenue DESC LIMIT 5");
        $st->execute([$a, $b]);
        $topServices = $st->fetchAll();

        $st = $pdo->prepare("SELECT p.product_name AS name, SUM(i.quantity) AS qty, SUM(i.line_total) AS revenue
            FROM order_items i JOIN orders o ON o.order_id = i.order_id JOIN products p ON p.product_id = i.product_id
            WHERE o.order_date BETWEEN ? AND ? AND o.status <> 'cancelled' GROUP BY p.product_id, p.product_name ORDER BY qty DESC LIMIT 5");
        $st->execute([$a, $b]);
        $topProducts = $st->fetchAll();

        return [
            'from' => $from, 'to' => $to, 'orders_by_status' => $byStatus,
            'orders_total' => array_sum($byStatus), 'order_value_excl_cancelled' => number_format((float) $orderValue, 2, '.', ''),
            'by_type' => $byType,
            'payments_received' => number_format((float) $payments['received'], 2, '.', ''), 'payments_count' => (int) $payments['n'],
            'daily' => $daily, 'top_services' => $topServices, 'top_products' => $topProducts,
            'low_stock' => self::lowStock(),
        ];
    }

    public static function lowStock(): array
    {
        return Db::pdo()->query('SELECT product_id, product_name, sku, stock_qty, low_stock_threshold FROM products
            WHERE active = 1 AND stock_qty <= low_stock_threshold ORDER BY stock_qty, product_name LIMIT 100')->fetchAll();
    }

    public static function dashboard(): array
    {
        $pdo = Db::pdo();
        $counts = array_fill_keys(OrderService::STATUSES, 0);
        foreach ($pdo->query('SELECT status, COUNT(*) n FROM orders GROUP BY status') as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        $today = gmdate('Y-m-d');
        $monthStart = gmdate('Y-m-01');
        $st = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE paid_at >= ?');
        $st->execute([$monthStart . ' 00:00:00']);
        $month = $st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE order_date >= ?');
        $st->execute([$today . ' 00:00:00']);
        $todayOrders = (int) $st->fetchColumn();
        $recent = $pdo->query("SELECT o.order_ref, o.order_type, o.status, o.estimated_total, o.final_total, o.order_date, c.full_name
            FROM orders o JOIN customers c ON c.customer_id = o.customer_id WHERE o.status = 'pending_review' ORDER BY o.order_date DESC LIMIT 8")->fetchAll();
        return [
            'counts' => $counts, 'orders_today' => $todayOrders, 'payments_this_month' => number_format((float) $month, 2, '.', ''),
            'low_stock' => self::lowStock(), 'pending' => $recent,
        ];
    }
}
