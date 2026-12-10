<?php
/**
 * doc-share.php — ลิงก์แบ่งปันหมวดเอกสารให้เว็บอื่น (v1.67.0) ?c=<id หมวด>&k=<รหัสแบ่งปัน>[&from=<เว็บที่ดึง>]
 *
 * ตอบเป็น JSON เฉพาะหมวดที่ผู้ดูแลเปิดแชร์ และรหัสตรงเท่านั้น (ปิดแชร์/ออกรหัสใหม่ = ลิงก์เดิมใช้ไม่ได้ทันที)
 * ส่งออกเฉพาะข้อมูลที่แสดงสาธารณะบนหน้าเว็บอยู่แล้ว · เปิด CORS ให้เบราว์เซอร์ของผู้ดูแลเว็บปลายทางช่วยดึงได้
 * (กรณีเซิร์ฟเวอร์ปลายทางออกอินเทอร์เน็ตไม่ได้) — ไม่ส่งคุกกี้ จึงไม่มีข้อมูลการล็อกอินใดๆ ข้ามไป
 */
define('NO_CANONICAL_REDIRECT', true);
require __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/doc-share.php';

header('Access-Control-Allow-Origin: *');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function docshare_out(int $code, array $body): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

$id  = (int)($_GET['c'] ?? 0);
$key = (string)($_GET['k'] ?? '');
$cat = null;
if ($id > 0 && preg_match('/^[a-f0-9]{32}$/', $key)) {
    try {
        $st = db()->prepare('SELECT * FROM doc_categories WHERE id = ?');
        $st->execute([$id]);
        $cat = $st->fetch() ?: null;
    } catch (Throwable $e) { $cat = null; }
}
/* hash_equals: เทียบรหัสแบบเวลาคงที่ · หมวดที่ดึงมาจากเว็บอื่นแชร์ต่อไม่ได้ (กันสายโซ่ยาวจนไม่รู้ว่าใครเป็นเจ้าของ) */
if (!$cat || ($cat['share_key'] ?? '') === '' || !hash_equals((string)$cat['share_key'], $key) || docshare_is_mirror($cat)) {
    docshare_out(404, ['format' => DOCSHARE_FORMAT, 'error' => 'not_shared']);
}

docshare_log_pull($id, (string)($_GET['from'] ?? ''));
docshare_out(200, docshare_feed($cat));
