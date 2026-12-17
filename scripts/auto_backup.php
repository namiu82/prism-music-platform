<?php
declare(strict_types=1);

/**
 * PRISM Music — Automated Daily Database Backup & Student ID Card Privacy Cleanup (CLI)
 * Intended to run via Windows Task Scheduler:
 *   "C:\xampp\php\php.exe" "C:\xampp\htdocs\prism\scripts\auto_backup.php"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden: CLI execution only.\n";
    exit(1);
}

date_default_timezone_set('Asia/Ho_Chi_Minh');

define('PRISM_ROOT', dirname(__DIR__));
define('PRISM_BASE_URL', '/prism');

require_once PRISM_ROOT . '/config/database.php';
require_once PRISM_ROOT . '/includes/helpers.php';
require_once PRISM_ROOT . '/includes/subscription_service.php';
require_once PRISM_ROOT . '/includes/backup_service.php';

$now = date('Y-m-d H:i:s');
echo "[{$now}] PRISM Auto Maintenance Started\n";

try {
    $pdo = db();

    // 1. Automatic Database Backup + Rotation
    $backupRes = runDatabaseBackup($pdo, 'auto');
    if (!empty($backupRes['ok'])) {
        echo sprintf(
            "[%s] [BACKUP OK] File: %s | Size: %s | Method: %s | Kept: %d | Rotated: %d\n",
            date('Y-m-d H:i:s'),
            $backupRes['filename'],
            $backupRes['size_fmt'],
            $backupRes['method'],
            (int)$backupRes['keep_count'],
            (int)$backupRes['rotated']
        );
    } else {
        echo sprintf(
            "[%s] [BACKUP ERROR] %s\n",
            date('Y-m-d H:i:s'),
            (string)($backupRes['error'] ?? 'Unknown error')
        );
        exit(1);
    }

    // 2. Automatic Student ID Card Image Privacy Cleanup
    $cleanRes = cleanupExpiredStudentCardImages($pdo);
    echo sprintf(
        "[%s] [PRIVACY CLEANUP OK] Retention: %d day(s) | Cleaned records: %d | Deleted files: %d\n",
        date('Y-m-d H:i:s'),
        (int)$cleanRes['retention_days'],
        (int)$cleanRes['cleaned_records'],
        (int)$cleanRes['deleted_files']
    );

    echo '[' . date('Y-m-d H:i:s') . "] PRISM Auto Maintenance Finished\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] [FATAL] ' . $e->getMessage() . "\n");
    exit(1);
}
