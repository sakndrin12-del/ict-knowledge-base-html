<?php
declare(strict_types=1);

/**
 * scripts/start-server.php — ตัวช่วยรันเซิร์ฟเวอร์ PHP แบบเปิดให้เครื่องอื่นใน Wi-Fi / LAN เดียวกันเข้าใช้งานได้
 *
 * วิธีใช้งานผ่าน Terminal / PowerShell:
 *   php scripts/start-server.php                  (รันพอร์ต 8000 บน 0.0.0.0)
 *   php scripts/start-server.php 8080             (เปลี่ยนพอร์ต เช่น 8080)
 *   php scripts/start-server.php --open-firewall  (เพิ่มกฎ Windows Firewall พอร์ต 8000 อัตโนมัติแล้วรันทันที)
 *   php scripts/start-server.php --close-firewall (ลบกฎ Windows Firewall ของโปรเจกต์ออก)
 *   php scripts/start-server.php --check-only     (ตรวจ IP และสถานะ Firewall โดยยังไม่รันเซิร์ฟเวอร์)
 *
 * หรือดับเบิลคลิกไฟล์ scripts/start-server.bat ได้ทันที
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden: This script can only be executed via CLI.');
}

$isWindows = DIRECTORY_SEPARATOR === '\\';
if ($isWindows && function_exists('sapi_windows_cp_set')) {
    @sapi_windows_cp_set(65001);
}

$rootDir = dirname(__DIR__);
$routerFile = $rootDir . DIRECTORY_SEPARATOR . 'router.php';
if (!is_file($routerFile)) {
    fwrite(STDERR, "[ERROR] ไม่พบไฟล์ router.php ในโฟลเดอร์โปรเจกต์: {$rootDir}\n");
    exit(1);
}

// อ่านพารามิเตอร์จากบรรทัดคำสั่ง
$port = 8000;
$openFirewall = false;
$closeFirewall = false;
$checkOnly = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--open-firewall') {
        $openFirewall = true;
    } elseif ($arg === '--close-firewall') {
        $closeFirewall = true;
    } elseif ($arg === '--check-only') {
        $checkOnly = true;
    } elseif ($arg === '-h' || $arg === '--help') {
        echo "วิธีใช้งาน: php scripts/start-server.php [PORT] [--open-firewall | --close-firewall | --check-only]\n";
        echo "ตัวอย่าง:\n";
        echo "  php scripts/start-server.php                  # รันเซิร์ฟเวอร์ LAN พอร์ต 8000\n";
        echo "  php scripts/start-server.php 8080             # รันเซิร์ฟเวอร์ LAN พอร์ต 8080\n";
        echo "  php scripts/start-server.php --open-firewall  # เปิดพอร์ต Windows Firewall แล้วรันเซิร์ฟเวอร์\n";
        echo "  php scripts/start-server.php --close-firewall # ลบกฎ Windows Firewall ออก\n";
        exit(0);
    } elseif (ctype_digit($arg)) {
        $candidate = (int) $arg;
        if ($candidate >= 1024 && $candidate <= 65535) {
            $port = $candidate;
        } else {
            fwrite(STDERR, "[ERROR] พอร์ตต้องอยู่ระหว่าง 1024 ถึง 65535\n");
            exit(1);
        }
    }
}

/**
 * ตรวจหาหมายเลข IPv4 ในเครือข่าย Wi-Fi / LAN ของเครื่องนี้ (เรียง Wi-Fi ขึ้นก่อน)
 *
 * @return array<int, array{ip: string, adapter: string, priority: int}>
 */
function detectLanIpv4Addresses(bool $isWindows): array
{
    $found = [];

    if ($isWindows) {
        $output = [];
        @exec('ipconfig', $output);
        $currentAdapter = 'Network';
        foreach ($output as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (!str_starts_with($line, ' ') && str_ends_with($trimmed, ':')) {
                $currentAdapter = rtrim($trimmed, ':');
                continue;
            }
            if (stripos($trimmed, 'IPv4') !== false && preg_match('/:\s*(\d{1,3}(?:\.\d{1,3}){3})\b/', $trimmed, $m)) {
                $ip = $m[1];
                if ($ip === '127.0.0.1' || str_starts_with($ip, '169.254.')) {
                    continue;
                }
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    continue;
                }
                $adapterLower = strtolower($currentAdapter);
                $isVirtual = str_contains($adapterLower, 'vethernet')
                    || str_contains($adapterLower, 'wsl')
                    || str_contains($adapterLower, 'virtual')
                    || str_contains($adapterLower, 'vmware')
                    || str_contains($adapterLower, 'hyper-v')
                    || str_contains($adapterLower, 'loopback');
                $isWifi = str_contains($adapterLower, 'wi-fi')
                    || str_contains($adapterLower, 'wifi')
                    || str_contains($adapterLower, 'wireless')
                    || str_contains($adapterLower, 'wlan');

                $priority = $isVirtual ? 90 : ($isWifi ? 10 : 20);
                $found[$ip] = [
                    'ip'       => $ip,
                    'adapter'  => $currentAdapter,
                    'priority' => $priority,
                ];
            }
        }
    }

    // Fallback สำหรับ Linux/macOS หรือกรณี ipconfig ไม่แสดงผล
    if (empty($found)) {
        $sock = @stream_socket_client('udp://192.168.1.1:53', $errno, $errstr, 1);
        if ($sock !== false) {
            $localName = @stream_socket_get_name($sock, false);
            fclose($sock);
            if (is_string($localName) && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):/', $localName, $m)) {
                $ip = $m[1];
                if ($ip !== '127.0.0.1' && !str_starts_with($ip, '169.254.')) {
                    $found[$ip] = ['ip' => $ip, 'adapter' => 'LAN', 'priority' => 15];
                }
            }
        }
    }

    if (empty($found)) {
        $hosts = @gethostbynamel((string) gethostname());
        if (is_array($hosts)) {
            foreach ($hosts as $ip) {
                if ($ip !== '127.0.0.1' && !str_starts_with($ip, '169.254.') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $found[$ip] = ['ip' => $ip, 'adapter' => 'LAN', 'priority' => 30];
                }
            }
        }
    }

    $list = array_values($found);
    usort($list, static fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);
    return $list;
}

function getFirewallRuleName(int $port): string
{
    return "KKICT Knowledge Base LAN (Port {$port})";
}

function checkWindowsFirewallRule(int $port): ?bool
{
    if (DIRECTORY_SEPARATOR !== '\\') {
        return null;
    }
    $ruleName = getFirewallRuleName($port);
    $cmd = sprintf('netsh advfirewall firewall show rule name="%s" > NUL 2>&1', $ruleName);
    $rc = 1;
    $out = [];
    @exec($cmd, $out, $rc);
    return $rc === 0;
}

function manageWindowsFirewallRule(int $port, bool $allow): bool
{
    if (DIRECTORY_SEPARATOR !== '\\') {
        return false;
    }
    $ruleName = getFirewallRuleName($port);
    if ($allow) {
        $netshArgs = sprintf(
            'advfirewall firewall add rule name="%s" dir=in action=allow protocol=TCP localport=%d profile=private,domain,public',
            $ruleName,
            $port
        );
        echo "[INFO] กำลังขอสิทธิ์ผู้ดูแลระบบ (UAC) เพื่อเปิด Windows Firewall พอร์ต TCP {$port}...\n";
    } else {
        $netshArgs = sprintf(
            'advfirewall firewall delete rule name="%s"',
            $ruleName
        );
        echo "[INFO] กำลังขอสิทธิ์ผู้ดูแลระบบ (UAC) เพื่อลบกฎ Windows Firewall พอร์ต TCP {$port}...\n";
    }

    $escapedArgs = str_replace("'", "''", $netshArgs);
    $psScript = "\$ProgressPreference = 'SilentlyContinue'; Start-Process -FilePath 'netsh' -Verb RunAs -Wait -ArgumentList '{$escapedArgs}'";
    $encoded = base64_encode(mb_convert_encoding($psScript, 'UTF-16LE', 'UTF-8'));
    $rc = 1;
    @passthru('powershell -NoProfile -EncodedCommand ' . $encoded, $rc);
    return $rc === 0;
}

// จัดการเปิด/ปิด Firewall ตามพารามิเตอร์
if ($isWindows && $closeFirewall) {
    manageWindowsFirewallRule($port, false);
    $existsAfter = checkWindowsFirewallRule($port);
    echo $existsAfter
        ? "[WARN] กฎ Firewall ยังอยู่ (อาจยกเลิกหน้าต่าง UAC)\n"
        : "[OK] ลบกฎ Windows Firewall พอร์ต {$port} เรียบร้อยแล้ว\n";
    exit(0);
}

if ($isWindows && $openFirewall) {
    if (!checkWindowsFirewallRule($port)) {
        manageWindowsFirewallRule($port, true);
    }
}

$lanList = detectLanIpv4Addresses($isWindows);
$primaryLan = $lanList[0]['ip'] ?? null;
$firewallReady = checkWindowsFirewallRule($port);

$line = str_repeat('=', 74);
$dash = str_repeat('-', 74);

echo "\n{$line}\n";
echo "  KKICT Knowledge Base — Local & Wi-Fi LAN Server\n";
echo "{$line}\n";
echo "  เปิดจากเครื่องนี้ (Local)  : http://localhost:{$port}\n";

if (!empty($lanList)) {
    foreach ($lanList as $idx => $item) {
        $tag = $idx === 0 ? 'เปิดจากเครื่องอื่น (Wi-Fi) ' : 'IP เครือข่ายอื่น          ';
        echo "  {$tag}: http://{$item['ip']}:{$port}  ({$item['adapter']})\n";
    }
    echo "  ทดสอบลิงก์แชร์บน Wi-Fi    : http://{$primaryLan}:{$port}/share.php?id=1\n";
} else {
    echo "  เปิดจากเครื่องอื่น (Wi-Fi) : ไม่พบ IP วง LAN (กรุณาตรวจสอบการเชื่อมต่อ Wi-Fi)\n";
}

echo "  โหมดรับการเชื่อมต่อ (Bind) : 0.0.0.0:{$port} (เปิดรับทุกอุปกรณ์ใน Wi-Fi เดียวกัน)\n";
echo "{$dash}\n";

if ($isWindows) {
    if ($firewallReady === true) {
        echo "  [OK] Windows Firewall     : เปิดรับพอร์ต TCP {$port} เรียบร้อยแล้ว\n";
    } else {
        echo "  [!] Windows Firewall      : ยังไม่พบกฎเปิดพอร์ต TCP {$port} ของ KKICT\n";
        echo "      ถ้าเครื่องอื่นใน Wi-Fi เข้าไม่ได้ ให้รันคำสั่งนี้ครั้งเดียวเพื่อเปิดพอร์ต:\n";
        echo "      php scripts/start-server.php --open-firewall\n";
    }
}

echo "  วิธีหยุดเซิร์ฟเวอร์        : กด Ctrl + C\n";
echo "{$line}\n\n";

if ($checkOnly) {
    exit(0);
}

// ตรวจว่าพอร์ตถูกใช้งานอยู่แล้วหรือไม่
$probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.4);
if ($probe !== false) {
    fclose($probe);
    if ($openFirewall) {
        echo "[OK] พอร์ต {$port} มีเซิร์ฟเวอร์ทำงานอยู่แล้ว และตั้งค่า Firewall เรียบร้อย สามารถให้เครื่องอื่นเข้าลิงก์ด้านบนได้ทันที\n";
        exit(0);
    }
    fwrite(STDERR, "[ERROR] พอร์ต {$port} กำลังถูกใช้งานอยู่แล้ว (อาจมีเซิร์ฟเวอร์รันค้างอยู่ในหน้าต่างอื่น)\n");
    fwrite(STDERR, "        แนะนำ: ปิดเซิร์ฟเวอร์เดิมก่อน หรือเปลี่ยนพอร์ต เช่น php scripts/start-server.php 8080\n");
    exit(1);
}

chdir($rootDir);
$phpBin = PHP_BINARY !== '' ? PHP_BINARY : 'php';
$cmd = sprintf('"%s" -S 0.0.0.0:%d "%s"', $phpBin, $port, $routerFile);

$exitCode = 0;
passthru($cmd, $exitCode);
exit($exitCode);
