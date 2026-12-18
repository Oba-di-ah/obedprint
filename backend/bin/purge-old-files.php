<?php
declare(strict_types=1);

/**
 * Deletes uploaded documents for finished (collected/cancelled) orders older than the retention period
 * set in Admin > Settings (file_retention_days). Does nothing while that setting is blank.
 * Schedule it daily (cron / Task Scheduler):  php backend/bin/purge-old-files.php [--dry-run]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
require dirname(__DIR__) . '/src/bootstrap.php';

use ObedPrint\Core\Db;
use ObedPrint\Services\Settings;
use ObedPrint\Services\UploadService;

$days = (int) Settings::get('file_retention_days', '0');
if ($days < 1) {
    echo "No retention period configured (file_retention_days is blank). Nothing deleted.\n";
    exit(0);
}
$dry = in_array('--dry-run', $argv, true);
$cutoff = gmdate('Y-m-d H:i:s', time() - $days * 86400);
$st = Db::pdo()->prepare("SELECT u.upload_id, u.stored_name FROM uploads u JOIN orders o ON o.order_id = u.order_id
    WHERE u.deleted_at IS NULL AND o.status IN ('collected','cancelled') AND o.updated_at < ?");
$st->execute([$cutoff]);
$n = 0;
foreach ($st->fetchAll() as $row) {
    if (!$dry) {
        UploadService::delete($row['stored_name']);
        Db::pdo()->prepare('UPDATE uploads SET deleted_at = UTC_TIMESTAMP() WHERE upload_id = ?')->execute([$row['upload_id']]);
    }
    $n++;
}
echo ($dry ? '[dry run] would delete ' : 'Deleted ') . "$n file(s).\n";
