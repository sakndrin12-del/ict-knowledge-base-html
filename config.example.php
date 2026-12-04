<?php
declare(strict_types=1);

// ป้องกันการเรียกไฟล์ config โดยตรงผ่าน URL
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

// ===== การเชื่อมต่อฐานข้อมูล MySQL 8+ / 26.10 =====
define('DB_HOST', '127.0.0.1');          // ใช้ 127.0.0.1 หรือ localhost
define('DB_PORT', 3306);                 // พอร์ตมาตรฐานของ MySQL
define('DB_NAME', 'ict_knowledge_base'); // ชื่อฐานข้อมูล
define('DB_USER', 'root');               // ชื่อผู้ใช้ฐานข้อมูล
define('DB_PASS', 'ใส่รหัสผ่านตรงนี้');    // รหัสผ่านฐานข้อมูล MySQL
define('DB_CHARSET', 'utf8mb4');

// ===== URL หลักของระบบ (ห้ามมีเครื่องหมาย / ปิดท้าย) =====
// ตอนรันในเครื่อง: 'http://localhost:8000'
// ตอนขึ้นโฮสต์จริง: แนะนำให้ใช้ HTTPS เสมอ เช่น 'https://www.kkict.net' หรือ 'https://www.kkict.net/kb'
// (เมื่อเปิดผ่าน HTTPS ระบบ PHP Session จะเปิด flag Secure บนคุกกี้อัตโนมัติ)
define('BASE_URL', 'http://localhost:8000');

// ===== ความปลอดภัยและ Session =====
// คำแนะนำก่อนขึ้นเซิร์ฟเวอร์จริง (Production Checklist):
// 1) สร้างค่า VOTER_HASH_SALT แบบสุ่ม 64 ตัวอักษรใหม่ด้วยคำสั่ง:
//    php -r "echo bin2hex(random_bytes(32));"
// 2) ใช้รหัสผ่าน DB_PASS ที่แข็งแรงเฉพาะโฮสต์ และตรวจว่า .htaccess บล็อก config.php, scripts/, backups/ แล้ว
// 3) เปิดใช้งาน HTTPS (SSL/TLS) บนโดเมนจริงเพื่อความปลอดภัยของ Session เจ้าหน้าที่
define('SESSION_NAME', 'kkict_staff_sid');
define('VOTER_HASH_SALT', 'CHANGE_ME_GENERATE_WITH_BIN2HEX_RANDOM_BYTES_32');

// จำกัดการเดารหัสผ่าน (Rate Limit)
define('LOGIN_LIMIT_PER_USER', 10); // สูงสุด 10 ครั้ง / บัญชี
define('LOGIN_LIMIT_PER_IP', 30);   // สูงสุด 30 ครั้ง / IP
define('LOGIN_WINDOW_MINUTES', 15); // ภายในหน้าต่างเวลา 15 นาที

// ===== ข้อกำหนดไฟล์อัปโหลด =====
define('MAX_IMAGE_BYTES', 5 * 1024 * 1024); // รูป JPG/PNG/WebP ไม่เกิน 5 MB ต่อรูป
define('MAX_IMAGE_DIMENSION', 1600);        // ย่อขนาดความกว้าง/สูงภาพอัตโนมัติสูงสุด 1600px ด้วย GD
define('MAX_IMAGES_PER_ARTICLE', 5);        // สูงสุด 5 รูปต่อบทความ
define('MAX_PDF_BYTES', 15 * 1024 * 1024);  // ไฟล์ PDF ไม่เกิน 15 MB
