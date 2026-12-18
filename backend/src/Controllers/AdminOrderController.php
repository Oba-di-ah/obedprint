<?php
declare(strict_types=1);

namespace ObedPrint\Controllers;

use ObedPrint\Core\Db;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\Logger;
use ObedPrint\Core\Request;
use ObedPrint\Core\ValidationException;
use ObedPrint\Core\Validator;
use ObedPrint\Services\OrderService;
use ObedPrint\Services\ReportService;
use ObedPrint\Services\UploadService;

/** Administrator endpoints for orders, files, payments, dashboard and reports (route-level role check: admin). */
final class AdminOrderController
{
    private static function order(string $ref): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM orders WHERE order_ref = ?');
        $st->execute([strtoupper($ref)]);
        $o = $st->fetch();
        if (!$o) {
            throw new HttpException(404, 'Order not found.');
        }
        return $o;
    }

    private static function date(?string $v, string $default): string
    {
        if ($v === null || $v === '') {
            return $default;
        }
        $d = \DateTime::createFromFormat('Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new ValidationException(['date' => 'Dates must use the format YYYY-MM-DD.']);
        }
        return $v;
    }

    public static function dashboard(Request $r): array
    {
        return ReportService::dashboard();
    }

    public static function reports(Request $r): array
    {
        $to = self::date($r->query['to'] ?? null, gmdate('Y-m-d'));
        $from = self::date($r->query['from'] ?? null, gmdate('Y-m-d', strtotime('-29 days')));
        if ($from > $to) {
            throw new ValidationException(['from' => 'The start date must not be after the end date.']);
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
            throw new ValidationException(['from' => 'Please choose a range of one year or less.']);
        }
        return ReportService::summary($from, $to);
    }

    public static function list(Request $r): array
    {
        $where = ['1=1'];
        $args = [];
        if (isset($r->query['status']) && $r->query['status'] !== '') {
            if (!in_array($r->query['status'], OrderService::STATUSES, true)) {
                throw new ValidationException(['status' => 'Unknown status.']);
            }
            $where[] = 'o.status = ?';
            $args[] = $r->query['status'];
        }
        if (isset($r->query['type']) && in_array($r->query['type'], ['print', 'stationery'], true)) {
            $where[] = 'o.order_type = ?';
            $args[] = $r->query['type'];
        }
        if (isset($r->query['payment_status']) && in_array($r->query['payment_status'], ['unpaid', 'partial', 'paid'], true)) {
            $where[] = 'o.payment_status = ?';
            $args[] = $r->query['payment_status'];
        }
        if (!empty($r->query['from'])) {
            $where[] = 'o.order_date >= ?';
            $args[] = self::date((string) $r->query['from'], '') . ' 00:00:00';
        }
        if (!empty($r->query['to'])) {
            $where[] = 'o.order_date <= ?';
            $args[] = self::date((string) $r->query['to'], '') . ' 23:59:59';
        }
        if (($q = trim((string) ($r->query['q'] ?? ''))) !== '') {
            $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
            $where[] = '(o.order_ref LIKE ? OR c.full_name LIKE ? OR c.phone LIKE ? OR o.contact_phone LIKE ?)';
            array_push($args, $like, $like, $like, $like);
        }
        $page = max(1, (int) ($r->query['page'] ?? 1));
        $per = 20;
        $sqlWhere = implode(' AND ', $where);
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN customers c ON c.customer_id = o.customer_id WHERE $sqlWhere");
        $st->execute($args);
        $total = (int) $st->fetchColumn();
        $off = ($page - 1) * $per;
        $st = $pdo->prepare("SELECT o.order_ref, o.order_type, o.status, o.payment_status, o.estimated_total, o.final_total, o.order_date,
                c.full_name AS customer_name, o.contact_phone
            FROM orders o JOIN customers c ON c.customer_id = o.customer_id WHERE $sqlWhere
            ORDER BY o.order_date DESC, o.order_id DESC LIMIT $per OFFSET $off");
        $st->execute($args);
        return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'per_page' => $per];
    }

    public static function show(Request $r, array $p): array
    {
        return OrderService::detail(self::order($p['ref']), true);
    }

    public static function status(Request $r, array $p, array $admin): array
    {
        $v = new Validator($r->body);
        $status = $v->enum('status', OrderService::STATUSES);
        $note = $v->str('note', false, 0, 500, true);
        $v->fail();
        $res = OrderService::changeStatus($admin, strtoupper($p['ref']), $status, $note);
        Logger::info('Order status changed', ['ref' => $p['ref'], 'status' => $status, 'admin' => $admin['id']]);
        return $res;
    }

    public static function finalTotal(Request $r, array $p, array $admin): array
    {
        $v = new Validator($r->body);
        $total = $v->money('final_total', true, true);
        $reason = $v->str('reason', true, 3, 500, true);
        $v->fail();
        return OrderService::setFinalTotal($admin, strtoupper($p['ref']), $total, $reason);
    }

    public static function payment(Request $r, array $p, array $admin): array
    {
        $v = new Validator($r->body);
        $amount = $v->money('amount', true, false);
        $method = $v->str('method', true, 1, 40);
        $note = $v->str('note', false, 0, 255);
        $v->fail();
        $res = OrderService::recordPayment($admin, strtoupper($p['ref']), $amount, $method, $note);
        Logger::info('Payment recorded', ['ref' => $p['ref'], 'admin' => $admin['id']]);
        return $res;
    }

    public static function download(Request $r, array $p, array $admin): never
    {
        $o = self::order($p['ref']);
        $st = Db::pdo()->prepare('SELECT * FROM uploads WHERE upload_id = ? AND order_id = ? AND deleted_at IS NULL');
        $st->execute([(int) $p['id'], $o['order_id']]);
        $f = $st->fetch();
        if (!$f) {
            throw new HttpException(404, 'File not found.');
        }
        Logger::info('Admin downloaded customer file', ['ref' => $o['order_ref'], 'upload' => $f['upload_id'], 'admin' => $admin['id']]);
        UploadService::stream($f);
    }
}
