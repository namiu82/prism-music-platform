<?php
declare(strict_types=1);

/**
 * Automatic & Manual MySQL Database Backup Service for PRISM Music.
 * - Prefers C:\xampp\mysql\bin\mysqldump.exe via proc_open().
 * - Automatically falls back to streaming pure-PDO SQL dump (CREATE TABLE + batched INSERT INTO)
 *   so backups always produce a valid non-empty .sql file.
 * - Enforces rotation (`so_ngay_giu_backup`), daily auto-ensure (`ensureDailyBackup`),
 *   and strict basename + realpath validation against Path Traversal.
 */

function prism_backup_dir(): string
{
    $dir = PRISM_ROOT . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents(
            $htaccess,
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        );
    }
    return $dir;
}

function prism_backup_retention_count(PDO $pdo): int
{
    try {
        $stmt = $pdo->prepare("SELECT gia_tri FROM cau_hinh_he_thong WHERE khoa_cau_hinh = 'so_ngay_giu_backup' LIMIT 1");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null && $val !== '') {
            return max(3, min(30, (int)$val));
        }
    } catch (Throwable $e) {
    }
    return 7;
}

function prism_format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
    return $bytes . ' B';
}

function prism_backup_find_mysqldump(): ?string
{
    $candidates = [
        'C:\\xampp\\mysql\\bin\\mysqldump.exe',
        'C:/xampp/mysql/bin/mysqldump.exe',
    ];
    foreach ($candidates as $bin) {
        if (is_file($bin)) {
            return $bin;
        }
    }
    return null;
}

function prism_backup_via_mysqldump(string $filePath): bool
{
    $dumpBin = prism_backup_find_mysqldump();
    if ($dumpBin === null || !function_exists('proc_open')) {
        return false;
    }

    $host = '127.0.0.1';
    $port = 3306;
    $user = 'root';
    $pass = '';
    $dbName = 'prism_subscription_db';

    $args = [
        $dumpBin,
        '--host=' . $host,
        '--port=' . $port,
        '--user=' . $user,
        '--default-character-set=utf8mb4',
        '--single-transaction',
        '--routines',
        '--triggers',
        '--skip-comments',
    ];
    if ($pass !== '') {
        $args[] = '--password=' . $pass;
    }
    $args[] = $dbName;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $filePath, 'wb'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($args, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    if (isset($pipes[2]) && is_resource($pipes[2])) {
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
    }
    $exitCode = proc_close($proc);

    if ($exitCode === 0 && is_file($filePath) && filesize($filePath) > 0) {
        return true;
    }
    if (is_file($filePath)) {
        @unlink($filePath);
    }
    return false;
}

function prism_backup_via_pdo(PDO $pdo, string $filePath): bool
{
    $fp = @fopen($filePath, 'wb');
    if (!$fp) {
        return false;
    }

    try {
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn() ?: 'prism_subscription_db';
        fwrite($fp, "-- PRISM Music Database Backup (PDO Fallback)\n");
        fwrite($fp, "-- Database: `{$dbName}`\n");
        fwrite($fp, "-- Generated: " . date('Y-m-d H:i:s') . "\n\n");
        fwrite($fp, "SET NAMES utf8mb4;\n");
        fwrite($fp, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
        fwrite($fp, "SET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $tRow) {
            $table = (string)$tRow[0];
            $escapedTable = str_replace('`', '``', $table);

            $createRow = $pdo->query("SHOW CREATE TABLE `{$escapedTable}`")->fetch(PDO::FETCH_NUM);
            if (!$createRow || empty($createRow[1])) {
                continue;
            }
            fwrite($fp, "-- Table structure for `{$escapedTable}`\n");
            fwrite($fp, "DROP TABLE IF EXISTS `{$escapedTable}`;\n");
            fwrite($fp, $createRow[1] . ";\n\n");

            $colMeta = $pdo->query("SHOW COLUMNS FROM `{$escapedTable}`")->fetchAll(PDO::FETCH_ASSOC);
            $colNames = array_map(static fn(array $c): string => '`' . str_replace('`', '``', (string)$c['Field']) . '`', $colMeta);
            $colListSql = implode(', ', $colNames);

            $stmt = $pdo->query("SELECT * FROM `{$escapedTable}`");
            $batch = [];
            $batchSize = 200;

            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $vals = [];
                foreach ($row as $val) {
                    if ($val === null) {
                        $vals[] = 'NULL';
                    } elseif (is_int($val) || is_float($val)) {
                        $vals[] = (string)$val;
                    } else {
                        $vals[] = $pdo->quote((string)$val);
                    }
                }
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= $batchSize) {
                    fwrite($fp, "INSERT INTO `{$escapedTable}` ({$colListSql}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if (!empty($batch)) {
                fwrite($fp, "INSERT INTO `{$escapedTable}` ({$colListSql}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            fwrite($fp, "\n");
        }

        fwrite($fp, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($fp);

        if (is_file($filePath) && filesize($filePath) > 0) {
            return true;
        }
        @unlink($filePath);
        return false;
    } catch (Throwable $e) {
        if (is_resource($fp)) {
            fclose($fp);
        }
        if (is_file($filePath)) {
            @unlink($filePath);
        }
        return false;
    }
}

function prism_rotate_backups(int $keepCount): int
{
    $keep = max(3, min(30, $keepCount));
    $list = listDatabaseBackups();
    $deleted = 0;
    if (count($list) <= $keep) {
        return 0;
    }
    $toDelete = array_slice($list, $keep);
    foreach ($toDelete as $item) {
        $path = resolveDatabaseBackupPath($item['filename']);
        if ($path !== null && @unlink($path)) {
            $deleted++;
        }
    }
    return $deleted;
}

/**
 * Executes a full SQL database backup of `prism_subscription_db` into `backups/`
 * and automatically rotates older backup files based on `so_ngay_giu_backup`.
 */
function runDatabaseBackup(PDO $pdo, string $trigger = 'auto'): array
{
    $safeTrigger = ($trigger === 'manual') ? 'manual' : 'auto';
    $dir = prism_backup_dir();
    $timestamp = date('Y-m-d_H-i-s');
    $filename = "prism_backup_{$timestamp}_{$safeTrigger}.sql";
    $filePath = $dir . DIRECTORY_SEPARATOR . $filename;

    // Avoid rare same-second filename collision
    $suffix = 1;
    while (is_file($filePath)) {
        $filename = "prism_backup_{$timestamp}_{$suffix}_{$safeTrigger}.sql";
        $filePath = $dir . DIRECTORY_SEPARATOR . $filename;
        $suffix++;
    }

    $method = 'mysqldump';
    $ok = prism_backup_via_mysqldump($filePath);
    if (!$ok) {
        $method = 'pdo';
        $ok = prism_backup_via_pdo($pdo, $filePath);
    }

    if (!$ok || !is_file($filePath) || (int)filesize($filePath) <= 0) {
        return [
            'ok' => false,
            'error' => 'Không thể xuất tệp sao lưu cơ sở dữ liệu.',
        ];
    }

    $size = (int)filesize($filePath);
    $keepCount = prism_backup_retention_count($pdo);
    $rotated = prism_rotate_backups($keepCount);

    return [
        'ok' => true,
        'filename' => $filename,
        'path' => $filePath,
        'size' => $size,
        'size_fmt' => prism_format_bytes($size),
        'method' => $method,
        'trigger' => $safeTrigger,
        'keep_count' => $keepCount,
        'rotated' => $rotated,
        'created_at' => date('Y-m-d H:i:s'),
    ];
}

/**
 * Lists all .sql backups inside `backups/` sorted newest first.
 */
function listDatabaseBackups(): array
{
    $dir = prism_backup_dir();
    $entries = @scandir($dir);
    if (!is_array($entries)) {
        return [];
    }

    $items = [];
    foreach ($entries as $name) {
        if (!preg_match('/^prism_backup_(\d{4}-\d{2}-\d{2})_(\d{2}-\d{2}-\d{2})(?:_\d+)?_(auto|manual)\.sql$/', $name, $m)) {
            continue;
        }
        $fullPath = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($fullPath)) {
            continue;
        }
        $size = (int)filesize($fullPath);
        $mtime = (int)filemtime($fullPath);
        $datePart = $m[1];
        $timePart = str_replace('-', ':', $m[2]);
        $trigger = $m[3];
        $createdStr = $datePart . ' ' . $timePart;
        $sortTs = strtotime($createdStr) ?: $mtime;

        $items[] = [
            'filename' => $name,
            'date' => $datePart,
            'created_at' => $createdStr,
            'created_fmt' => date('d/m/Y H:i:s', $sortTs),
            'sort_ts' => $sortTs,
            'size' => $size,
            'size_fmt' => prism_format_bytes($size),
            'trigger' => $trigger,
            'trigger_label' => $trigger === 'manual' ? 'Thủ công' : 'Tự động',
        ];
    }

    usort($items, static function (array $a, array $b): int {
        if ($a['sort_ts'] !== $b['sort_ts']) {
            return $b['sort_ts'] <=> $a['sort_ts'];
        }
        return strcmp($b['filename'], $a['filename']);
    });

    return $items;
}

/**
 * Checks whether at least one valid (> 0 bytes) backup file already exists for today,
 * and if not, silently generates today's automatic backup.
 */
function ensureDailyBackup(PDO $pdo): ?array
{
    $today = date('Y-m-d');
    foreach (listDatabaseBackups() as $b) {
        if ($b['date'] === $today && $b['size'] > 0) {
            return null;
        }
    }
    try {
        return runDatabaseBackup($pdo, 'auto');
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Safely resolves a backup filename inside `backups/` (strict basename + regex + realpath check).
 */
function resolveDatabaseBackupPath(string $filename): ?string
{
    $clean = basename(trim($filename));
    if (!preg_match('/^prism_backup_[A-Za-z0-9_\-]+\.sql$/', $clean)) {
        return null;
    }
    $baseDir = realpath(prism_backup_dir());
    if ($baseDir === false) {
        return null;
    }
    $target = realpath($baseDir . DIRECTORY_SEPARATOR . $clean);
    if ($target === false || !is_file($target)) {
        return null;
    }
    $prefix = strtolower(rtrim($baseDir, "\\/") . DIRECTORY_SEPARATOR);
    if (!str_starts_with(strtolower($target), $prefix)) {
        return null;
    }
    return $target;
}

function deleteDatabaseBackup(string $filename): array
{
    $path = resolveDatabaseBackupPath($filename);
    if ($path === null) {
        return ['ok' => false, 'error' => 'Tệp sao lưu không tồn tại hoặc tên tệp không hợp lệ.'];
    }
    if (!@unlink($path) && is_file($path)) {
        return ['ok' => false, 'error' => 'Không thể xóa tệp sao lưu trên máy chủ.'];
    }
    return ['ok' => true, 'filename' => basename($path)];
}
