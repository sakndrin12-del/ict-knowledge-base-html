<?php
declare(strict_types=1);

/**
 * scripts/reset-demo-stats.php — สคริปต์ล้างสถิติทดลองก่อนเปิดให้บริการจริง (อนุญาตเฉพาะ CLI เท่านั้น)
 *
 * การใช้งาน:
 *   1) ตรวจสอบผลกระทบก่อน (Dry-Run ไม่แก้ไขข้อมูล):
 *        php scripts/reset-demo-stats.php
 *   2) ยืนยันล้างสถิติทดลองทั้งหมดเพื่อเริ่มนับใหม่ในวันเปิดใช้งานจริง:
 *        php scripts/reset-demo-stats.php --confirm
 *
 * สิ่งที่ถูกรีเซ็ต (เมื่อใส่ --confirm):
 *   - ตั้งค่า articles.view_count = 0 ทุกคู่มือ (ไม่ลบเนื้อหาคู่มือ รูปภาพ หรือ PDF)
 *   - ล้างตาราง article_view_daily, article_feedback, searchlog
 *   - ไม่แตะต้องบัญชีเจ้าหน้าที่ (admins), หมวดหมู่ (categories), คู่มือ (articles) และการตั้งค่า (sitesetting)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden: This script can only be executed via CLI.');
}

$rootDir    = dirname(__DIR__);
$configFile = $rootDir . DIRECTORY_SEPARATOR . 'config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "[ERROR] ไม่พบไฟล์ config.php กรุณาคัดลอกจาก config.example.php ก่อน\n");
    exit(1);
}
require_once $configFile;

$confirmed = in_array('--confirm', array_slice($argv, 1), true);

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

    $totalViews = (int) $pdo->query('SELECT COALESCE(SUM(view_count), 0) FROM articles')->fetchColumn();
    $dailyCount = (int) $pdo->query('SELECT COUNT(*) FROM article_view_daily')->fetchColumn();
    $fbCount    = (int) $pdo->query('SELECT COUNT(*) FROM article_feedback')->fetchColumn();
    $searchCnt  = (int) $pdo->query('SELECT COUNT(*) FROM searchlog')->fetchColumn();

    echo "=== KKICT Knowledge Base — Reset Demo Statistics ===\n";
    echo "ยอดเข้าชมสะสมใน articles       : {$totalViews} ครั้ง\n";
    echo "สถิติรายวัน article_view_daily : {$dailyCount} แถว\n";
    echo "ผลประเมิน article_feedback     : {$fbCount} แถว\n";
    echo "ประวัติค้นหา searchlog         : {$searchCnt} แถว\n";
    echo "-----------------------------------------------------\n";

    if (!$confirmed) {
        echo "[DRY-RUN] ยังไม่ได้ลบหรือเปลี่ยนแปลงข้อมูลใดๆ\n";
        echo "หากพร้อมเปิดให้บริการจริงและต้องการเริ่มนับสถิติจาก 0 ให้รันคำสั่ง:\n";
        echo "  php scripts/reset-demo-stats.php --confirm\n";
        exit(0);
    }

    $pdo->beginTransaction();
    $pdo->exec('UPDATE articles SET view_count = 0');
    $pdo->exec('DELETE FROM article_view_daily');
    $pdo->exec('DELETE FROM article_feedback');
    $pdo->exec('DELETE FROM searchlog');
    $pdo->commit();

    echo "[SUCCESS] รีเซ็ตสถิติทดลองเป็น 0 เรียบร้อยแล้ว (คู่มือ หมวดหมู่ บัญชีเจ้าหน้าที่ และการตั้งค่าทั้งหมดยังคงอยู่ครบ)\n";
    exit(0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "[ERROR] รีเซ็ตสถิติไม่สำเร็จ: " . $e->getMessage() . "\n");
    exit(1);
}
