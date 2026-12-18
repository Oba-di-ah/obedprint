<?php
declare(strict_types=1);

/**
 * Re-creates the schema and sample data in the database named by DB_* (env or backend/.env).
 * DESTROYS ALL DATA in that database. Used by the automated tests; never run against production.
 *   DB_NAME=obedprint_test php backend/tests/reset-db.php
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use ObedPrint\Core\Env;

$name = Env::get('DB_NAME', '');
if ($name === '' || !preg_match('/test/i', $name)) {
    fwrite(STDERR, "Refusing to reset database '$name': its name must contain 'test'.\n");
    exit(1);
}
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), $name),
    Env::get('DB_USER', 'root'), Env::get('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root = dirname(__DIR__, 2);
$pdo->exec(file_get_contents($root . '/database/schema.sql'));
$pdo->exec(file_get_contents($root . '/database/seed.sql'));
echo "Database '$name' reset with sample data.\n";
