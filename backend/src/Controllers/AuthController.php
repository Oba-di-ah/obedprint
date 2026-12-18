<?php
declare(strict_types=1);

namespace ObedPrint\Controllers;

use ObedPrint\Core\Auth;
use ObedPrint\Core\Csrf;
use ObedPrint\Core\Db;
use ObedPrint\Core\HttpException;
use ObedPrint\Core\RateLimiter;
use ObedPrint\Core\Request;
use ObedPrint\Core\ValidationException;
use ObedPrint\Core\Validator;

final class AuthController
{
    private const MAX_FAILS = 5;
    private const WINDOW = 900;
    private const GENERIC = 'The details you entered are incorrect.';

    public static function register(Request $r): array
    {
        $ip = $r->ip();
        $ipKey = RateLimiter::key('register', '-', $ip);
        if (RateLimiter::tooMany($ipKey, 10, 3600)) {
            throw new HttpException(429, 'Too many registrations from this connection. Please try again later.');
        }
        $v = new Validator($r->body);
        $name = $v->str('full_name', true, 2, 120);
        $phone = $v->phone('phone');
        $email = $v->email('email', false);
        $pass = $v->password('password');
        if ($pass !== null && ($r->body['password_confirm'] ?? null) !== $pass) {
            $v->error('password_confirm', 'Passwords do not match.');
        }
        $v->fail();

        $pdo = Db::pdo();
        $errors = [];
        $st = $pdo->prepare('SELECT 1 FROM customers WHERE phone = ?');
        $st->execute([$phone]);
        if ($st->fetchColumn()) {
            $errors['phone'] = 'An account with this phone number already exists.';
        }
        if ($email !== null) {
            $st = $pdo->prepare('SELECT 1 FROM customers WHERE email = ?');
            $st->execute([$email]);
            if ($st->fetchColumn()) {
                $errors['email'] = 'An account with this email already exists.';
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        RateLimiter::hit($ipKey);
        try {
            $pdo->prepare('INSERT INTO customers (full_name, phone, email, password_hash) VALUES (?,?,?,?)')
                ->execute([$name, $phone, $email, Auth::hashPassword($pass)]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                throw new ValidationException(['phone' => 'An account with these details already exists.']);
            }
            throw $e;
        }
        $id = (int) $pdo->lastInsertId();
        Auth::login('customer', $id);
        return ['user' => ['type' => 'customer', 'id' => $id, 'full_name' => $name, 'phone' => $phone, 'email' => $email], 'csrf' => Csrf::token()];
    }

    public static function login(Request $r): array
    {
        $v = new Validator($r->body);
        $ident = $v->str('identifier', true, 3, 190);
        $pass = $v->raw('password');
        if (!is_string($pass) || $pass === '') {
            $v->error('password', 'This field is required.');
        }
        $v->fail();

        $ip = $r->ip();
        $identKey = RateLimiter::key('login', (string) $ident, $ip);
        $ipKey = RateLimiter::key('login-ip', '-', $ip);
        if (RateLimiter::tooMany($identKey, self::MAX_FAILS, self::WINDOW) || RateLimiter::tooMany($ipKey, 30, self::WINDOW)) {
            throw new HttpException(429, 'Too many failed attempts. Please wait 15 minutes and try again.');
        }
        $pdo = Db::pdo();
        if (str_contains((string) $ident, '@')) {
            $st = $pdo->prepare('SELECT customer_id, full_name, phone, email, password_hash, account_status FROM customers WHERE email = ?');
            $st->execute([strtolower((string) $ident)]);
        } else {
            $st = $pdo->prepare('SELECT customer_id, full_name, phone, email, password_hash, account_status FROM customers WHERE phone = ?');
            $st->execute([Validator::normalizePhone((string) $ident) ?? '']);
        }
        $row = $st->fetch();
        $ok = Auth::verify($pass, $row['password_hash'] ?? null) && $row && $row['account_status'] === 'active';
        if (!$ok) {
            RateLimiter::hit($identKey);
            RateLimiter::hit($ipKey);
            throw new HttpException(401, self::GENERIC);
        }
        RateLimiter::clear($identKey);
        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            $pdo->prepare('UPDATE customers SET password_hash = ? WHERE customer_id = ?')->execute([Auth::hashPassword($pass), $row['customer_id']]);
        }
        $pdo->prepare('UPDATE customers SET last_login_at = UTC_TIMESTAMP() WHERE customer_id = ?')->execute([$row['customer_id']]);
        Auth::login('customer', (int) $row['customer_id']);
        return ['user' => ['type' => 'customer', 'id' => (int) $row['customer_id'], 'full_name' => $row['full_name'], 'phone' => $row['phone'], 'email' => $row['email']], 'csrf' => Csrf::token()];
    }

    public static function adminLogin(Request $r): array
    {
        $v = new Validator($r->body);
        $email = $v->email('email', true);
        $pass = $v->raw('password');
        if (!is_string($pass) || $pass === '') {
            $v->error('password', 'This field is required.');
        }
        $v->fail();

        $ip = $r->ip();
        $key = RateLimiter::key('admin-login', (string) $email, $ip);
        $ipKey = RateLimiter::key('admin-login-ip', '-', $ip);
        if (RateLimiter::tooMany($key, self::MAX_FAILS, self::WINDOW) || RateLimiter::tooMany($ipKey, 20, self::WINDOW)) {
            throw new HttpException(429, 'Too many failed attempts. Please wait 15 minutes and try again.');
        }
        $st = Db::pdo()->prepare('SELECT admin_id, full_name, email, password_hash, status FROM admins WHERE email = ?');
        $st->execute([$email]);
        $row = $st->fetch();
        if (!(Auth::verify($pass, $row['password_hash'] ?? null) && $row && $row['status'] === 'active')) {
            RateLimiter::hit($key);
            RateLimiter::hit($ipKey);
            throw new HttpException(401, self::GENERIC);
        }
        RateLimiter::clear($key);
        Db::pdo()->prepare('UPDATE admins SET last_login_at = UTC_TIMESTAMP() WHERE admin_id = ?')->execute([$row['admin_id']]);
        Auth::login('admin', (int) $row['admin_id']);
        return ['user' => ['type' => 'admin', 'id' => (int) $row['admin_id'], 'full_name' => $row['full_name'], 'phone' => null, 'email' => $row['email']], 'csrf' => Csrf::token()];
    }

    public static function logout(Request $r): array
    {
        Auth::logout();
        return ['csrf' => Csrf::token()];
    }

    public static function updateProfile(Request $r, array $p, array $user): array
    {
        $v = new Validator($r->body);
        $name = $v->str('full_name', true, 2, 120);
        $phone = $v->phone('phone');
        $email = $v->email('email', false);
        $v->fail();
        $pdo = Db::pdo();
        $errors = [];
        $st = $pdo->prepare('SELECT 1 FROM customers WHERE phone = ? AND customer_id <> ?');
        $st->execute([$phone, $user['id']]);
        if ($st->fetchColumn()) {
            $errors['phone'] = 'Another account already uses this phone number.';
        }
        if ($email !== null) {
            $st = $pdo->prepare('SELECT 1 FROM customers WHERE email = ? AND customer_id <> ?');
            $st->execute([$email, $user['id']]);
            if ($st->fetchColumn()) {
                $errors['email'] = 'Another account already uses this email.';
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        $pdo->prepare('UPDATE customers SET full_name = ?, phone = ?, email = ? WHERE customer_id = ?')->execute([$name, $phone, $email, $user['id']]);
        return ['user' => ['type' => 'customer', 'id' => (int) $user['id'], 'full_name' => $name, 'phone' => $phone, 'email' => $email]];
    }

    public static function changePassword(Request $r, array $p, array $user): array
    {
        $v = new Validator($r->body);
        $current = $v->raw('current_password');
        $new = $v->password('new_password');
        if ($new !== null && ($r->body['new_password_confirm'] ?? null) !== $new) {
            $v->error('new_password_confirm', 'Passwords do not match.');
        }
        if (!is_string($current) || $current === '') {
            $v->error('current_password', 'This field is required.');
        }
        $v->fail();
        $table = $user['type'] === 'admin' ? ['admins', 'admin_id'] : ['customers', 'customer_id'];
        $st = Db::pdo()->prepare("SELECT password_hash FROM {$table[0]} WHERE {$table[1]} = ?");
        $st->execute([$user['id']]);
        if (!Auth::verify($current, $st->fetchColumn() ?: null)) {
            throw new ValidationException(['current_password' => 'Your current password is incorrect.']);
        }
        if ($user['type'] === 'admin' && mb_strlen($new) < 12) {
            throw new ValidationException(['new_password' => 'Administrator passwords must be at least 12 characters.']);
        }
        Db::pdo()->prepare("UPDATE {$table[0]} SET password_hash = ? WHERE {$table[1]} = ?")->execute([Auth::hashPassword($new), $user['id']]);
        \ObedPrint\Core\Session::regenerate();
        Csrf::rotate();
        return ['changed' => true, 'csrf' => Csrf::token()];
    }
}
