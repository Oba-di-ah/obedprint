<?php
declare(strict_types=1);

/**
 * Creates (or, with --reset-password, updates) an administrator account.
 *
 *   php backend/bin/create-admin.php --name="Full Name" --email=owner@example.com
 *
 * The password is prompted for (hidden where the terminal allows it). For automation you may set the
 * ADMIN_PASSWORD environment variable instead. Minimum length: 12 characters. No default admin exists.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use ObedPrint\Core\Auth;
use ObedPrint\Core\Db;

$opts = getopt('', ['name:', 'email:', 'reset-password']);
$name = trim((string) ($opts['name'] ?? ''));
$email = strtolower(trim((string) ($opts['email'] ?? '')));
if ($name === '') {
    $name = trim((string) readline('Full name: '));
}
if ($email === '') {
    $email = strtolower(trim((string) readline('Email: ')));
}
if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "A valid name and email are required.\n");
    exit(1);
}

$password = getenv('ADMIN_PASSWORD') ?: '';
if ($password === '') {
    $hide = stripos(PHP_OS, 'WIN') !== 0 && function_exists('shell_exec');
    if ($hide) { shell_exec('stty -echo 2>/dev/null'); }
    $password = (string) readline('Password (min 12 characters): ');
    $again = (string) readline("\nRepeat password: ");
    if ($hide) { shell_exec('stty echo 2>/dev/null'); }
    echo "\n";
    if ($password !== $again) {
        fwrite(STDERR, "Passwords do not match.\n");
        exit(1);
    }
}
if (mb_strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(1);
}

$pdo = Db::pdo();
$st = $pdo->prepare('SELECT admin_id FROM admins WHERE email = ?');
$st->execute([$email]);
$existing = $st->fetchColumn();
if ($existing && !isset($opts['reset-password'])) {
    fwrite(STDERR, "An administrator with this email already exists. Use --reset-password to change the password.\n");
    exit(1);
}
$hash = Auth::hashPassword($password);
if ($existing) {
    $pdo->prepare("UPDATE admins SET password_hash = ?, full_name = ?, status = 'active' WHERE admin_id = ?")->execute([$hash, $name, $existing]);
    echo "Administrator password updated for $email.\n";
} else {
    $pdo->prepare('INSERT INTO admins (full_name, email, password_hash) VALUES (?,?,?)')->execute([$name, $email, $hash]);
    echo "Administrator created: $email\n";
}
