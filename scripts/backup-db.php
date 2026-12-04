<?php
declare(strict_types=1);

/**
 * scripts/backup-db.php — สคริปต์สำรองฐานข้อมูล MySQL อัตโนมัติ (อนุญาตเฉพาะ CLI เท่านั้น)
 *
 * วิธีใช้งานผ่าน Command Line / Windows Task Scheduler / cron:
 *   php scripts/backup-db.php
 *   php scripts/backup-db.php --keep=12
 *
 * ไฟล์สำรองจะถูกเก็บไว้ที่โฟลเดอร์ backups/ (ไม่อัปโหลดขึ้น Git)
 * และจะลบไฟล์สำรองที่เก่าที่สุดออกอัตโนมัติเมื่อเกินจำนวนที่กำหนด (ค่าเริ่มต้น 8 ไฟล์ล่าสุด)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden: This script can only be executed via CLI.');
}

date_default_timezone_set('Asia/Bangkok');

$rootDir    = dirname(__DIR__);
$configFile = $rootDir . DIRECTORY_SEPARATOR . 'config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "[ERROR] ไม่พบไฟล์ config.php กรุณาคัดลอกจาก config.example.php ก่อน\n");
    exit(1);
}
require_once $configFile;

$keepCount = 8;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--keep=(\d+)$/', $arg, $m)) {
        $keepCount = max(1, min(100, (int) $m[1]));
    }
}

$backupDir = $rootDir . DIRECTORY_SEPARATOR . 'backups';
if (!is_dir($backupDir) && !mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "[ERROR] ไม่สามารถสร้างโฟลเดอร์ backups/ ได้\n");
    exit(1);
}

try {
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        (int) DB_PORT,
        DB_NAME,
        DB_CHARSET
    );
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

    $stamp = date('Ymd-His');
    $outFile = $backupDir . DIRECTORY_SEPARATOR . "kkict-backup-{$stamp}.sql";
    $out = fopen($outFile, 'wb');
    if ($out === false) {
        fwrite(STDERR, "[ERROR] ไม่สามารถเปิดไฟล์สำหรับเขียนสำรองข้อมูลได้: {$outFile}\n");
        exit(1);
    }

    $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $preferredOrder = [
        'categories',
        'admins',
        'articles',
        'article_feedback',
        'article_view_daily',
        'searchlog',
        'guide_requests',
        'sitesetting',
        'login_attempts',
        'audit_logs',
    ];
    $orderedTables = [];
    foreach ($preferredOrder as $t) {
        if (in_array($t, $existingTables, true)) {
            $orderedTables[] = $t;
        }
    }
    foreach ($existingTables as $t) {
        if (!in_array($t, $orderedTables, true)) {
            $orderedTables[] = (string) $t;
        }
    }

    $dbNameEsc = str_replace('`', '``', (string) DB_NAME);
    fwrite($out, "-- =====================================================================\n");
    fwrite($out, "-- KKICT Knowledge Base — Automated CLI MySQL Full Backup\n");
    fwrite($out, "-- Exported at : " . date('Y-m-d H:i:sP') . "\n");
    fwrite($out, "-- =====================================================================\n\n");
    fwrite($out, "SET NAMES utf8mb4;\n");
    fwrite($out, "SET TIME_ZONE = '+07:00';\n");
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\n\n");
    fwrite($out, "CREATE DATABASE IF NOT EXISTS `{$dbNameEsc}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n");
    fwrite($out, "USE `{$dbNameEsc}`;\n\n");

    $totalRows = 0;
    foreach ($orderedTables as $table) {
        $safeTable = str_replace('`', '``', $table);
        $createRow = $pdo->query("SHOW CREATE TABLE `{$safeTable}`")->fetch(PDO::FETCH_NUM);
        if (!$createRow || empty($createRow[1])) {
            continue;
        }

        fwrite($out, "-- ---------------------------------------------------------------------\n");
        fwrite($out, "-- Table structure for table `{$safeTable}`\n");
        fwrite($out, "-- ---------------------------------------------------------------------\n");
        fwrite($out, "DROP TABLE IF EXISTS `{$safeTable}`;\n");
        fwrite($out, $createRow[1] . ";\n\n");

        $stmt = $pdo->query("SELECT * FROM `{$safeTable}`");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $totalRows += count($rows);

        if (!empty($rows)) {
            $cols = array_map(static fn(string $c): string => '`' . str_replace('`', '``', $c) . '`', array_keys($rows[0]));
            $colListSql = implode(', ', $cols);

            foreach (array_chunk($rows, 100) as $chunk) {
                $tupleStrings = [];
                foreach ($chunk as $row) {
                    $vals = [];
                    foreach ($row as $v) {
                        if ($v === null) {
                            $vals[] = 'NULL';
                        } elseif (is_int($v)) {
                            $vals[] = (string) $v;
                        } else {
                            $vals[] = $pdo->quote((string) $v);
                        }
                    }
                    $tupleStrings[] = '(' . implode(', ', $vals) . ')';
                }
                fwrite($out, "INSERT INTO `{$safeTable}` ({$colListSql}) VALUES\n  " . implode(",\n  ", $tupleStrings) . ";\n");
            }
            fwrite($out, "\n");
        }
    }

    fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($out);

    $sizeKb = round(((int) filesize($outFile)) / 1024, 1);

    // หมุนเวียนเก็บเฉพาะไฟล์สำรองล่าสุดตามจำนวน $keepCount
    $files = glob($backupDir . DIRECTORY_SEPARATOR . 'kkict-backup-*.sql') ?: [];
    rsort($files, SORT_STRING);
    $pruned = 0;
    if (count($files) > $keepCount) {
        foreach (array_slice($files, $keepCount) as $oldFile) {
            if (@unlink($oldFile)) {
                $pruned++;
            }
        }
    }

    echo "[SUCCESS] สำรองข้อมูลเรียบร้อย: backups/" . basename($outFile) . " ({$sizeKb} KB, " . count($orderedTables) . " ตาราง, {$totalRows} แถว)\n";
    if ($pruned > 0) {
        echo "[INFO] ลบไฟล์สำรองเก่าเกิน {$keepCount} ชุดออกแล้ว {$pruned} ไฟล์\n";
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "[ERROR] สำรองฐานข้อมูลไม่สำเร็จ: " . $e->getMessage() . "\n");
    exit(1);
}
