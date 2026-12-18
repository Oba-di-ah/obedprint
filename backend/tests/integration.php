<?php
declare(strict_types=1);

/**
 * End-to-end tests: starts PHP's built-in server against a THROW-AWAY test database and drives the real API over HTTP.
 *
 *   TEST_DB_NAME=obedprint_test TEST_DB_USER=root TEST_DB_PASS= php backend/tests/integration.php
 *
 * WARNING: the schema is re-imported (all tables dropped!). Use a dedicated empty database, never your real one.
 */
$root = dirname(__DIR__, 2);
$cfg = [
    'DB_HOST' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => getenv('TEST_DB_PORT') ?: '3306',
    'DB_NAME' => getenv('TEST_DB_NAME') ?: 'obedprint_test',
    'DB_USER' => getenv('TEST_DB_USER') ?: 'obed',
    'DB_PASS' => getenv('TEST_DB_PASS') !== false ? getenv('TEST_DB_PASS') : 'obedpass',
];
$port = (int) (getenv('TEST_PORT') ?: 8099);
$base = "http://127.0.0.1:$port/api";
$tmp = sys_get_temp_dir() . '/obedprint_it_' . bin2hex(random_bytes(4));
mkdir($tmp . '/uploads', 0777, true);
mkdir($tmp . '/logs', 0777, true);
$adminPass = 'Correct-Horse-Battery-9';

foreach ($cfg as $k => $v) {
    putenv("$k=$v");
}
putenv("UPLOAD_DIR=$tmp/uploads");
putenv("LOG_DIR=$tmp/logs");
require $root . '/backend/src/bootstrap.php';

use ObedPrint\Core\Db;

// ---- fresh database -----------------------------------------------------------------------------------
$pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['DB_HOST'], $cfg['DB_PORT'], $cfg['DB_NAME']), $cfg['DB_USER'], $cfg['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(file_get_contents($root . '/database/schema.sql'));
$pdo->exec(file_get_contents($root . '/database/seed.sql'));
$db = Db::pdo();

// ---- server -------------------------------------------------------------------------------------------
$env = array_merge($cfg, [
    'PATH' => getenv('PATH'), 'UPLOAD_DIR' => "$tmp/uploads", 'LOG_DIR' => "$tmp/logs",
    'ALLOWED_ORIGINS' => 'https://shop.example.com', 'APP_ENV' => 'test',
]);
$proc = proc_open(['php', '-S', "127.0.0.1:$port", '-t', $root . '/backend/public', '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=25M'],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes, $root, $env);
register_shutdown_function(static function () use ($proc, $tmp) {
    proc_terminate($proc);
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50; $i++) {
    if (@file_get_contents("http://127.0.0.1:$port/api/health")) { break; }
    usleep(100000);
}

// ---- tiny test framework & HTTP client ------------------------------------------------------------------
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n";
}
function section(string $s): void { echo "\n$s\n"; }

final class Client
{
    public string $cookie = '';
    public ?string $csrf = null;
    public array $lastHeaders = [];
    public string $lastRaw = '';

    public function __construct(private string $base) {}

    public function call(string $method, string $path, ?array $json = null, ?array $multipart = null, array $headers = [], bool $withCsrf = true): array
    {
        $ch = curl_init($this->base . $path);
        $h = $headers;
        if ($withCsrf && $this->csrf && $method !== 'GET') { $h[] = 'X-CSRF-Token: ' . $this->csrf; }
        if ($this->cookie) { $h[] = 'Cookie: ' . $this->cookie; }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20]);
        if ($json !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); }
        if ($multipart !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart); }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $head = substr($raw, 0, $hs);
        $body = substr($raw, $hs);
        $this->lastRaw = $body;
        $this->lastHeaders = [];
        foreach (explode("\r\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $this->lastHeaders[strtolower(trim($k))][] = trim($v);
            }
        }
        foreach ($this->lastHeaders['set-cookie'] ?? [] as $sc) {
            if (preg_match('/^(obedprint_sid)=([^;]*)/', $sc, $m)) { $this->cookie = $m[1] . '=' . $m[2]; }
        }
        $data = json_decode($body, true);
        if (is_array($data) && isset($data['data']['csrf'])) { $this->csrf = $data['data']['csrf']; }
        return [$status, $data];
    }

    public function boot(): void { $this->call('GET', '/auth/me'); }
    public function header(string $n): ?string { return $this->lastHeaders[strtolower($n)][0] ?? null; }
}

function d(?array $r): array { return $r['data'] ?? []; }
$pdfBytes = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n" . str_repeat('A', 200);
function upload(string $bytes, string $name, string $mime = 'application/pdf'): CURLFile
{
    $p = tempnam(sys_get_temp_dir(), 'up');
    file_put_contents($p, $bytes);
    return new CURLFile($p, $mime, $name);
}
$printForm = fn (CURLFile $f, array $over = []) => array_merge([
    'service_id' => '1', 'paper_size_id' => '1', 'colour_mode' => 'bw', 'sides' => 'single', 'pages' => '10', 'copies' => '2',
    'finishing_ids' => '1', 'customer_note' => 'Please staple nothing', 'file' => $f,
], $over);

// =======================================================================================================
section('Public API and headers');
$anon = new Client($base);
[$s, $r] = $anon->call('GET', '/health');
check('health endpoint ok and DB reachable', $s === 200 && d($r)['status'] === 'ok');
check('security headers present', $anon->header('x-content-type-options') === 'nosniff' && str_contains((string) $anon->header('cache-control'), 'no-store') && $anon->header('x-frame-options') === 'DENY');
[$s, $r] = $anon->call('GET', '/services');
check('services list returns seeded services with price rules', $s === 200 && count(d($r)['services']) === 2 && count(d($r)['services'][0]['rules']) >= 4);
[$s, $r] = $anon->call('GET', '/products');
check('products list with availability', $s === 200 && count(d($r)) === 5 && array_column(d($r), 'availability', 'product_id')[4] === 'out_of_stock' && array_column(d($r), 'availability', 'product_id')[3] === 'low_stock');
[$s, $r] = $anon->call('GET', '/products?q=ballpoint');
check('product search', $s === 200 && count(d($r)) === 1);
[$s, $r] = $anon->call('GET', "/products?q=%27%20OR%201%3D1%20--");
check('SQL injection string in search is harmless', $s === 200 && count(d($r)) === 0);
[$s, $r] = $anon->call('GET', '/config');
check('public config exposes only public settings', $s === 200 && isset(d($r)['settings']['shop_name']) && !isset(d($r)['settings']['stock_policy']) && !isset(d($r)['settings']['payment_methods']));
[$s, $r] = $anon->call('GET', '/nope');
check('unknown route gives JSON 404', $s === 404 && ($r['ok'] ?? null) === false);
[$s] = $anon->call('PUT', '/services');
check('wrong method gives 405 (after CSRF check passes or 403)', in_array($s, [403, 405], true));
[$s] = $anon->call('GET', '/../../.env');
check('path traversal/.env not served', $s === 404);
$raw = @file_get_contents("http://127.0.0.1:$port/uploads/anything.dat");
check('no public /uploads route', $raw === false || str_contains((string) $raw, '"ok":false') || $raw === '');

section('CSRF and cookies');
[$s, $r] = $anon->call('POST', '/estimate', ['service_id' => 1], null, [], false);
check('POST without CSRF token rejected (403)', $s === 403);
$anon->boot();
$cookieProbe = new Client($base);
$cookieProbe->boot();
check('session cookie is HttpOnly + SameSite=Lax + path /', (bool) preg_grep('/obedprint_sid=.*HttpOnly/i', $cookieProbe->lastHeaders['set-cookie'] ?? []) && (bool) preg_grep('/SameSite=Lax/i', $cookieProbe->lastHeaders['set-cookie'] ?? []) && (bool) preg_grep('/path=\//i', $cookieProbe->lastHeaders['set-cookie'] ?? []));
[$s] = $anon->call('POST', '/estimate', ['service_id' => 1], null, ['X-CSRF-Token: wrong']);
check('POST with wrong CSRF token rejected', $s === 403);

section('Price estimates (server-side)');
$est = ['service_id' => 1, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'pages' => 10, 'copies' => 2, 'finishing_ids' => [1]];
[$s, $r] = $anon->call('POST', '/estimate', $est);
check('estimate: 10 pages x 2 copies x 1.00 + binding 10 x 2 = 40.00', $s === 200 && d($r)['calc']['total'] === '40.00', json_encode($r));
[$s, $r] = $anon->call('POST', '/estimate', ['sides' => 'double'] + $est);
check('estimate: double-sided rule 0.80 -> 16.00 + 20.00 = 36.00', $s === 200 && d($r)['calc']['total'] === '36.00', json_encode($r));
[$s, $r] = $anon->call('POST', '/estimate', ['paper_size_id' => 2, 'colour_mode' => 'colour'] + $est);
check('estimate: unavailable combination rejected (422)', $s === 422);
[$s] = $anon->call('POST', '/estimate', ['pages' => 0] + $est);
check('estimate: zero pages rejected', $s === 422);
[$s] = $anon->call('POST', '/estimate', ['copies' => 5000] + $est);
check('estimate: absurd copies rejected', $s === 422);
[$s] = $anon->call('POST', '/estimate', ['finishing_ids' => [999]] + $est);
check('estimate: unknown finishing rejected', $s === 422);
[$s, $r] = $anon->call('POST', '/estimate', ['total' => '0.01', 'unit_price' => '0.00'] + $est);
check('estimate ignores client-supplied prices', $s === 200 && d($r)['calc']['total'] === '40.00');

// =======================================================================================================
section('Registration, login, logout');
$alice = new Client($base); $alice->boot();
[$s, $r] = $alice->call('POST', '/auth/register', ['full_name' => 'A', 'phone' => 'abc', 'password' => 'short']);
check('register validation errors (422 with field list)', $s === 422 && isset($r['error']['fields']['phone']) && isset($r['error']['fields']['password']));
$sidBefore = $alice->cookie;
[$s, $r] = $alice->call('POST', '/auth/register', ['full_name' => 'Alice <script>', 'phone' => '+220 000 0001', 'email' => 'Alice@Example.com', 'password' => 'alice-password-1', 'password_confirm' => 'alice-password-1']);
check('register succeeds (201) and logs in', $s === 201 && d($r)['user']['type'] === 'customer');
check('session id regenerated on registration/login', $alice->cookie !== $sidBefore);
$hash = $db->query("SELECT password_hash FROM customers WHERE phone = '+2200000001'")->fetchColumn();
check('password stored hashed (not plaintext) and verifiable', $hash !== 'alice-password-1' && password_verify('alice-password-1', $hash));
[$s, $r] = $alice->call('POST', '/auth/register', ['full_name' => 'Dupe', 'phone' => '+2200000001', 'password' => 'another-pass-1', 'password_confirm' => 'another-pass-1']);
check('duplicate phone rejected', $s === 422 && isset($r['error']['fields']['phone']));
[$s, $r] = $alice->call('GET', '/auth/me');
check('/auth/me returns the logged-in customer', d($r)['user']['full_name'] === 'Alice <script>');
[$s] = $alice->call('POST', '/auth/logout');
[$s, $r] = $alice->call('GET', '/auth/me');
check('logout ends the session', d($r)['user'] === null);
[$s, $r] = $alice->call('POST', '/auth/login', ['identifier' => '+2200000001', 'password' => 'wrong-password']);
check('wrong password gives generic 401', $s === 401 && !str_contains(strtolower($r['error']['message']), 'exist'));
[$s] = $alice->call('POST', '/auth/login', ['identifier' => "' OR '1'='1", 'password' => 'x']);
check('SQL injection in login identifier rejected', $s === 401);
[$s, $r] = $alice->call('POST', '/auth/login', ['identifier' => 'alice@example.com', 'password' => 'alice-password-1']);
check('login by email works', $s === 200 && d($r)['user']['phone'] === '+2200000001');
$alice->call('POST', '/auth/logout');
[$s, $r] = $alice->call('POST', '/auth/login', ['identifier' => '+220 000 0001', 'password' => 'alice-password-1']);
check('login by phone (formatted) works', $s === 200);

$brute = new Client($base); $brute->boot();
$codes = [];
for ($i = 0; $i < 7; $i++) { [$c] = $brute->call('POST', '/auth/login', ['identifier' => 'victim@example.com', 'password' => 'bad' . $i]); $codes[] = $c; }
check('brute force throttled with 429 after 5 failures', array_slice($codes, 0, 5) === [401, 401, 401, 401, 401] && $codes[5] === 429, implode(',', $codes));

$bob = new Client($base); $bob->boot();
[$s] = $bob->call('POST', '/auth/register', ['full_name' => 'Bob', 'phone' => '+2200000002', 'password' => 'bob-password-22', 'password_confirm' => 'bob-password-22']);
check('second customer registered', $s === 201);

// =======================================================================================================
section('Printing order with document upload');
[$s] = (new Client($base))->call('POST', '/orders/print', null, ['x' => 'y']);
check('anonymous cannot submit orders (403 CSRF/401)', in_array($s, [401, 403], true));
[$s, $r] = $alice->call('POST', '/orders/print', null, $printForm(upload($pdfBytes, 'thesis.pdf')));
check('print order created (201) with reference', $s === 201 && preg_match('/^OP-[A-Z2-9]{4}-[A-Z2-9]{4}$/', d($r)['order_ref'] ?? '') === 1, json_encode($r));
$ref1 = d($r)['order_ref'];
check('server-calculated estimate stored (40.00)', d($r)['estimated_total'] === '40.00');
$row = $db->query("SELECT * FROM uploads u JOIN orders o USING(order_id) WHERE o.order_ref = " . $db->quote($ref1))->fetch();
check('stored filename is random and unrelated to original', (bool) preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.dat$#', $row['stored_name']) && $row['original_name'] === 'thesis.pdf');
check('file exists in private storage, not under web root', is_file("$tmp/uploads/{$row['stored_name']}") && !str_contains("$tmp/uploads", '/backend/public'));
check('no stray files inside public dir', !glob($root . '/backend/public/*.dat'));
[$s, $r] = $alice->call('GET', "/orders/$ref1");
check('order detail shows items, file, history', $s === 200 && count(d($r)['items']) === 2 && count(d($r)['files']) === 1 && d($r)['history'][0]['new_status'] === 'pending_review');
check('customer detail hides staff names', !isset(d($r)['history'][0]['changed_by']) && !isset(d($r)['payments']));
$fileId = d($r)['files'][0]['upload_id'];
[$s] = $alice->call('GET', "/orders/$ref1/files/$fileId");
check('owner can download own file, forced attachment + nosniff', $s === 200 && $alice->lastRaw === $pdfBytes && str_contains((string) $alice->header('content-disposition'), 'attachment') && $alice->header('x-content-type-options') === 'nosniff');
[$s, $r] = $alice->call('GET', '/orders');
check('order history lists the order', $s === 200 && count(d($r)) === 1 && d($r)[0]['order_ref'] === $ref1);

section('Upload validation');
foreach ([
    ['php script named .php', upload("<?php echo 1;", 'evil.php'), 'file'],
    ['php disguised as .pdf', upload("<?php system(\$_GET['c']);", 'evil.pdf'), 'file'],
    ['double extension', upload($pdfBytes, 'evil.php.pdf'), 'file'],
    ['text disguised as png', upload('plain text', 'pic.png', 'image/png'), 'file'],
    ['executable', upload('MZ' . str_repeat("\0", 50), 'setup.exe'), 'file'],
    ['empty file', upload('', 'empty.pdf'), 'file'],
] as [$name, $f, $field]) {
    [$s, $r] = $alice->call('POST', '/orders/print', null, $printForm($f));
    check("rejected: $name", $s === 422 && isset($r['error']['fields'][$field]), "status $s " . json_encode($r['error'] ?? null));
}
[$s, $r] = $alice->call('POST', '/orders/print', null, array_diff_key($printForm(upload($pdfBytes, 'a.pdf')), ['file' => 1]));
check('missing file rejected', $s === 422 && isset($r['error']['fields']['file']));
$before = (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
[$s] = $alice->call('POST', '/orders/print', null, $printForm(upload($pdfBytes, 'a.pdf'), ['colour_mode' => 'colour', 'paper_size_id' => '2']));
check('invalid print spec rejected and no order/file left behind', $s === 422 && (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn() === $before);
$filesBefore = count(glob("$tmp/uploads/*/*/*.dat"));
$admin0 = null;
check('only the valid upload is on disk so far', $filesBefore === 1, (string) $filesBefore);

// =======================================================================================================
section('Stationery cart, stock validation and orders');
$cart = fn (array $items) => ['items' => $items, 'customer_note' => 'Collect Friday'];
[$s, $r] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 3, 'quantity' => 4]]));
check('quantity above stock rejected', $s === 422 && str_contains($r['error']['message'], 'Not enough stock'));
[$s] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 4, 'quantity' => 1]]));
check('out-of-stock product rejected', $s === 422);
[$s] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 99, 'quantity' => 1]]));
check('unknown product rejected', $s === 422);
[$s] = $alice->call('POST', '/orders/stationery', $cart([]));
check('empty cart rejected', $s === 422);
[$s] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 1, 'quantity' => -3]]));
check('negative quantity rejected', $s === 422);
[$s] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 1, 'quantity' => 3], ['product_id' => 1, 'quantity' => 40]]));
check('duplicate lines are summed before stock check', $s === 422);
[$s, $r] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 1, 'quantity' => 5], ['product_id' => 2, 'quantity' => 2]]));
check('stationery order created, total from server prices = 85.00', $s === 201 && d($r)['estimated_total'] === '85.00', json_encode($r));
$ref2 = d($r)['order_ref'];
$stock = fn (int $id) => (int) $db->query("SELECT stock_qty FROM products WHERE product_id = $id")->fetchColumn();
check('stock deducted on submission (default policy)', $stock(1) === 35 && $stock(2) === 98);
check('stock movements logged', (int) $db->query("SELECT COUNT(*) FROM stock_movements WHERE movement_type = 'order_commit'")->fetchColumn() === 2);

// =======================================================================================================
section('Customer data isolation and role separation');
[$s] = $bob->call('GET', "/orders/$ref1");
check("another customer cannot read Alice's order (404)", $s === 404);
[$s] = $bob->call('GET', "/orders/$ref1/files/$fileId");
check("another customer cannot download Alice's file (404)", $s === 404);
[$s, $r] = $bob->call('GET', '/orders');
check("Bob's order history is empty", $s === 200 && d($r) === []);
[$s] = (new Client($base))->call('GET', '/orders');
check('anonymous order list requires login (401)', $s === 401);
foreach (['/admin/dashboard', '/admin/orders', "/admin/orders/$ref1", "/admin/orders/$ref1/files/$fileId", '/admin/settings', '/admin/products'] as $p) {
    [$s] = $alice->call('GET', $p);
    if ($s !== 403) { check("customer blocked from $p", false, "status $s"); }
}
check('customer blocked (403) from all tested admin GET endpoints', true);
[$s] = $alice->call('POST', "/admin/orders/$ref1/status", ['status' => 'confirmed']);
check('customer cannot change order status (403)', $s === 403);
[$s] = $alice->call('POST', "/admin/orders/$ref1/payments", ['amount' => '10', 'method' => 'Cash']);
check('customer cannot record payments (403)', $s === 403);
[$s] = $alice->call('POST', '/auth/admin-login', ['email' => 'alice@example.com', 'password' => 'alice-password-1']);
check('customer credentials do not work on admin login', $s === 401);
$noAdminSession = new Client($base); $noAdminSession->boot();
[$s] = $noAdminSession->call('GET', '/admin/dashboard');
check('anonymous blocked from admin (401)', $s === 401);

// =======================================================================================================
section('Administrator creation (CLI) and login');
$cmd = fn (string $args, string $pw) => (function () use ($root, $args, $pw, $cfg) {
    $env = array_merge($_SERVER, $cfg, ['ADMIN_PASSWORD' => $pw]);
    $p = proc_open('php ' . escapeshellarg($root . '/backend/bin/create-admin.php') . ' ' . $args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, array_map('strval', array_filter($env, 'is_scalar')));
    $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]);
    return [proc_close($p), $out];
})();
[$code] = $cmd('--name="Short Pw" --email=short@example.com', 'tooshort');
check('create-admin refuses short passwords', $code !== 0 && !$db->query("SELECT 1 FROM admins WHERE email='short@example.com'")->fetchColumn());
[$code, $out] = $cmd('--name="Shop Owner" --email=owner@example.com', $adminPass);
check('create-admin creates an administrator', $code === 0 && str_contains($out, 'created'), $out);
$ah = $db->query("SELECT password_hash FROM admins WHERE email='owner@example.com'")->fetchColumn();
check('admin password stored hashed', $ah !== $adminPass && password_verify($adminPass, $ah));
[$code] = $cmd('--name="Shop Owner" --email=owner@example.com', $adminPass);
check('create-admin will not silently overwrite an existing admin', $code !== 0);
$adm = new Client($base); $adm->boot();
[$s] = $adm->call('POST', '/auth/admin-login', ['email' => 'owner@example.com', 'password' => 'wrong']);
check('admin wrong password rejected', $s === 401);
$sid = $adm->cookie;
[$s, $r] = $adm->call('POST', '/auth/admin-login', ['email' => 'owner@example.com', 'password' => $adminPass]);
check('admin login succeeds, session id rotated', $s === 200 && d($r)['user']['type'] === 'admin' && $adm->cookie !== $sid);
[$s] = $adm->call('POST', '/orders/stationery', ['items' => [['product_id' => 1, 'quantity' => 1]]]);
check('admin session cannot place customer orders (403)', $s === 403);

// =======================================================================================================
section('Admin order management');
[$s, $r] = $adm->call('GET', '/admin/dashboard');
check('dashboard shows pending orders and low stock', $s === 200 && d($r)['counts']['pending_review'] === 2 && count(d($r)['low_stock']) >= 2, json_encode(d($r)['counts'] ?? null));
[$s, $r] = $adm->call('GET', '/admin/orders?status=pending_review');
check('order list with status filter', $s === 200 && d($r)['total'] === 2);
[$s, $r] = $adm->call('GET', '/admin/orders?q=' . urlencode('Alice'));
check('order search by customer name', $s === 200 && d($r)['total'] === 2);
[$s, $r] = $adm->call('GET', '/admin/orders?q=' . urlencode(substr($ref1, 3, 4)));
check('order search by reference fragment', $s === 200 && d($r)['total'] >= 1);
[$s, $r] = $adm->call('GET', '/admin/orders?status=bogus');
check('bad status filter rejected', $s === 422);
[$s, $r] = $adm->call('GET', "/admin/orders/$ref1");
check('admin order detail includes customer and file', $s === 200 && d($r)['customer']['full_name'] === 'Alice <script>' && count(d($r)['files']) === 1);
[$s] = $adm->call('GET', "/admin/orders/$ref1/files/$fileId");
check('admin can securely download the customer document', $s === 200 && $adm->lastRaw === $pdfBytes);
[$s] = $adm->call('GET', '/admin/orders/OP-NOPE-0000');
check('unknown order 404', $s === 404);

[$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => 'processing']);
check('illegal status jump rejected (409)', $s === 409);
[$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => 'banana']);
check('unknown status rejected (422)', $s === 422);
[$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => 'confirmed', 'note' => 'Looks fine']);
check('confirm order', $s === 200);
foreach (['processing', 'ready_for_collection'] as $st) {
    [$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => $st]);
    check("status -> $st", $s === 200);
}
[$s, $r] = $alice->call('GET', "/orders/$ref1");
check('customer sees updated status and history', d($r)['status'] === 'ready_for_collection' && count(d($r)['history']) === 4);

section('Manual payments and price adjustments');
[$s, $r] = $adm->call('POST', "/admin/orders/$ref1/payments", ['amount' => '15.00', 'method' => 'Cash']);
check('partial payment recorded', $s === 201 && d($r)['payment_status'] === 'partial' && d($r)['balance'] === '25.00', json_encode($r));
[$s] = $adm->call('POST', "/admin/orders/$ref1/payments", ['amount' => '30.00', 'method' => 'Cash']);
check('overpayment rejected (409)', $s === 409);
[$s] = $adm->call('POST', "/admin/orders/$ref1/payments", ['amount' => '5', 'method' => 'Bitcoin']);
check('unknown payment method rejected', $s === 422);
[$s] = $adm->call('POST', "/admin/orders/$ref1/payments", ['amount' => '-5', 'method' => 'Cash']);
check('negative payment rejected', $s === 422);
[$s] = $adm->call('POST', "/admin/orders/$ref1/final-total", ['final_total' => '50.00']);
check('final price change requires a reason', $s === 422);
[$s] = $adm->call('POST', "/admin/orders/$ref1/final-total", ['final_total' => '10.00', 'reason' => 'Too low']);
check('final total below amount already paid rejected', $s === 409);
[$s] = $adm->call('POST', "/admin/orders/$ref1/final-total", ['final_total' => '50.00', 'reason' => 'Extra pages found after checking document']);
check('final price changed with reason', $s === 200);
[$s, $r] = $alice->call('GET', "/orders/$ref1");
check('customer sees the price change and reason', d($r)['final_total'] === '50.00' && count(d($r)['price_changes']) === 1 && d($r)['balance'] === '35.00');
[$s, $r] = $adm->call('POST', "/admin/orders/$ref1/payments", ['amount' => '35.00', 'method' => 'Other', 'note' => 'Balance']);
check('final payment marks order paid', $s === 201 && d($r)['payment_status'] === 'paid');
[$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => 'collected']);
check('order marked collected', $s === 200 && $db->query("SELECT collected_at FROM orders WHERE order_ref=" . $db->quote($ref1))->fetchColumn() !== null);
[$s] = $adm->call('POST', "/admin/orders/$ref1/status", ['status' => 'processing']);
check('collected orders are final (409)', $s === 409);
[$s] = $adm->call('POST', "/admin/orders/$ref1/final-total", ['final_total' => '60', 'reason' => 'Late change']);
check('price of collected order cannot change', $s === 409);

section('Cancellation restores stock');
[$s] = $adm->call('POST', "/admin/orders/$ref2/status", ['status' => 'cancelled']);
check('cancellation requires a reason', $s === 422);
[$s] = $adm->call('POST', "/admin/orders/$ref2/status", ['status' => 'cancelled', 'note' => 'Customer request']);
check('order cancelled', $s === 200);
check('reserved stock released (40 / 100)', $stock(1) === 40 && $stock(2) === 100, $stock(1) . '/' . $stock(2));
[$s] = $adm->call('POST', "/admin/orders/$ref2/payments", ['amount' => '5', 'method' => 'Cash']);
check('no payments on cancelled orders', $s === 409);

section('Stock policy: deduct on confirmation');
[$s] = $adm->call('PUT', '/admin/settings', ['settings' => ['stock_policy' => 'sometime']]);
check('invalid setting value rejected', $s === 422);
[$s] = $adm->call('PUT', '/admin/settings', ['settings' => ['stock_policy' => 'confirmation']]);
check('stock policy changed to confirmation', $s === 200);
[$s, $r] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 1, 'quantity' => 2]]));
$ref3 = d($r)['order_ref'];
check('order accepted without deducting stock', $s === 201 && $stock(1) === 40);
[$s] = $adm->call('POST', "/admin/orders/$ref3/status", ['status' => 'confirmed']);
check('confirmation deducts stock', $s === 200 && $stock(1) === 38);
[$s] = $adm->call('POST', "/admin/orders/$ref3/status", ['status' => 'cancelled', 'note' => 'Changed mind']);
check('cancel after confirmation returns stock', $s === 200 && $stock(1) === 40);
$db->exec("UPDATE products SET stock_qty = 1 WHERE product_id = 1");
[$s, $r] = $alice->call('POST', '/orders/stationery', $cart([['product_id' => 1, 'quantity' => 1]]));
$ref4 = d($r)['order_ref'];
$db->exec("UPDATE products SET stock_qty = 0 WHERE product_id = 1");
[$s, $r] = $adm->call('POST', "/admin/orders/$ref4/status", ['status' => 'confirmed']);
check('cannot confirm when stock ran out meanwhile (409)', $s === 409 && $stock(1) === 0);
$db->exec("UPDATE products SET stock_qty = 40 WHERE product_id = 1");
$adm->call('PUT', '/admin/settings', ['settings' => ['stock_policy' => 'submission']]);

// =======================================================================================================
section('Catalogue management (services, pricing, products, stock, settings)');
[$s, $r] = $adm->call('POST', '/admin/services', ['service_name' => 'Test Service', 'category' => 'special', 'description' => 'x', 'sort_order' => 9]);
$svc = d($r)['service_id'] ?? 0;
check('service created', $s === 201 && $svc > 0);
[$s, $r] = $adm->call('POST', '/admin/price-rules', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'price_basis' => 'page', 'unit_price' => '2.50', 'min_charge' => '0']);
check('price rule created', $s === 201);
[$s] = $adm->call('POST', '/admin/price-rules', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'price_basis' => 'page', 'unit_price' => '3.00']);
check('duplicate price rule rejected', $s === 422);
[$s] = $adm->call('POST', '/admin/price-rules', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'colour', 'sides' => 'single', 'price_basis' => 'page', 'unit_price' => 'abc']);
check('invalid price rejected', $s === 422);
[$s, $r] = $anon->call('POST', '/estimate', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'pages' => 3, 'copies' => 1]);
check('new price rule is used immediately (3 x 2.50 = 7.50)', $s === 200 && d($r)['calc']['total'] === '7.50', json_encode($r));
$rid = $db->query("SELECT price_id FROM price_rules WHERE service_id = $svc")->fetchColumn();
$adm->call('PUT', "/admin/price-rules/$rid", ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'price_basis' => 'page', 'unit_price' => '4.00', 'min_charge' => '10.00', 'active' => true]);
[$s, $r] = $anon->call('POST', '/estimate', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'pages' => 3, 'copies' => 1]);
check('edited rule + minimum charge applied (3 x 4.00 = 12.00 >= 10.00)', d($r)['calc']['total'] === '12.00');
$adm->call('PUT', "/admin/services/$svc", ['service_name' => 'Test Service', 'category' => 'special', 'active' => false]);
[$s, $r] = $anon->call('GET', '/services');
check('deactivated service hidden from public list', count(d($r)['services']) === 2);
[$s] = $anon->call('POST', '/estimate', ['service_id' => $svc, 'paper_size_id' => 1, 'colour_mode' => 'bw', 'sides' => 'single', 'pages' => 3, 'copies' => 1]);
check('deactivated service cannot be priced/ordered', $s === 422);
[$s, $r] = $adm->call('POST', '/admin/finishing', ['name' => 'Test finishing', 'charge_type' => 'per_order', 'charge' => '1.50']);
check('finishing option created', $s === 201);
[$s, $r] = $adm->call('POST', '/admin/products', ['product_name' => 'Test Stapler', 'sku' => 'T-1', 'unit_price' => '20.00', 'stock_qty' => 10, 'category_id' => 1]);
$pid = d($r)['product_id'] ?? 0;
check('product created with opening stock', $s === 201 && $stock($pid) === 10);
[$s] = $adm->call('POST', '/admin/products', ['product_name' => 'Other', 'sku' => 'T-1', 'unit_price' => '1.00']);
check('duplicate SKU rejected', $s === 422);
[$s] = $adm->call('POST', '/admin/products', ['product_name' => 'Evil', 'unit_price' => '1.00', 'image_url' => 'javascript:alert(1)']);
check('javascript: image URL rejected', $s === 422);
[$s] = $adm->call('POST', "/admin/products/$pid/stock", ['movement_type' => 'adjustment', 'quantity' => -11, 'reason' => 'Miscount']);
check('stock cannot go negative', $s === 422 && $stock($pid) === 10);
[$s] = $adm->call('POST', "/admin/products/$pid/stock", ['movement_type' => 'adjustment', 'quantity' => -2]);
check('adjustment requires a reason', $s === 422);
[$s, $r] = $adm->call('POST', "/admin/products/$pid/stock", ['movement_type' => 'restock', 'quantity' => 5, 'reason' => 'Delivery']);
check('restock increases stock', $s === 200 && $stock($pid) === 15);
[$s, $r] = $adm->call('GET', "/admin/products/$pid/stock");
check('stock history recorded', $s === 200 && count(d($r)) === 2);
[$s] = $adm->call('PUT', '/admin/settings', ['settings' => ['max_upload_mb' => '0']]);
check('settings validation (upload size)', $s === 422);
[$s] = $adm->call('PUT', '/admin/settings', ['settings' => ['allowed_extensions' => 'pdf,exe']]);
check('settings validation (cannot allow executables)', $s === 422);
[$s] = $adm->call('PUT', '/admin/settings', ['settings' => ['not_a_setting' => 'x']]);
check('unknown settings rejected', $s === 422);
$adm->call('PUT', '/admin/settings', ['settings' => ['max_upload_mb' => '1', 'shop_phone' => '+220 111 1111']]);
[$s, $r] = $anon->call('GET', '/config');
check('configurable business info is served publicly', d($r)['settings']['shop_phone'] === '+220 111 1111' && d($r)['max_upload_bytes'] === 1048576);
[$s, $r] = $alice->call('POST', '/orders/print', null, $printForm(upload("%PDF-1.4\n" . str_repeat('B', 1500000), 'big.pdf')));
check('configured upload limit enforced (1 MB)', $s === 422 && isset($r['error']['fields']['file']), "status $s");
$adm->call('PUT', '/admin/settings', ['settings' => ['max_upload_mb' => '5']]);

// =======================================================================================================
section('Reports');
[$s, $r] = $adm->call('GET', '/admin/reports');
$rep = d($r);
check('report: payments received = 50.00', $s === 200 && $rep['payments_received'] === '50.00', json_encode($rep['payments_received'] ?? null));
check('report: order counts by status', $rep['orders_by_status']['collected'] === 1 && $rep['orders_by_status']['cancelled'] >= 2, json_encode($rep['orders_by_status'] ?? null));
check('report: order value excludes cancelled (collected 50.00 + pending)', is_numeric($rep['order_value_excl_cancelled']) && (float) $rep['order_value_excl_cancelled'] >= 50.0);
check('report: top services and products present', count($rep['top_services']) >= 1);
[$s] = $adm->call('GET', '/admin/reports?from=2026-13-45');
check('report: invalid date rejected', $s === 422);
[$s] = $adm->call('GET', '/admin/reports?from=2020-01-01&to=2026-01-01');
check('report: oversize range rejected', $s === 422);

// =======================================================================================================
section('CORS and origin checks');
[$s] = $alice->call('POST', '/estimate', $est, null, ['Origin: https://evil.example']);
check('state-changing request from unlisted origin rejected (403)', $s === 403);
[$s] = $alice->call('POST', '/estimate', $est, null, ['Origin: https://shop.example.com']);
check('listed origin accepted', $s === 200 && $alice->header('access-control-allow-origin') === 'https://shop.example.com' && $alice->header('access-control-allow-credentials') === 'true');
[$s] = $alice->call('GET', '/services', null, null, ['Origin: https://evil.example']);
check('unlisted origin gets no CORS headers', $alice->header('access-control-allow-origin') === null);
[$s] = $alice->call('OPTIONS', '/orders', null, null, ['Origin: https://shop.example.com', 'Access-Control-Request-Method: POST']);
check('preflight for listed origin returns 204', $s === 204);

section('Logout, password change, retention script');
[$s] = $alice->call('POST', '/account/password', ['current_password' => 'wrong', 'new_password' => 'new-password-77', 'new_password_confirm' => 'new-password-77']);
check('password change needs correct current password', $s === 422);
[$s] = $alice->call('POST', '/account/password', ['current_password' => 'alice-password-1', 'new_password' => 'new-password-77', 'new_password_confirm' => 'new-password-77']);
check('password changed', $s === 200);
$alice->call('POST', '/auth/logout');
[$s] = $alice->call('POST', '/auth/login', ['identifier' => '+2200000001', 'password' => 'alice-password-1']);
check('old password no longer works', $s === 401);
[$s] = $alice->call('POST', '/auth/login', ['identifier' => '+2200000001', 'password' => 'new-password-77']);
check('new password works', $s === 200);
$alice->call('POST', '/auth/logout');
[$s] = $alice->call('GET', "/orders/$ref1");
check('after logout orders are inaccessible again (401)', $s === 401);
[$s] = $adm->call('PUT', '/account/profile', ['full_name' => 'x', 'phone' => '+2200000009']);
check('admin cannot use customer profile endpoint (403)', $s === 403);
$p = proc_open('php ' . escapeshellarg($root . '/backend/bin/purge-old-files.php'), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, null, array_map('strval', array_filter(array_merge($_SERVER, $cfg), 'is_scalar')));
$out = stream_get_contents($pp[1]); proc_close($p);
check('retention script does nothing while unset (files preserved)', str_contains($out, 'Nothing deleted') && is_file("$tmp/uploads/{$row['stored_name']}"), $out);
check('sessions are stored in the database', (int) $db->query('SELECT COUNT(*) FROM sessions')->fetchColumn() > 0);
check('no PHP errors leaked to responses (server log has no warnings/fatals)', !preg_match('/(Fatal error|Warning:|Notice:|Deprecated:)/', (string) @file_get_contents("$tmp/server.log")), substr((string) @file_get_contents("$tmp/server.log"), 0, 400));
$logs = glob("$tmp/logs/*.log");
check('application log written for events', $logs && str_contains((string) file_get_contents($logs[0]), 'Print order created'));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
