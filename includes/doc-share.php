<?php
/**
 * doc-share.php — แบ่งปันหมวดเอกสารข้ามเว็บ (v1.67.0)
 *
 * เว็บเจ้าของเปิดแชร์หมวด → ได้ "ลิงก์แบ่งปัน" (doc-share.php?c=<id>&k=<รหัส>) ส่งข้อมูลหมวดเป็น JSON
 * เว็บที่นำไปแสดงวางลิงก์ → ระบบคัดลอก "ข้อมูลรายการ" (ชื่อ วันที่ สรุป กลุ่ม สารบัญ) มาเก็บในตารางเดิม
 * ทุกหน้าจอเดิม (รายการ/ชั้นวาง/สารบัญ/ค้นหา/หน้ารายละเอียด) จึงใช้ได้ทันทีโดยไม่ต้องแก้
 *
 * ไม่คัดลอกไฟล์: ปุ่มเปิดเอกสารพาไป download.php ของเว็บเจ้าของ (ไฟล์ชุดเดียว · ยอดเปิดรวมที่เจ้าของ)
 * ภาพปกแสดงจากเว็บเจ้าของโดยตรง (โดเมนถูกเพิ่มใน CSP img-src ผ่าน setting docshare_hosts)
 *
 * ซิงก์ได้ 3 ทาง เผื่อเครือข่ายหน่วยงานบล็อกการเชื่อมต่อขาออกของเซิร์ฟเวอร์:
 *   1) อัตโนมัติ — เซิร์ฟเวอร์ดึงเองตามรอบ (docshare_maybe_sync_later) หลังส่งหน้าเว็บให้ผู้ชมแล้ว
 *   2) ปุ่มในหน้าแอดมิน — ถ้าเซิร์ฟเวอร์ดึงไม่ได้ เบราว์เซอร์ของผู้ดูแลดึงแทน (ลิงก์แบ่งปันเปิด CORS)
 *   3) วางข้อมูล/อัปโหลดไฟล์ JSON ที่เปิดจากลิงก์แบ่งปันเอง
 */

const DOCSHARE_FORMAT   = 'alicecms-docshare';
const DOCSHARE_MAX_DOCS = 3000;
const DOCSHARE_MAX_BYTES = 8 * 1024 * 1024;

/* ─────────────── ฝั่งเจ้าของ ─────────────── */

function docshare_new_key(): string {
    return bin2hex(random_bytes(16));
}

/** ลิงก์แบ่งปันของหมวด (ว่าง = ยังไม่ได้เปิดแชร์) */
function docshare_link(array $cat): string {
    if (($cat['share_key'] ?? '') === '') return '';
    /* ใช้ชื่อไฟล์เต็ม .php เสมอ (ไม่ผ่าน url() ที่ตัด .php ตอนเปิด URL สวย) — ลิงก์ที่ส่งให้เว็บอื่นไปแล้ว
       ต้องใช้ได้ตลอด แม้เจ้าของจะปิด URL สวยทีหลัง · doc-share.php ไม่ redirect อยู่แล้ว */
    return rtrim(abs_url(''), '/') . '/doc-share.php?c=' . (int)$cat['id'] . '&k=' . $cat['share_key'];
}

/** หมวดนี้ดึงมาจากเว็บอื่นหรือไม่ */
function docshare_is_mirror(array $cat): bool {
    return trim((string)($cat['src_url'] ?? '')) !== '';
}

/** origin (scheme://host[:port]) ของ URL — คืน '' ถ้าไม่ใช่ http(s) */
function docshare_origin(string $url): string {
    $p = parse_url(trim($url));
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) return '';
    if (!preg_match('/^[A-Za-z0-9.-]+$/', $p['host'])) return '';
    return strtolower($p['scheme'] . '://' . $p['host']) . (isset($p['port']) ? ':' . (int)$p['port'] : '');
}

/** ข้อมูลที่ส่งออกให้เว็บอื่น — เฉพาะสิ่งที่แสดงสาธารณะอยู่แล้วบนหน้าเว็บ */
function docshare_feed(array $cat): array {
    require_once __DIR__ . '/doc-book.php';
    $st = db()->prepare('SELECT * FROM documents WHERE category_id = ? ORDER BY sort_order ASC, id DESC LIMIT ' . DOCSHARE_MAX_DOCS);
    $st->execute([(int)$cat['id']]);
    $docs = [];
    foreach ($st->fetchAll() as $d) {
        $isExt = !empty($d['ext_url']);
        $docs[] = [
            'id'         => (int)$d['id'],
            'title'      => (string)$d['title'],
            'ext'        => $isExt ? ext_from_url((string)$d['ext_url']) : strtolower((string)$d['ext']),
            'size'       => $isExt ? 0 : (int)$d['file_size'],
            'url'        => abs_url('download.php?id=' . (int)$d['id']),
            'cover'      => !empty($d['cover']) ? abs_url((string)$d['cover']) : '',
            'grp'        => (string)($d['grp'] ?? ''),
            'pub_date'   => $d['pub_date'] ?? null,
            'summary'    => (string)($d['summary'] ?? ''),
            'sort'       => (int)$d['sort_order'],
            'downloads'  => (int)$d['downloads'],
            'created_at' => (string)$d['created_at'],
        ];
    }
    /* รูปแบบเล่ม: หมวดที่ไม่เคยตั้ง (ระบบเดาจากชื่อ) ส่งค่าที่ใช้จริงไปเลย ปลายทางจะได้เหมือนกันเป๊ะ */
    $bookConf = json_decode((string)($cat['book_conf'] ?? ''), true);
    if (!is_array($bookConf)) {
        $c = docbook_conf($cat);
        $bookConf = ['preset' => 'custom'] + array_intersect_key($c, array_flip(['l1', 'l2', 'l3', 'p1', 'p2', 'p3', 'status', 's_on', 's_off']));
    }
    $tree = docbook_tree(docbook_rows((int)$cat['id']));
    return [
        'format'       => DOCSHARE_FORMAT,
        'version'      => 1,
        'app_version'  => APP_VERSION,
        'generated_at' => date('c'),
        'site'         => ['name' => setting('site_name', 'หน่วยงาน'), 'url' => abs_url('index.php')],
        'category'     => [
            'id'        => (int)$cat['id'],
            'name'      => (string)$cat['name'],
            'intro'     => (string)($cat['intro'] ?? ''),
            'icon'      => (string)$cat['icon'],
            'style'     => (string)$cat['style'],
            'layout'    => (string)($cat['layout'] ?? 'list'),
            'cover'     => !empty($cat['cover']) ? abs_url((string)$cat['cover']) : '',
            'book_conf' => $bookConf,
        ],
        'documents'    => $docs,
        'toc'          => $tree ? docbook_export($cat, $tree)['items'] : [],
    ];
}

/** บันทึกว่าเว็บไหนดึงข้อมูลไปเมื่อไร (แสดงในหน้าแอดมินของเจ้าของ) */
function docshare_log_pull(int $catId, string $site): void {
    $site = docshare_origin($site) ?: 'ไม่ระบุเว็บ';
    try {
        db()->prepare('INSERT INTO doc_share_pulls (category_id, site, pulls, last_at) VALUES (?, ?, 1, NOW())
                       ON DUPLICATE KEY UPDATE pulls = pulls + 1, last_at = NOW()')->execute([$catId, $site]);
    } catch (Throwable $e) { /* ตารางยังไม่ถูกสร้าง — ไม่ให้การแชร์ล้มเพราะเรื่องสถิติ */ }
}

/** เว็บที่ดึงหมวดนี้ไป (ล่าสุดก่อน) */
function docshare_pulls(int $catId): array {
    try {
        $st = db()->prepare('SELECT site, pulls, last_at FROM doc_share_pulls WHERE category_id = ? ORDER BY last_at DESC LIMIT 20');
        $st->execute([$catId]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* ─────────────── ฝั่งผู้นำไปแสดง ─────────────── */

/**
 * ตรวจลิงก์แบ่งปันที่ผู้ดูแลวาง — คืน URL ที่จัดรูปแล้ว หรือ '' ถ้าไม่ใช่ลิงก์แบ่งปัน
 * รับได้ทั้ง /doc-share.php?c=&k= และ /doc-share?c=&k= (เว็บที่เปิด URL ซ่อน .php)
 */
function docshare_clean_link(string $link): string {
    $link = trim($link);
    if ($link === '' || mb_strlen($link) > 600) return '';
    $origin = docshare_origin($link);
    if ($origin === '') return '';
    $p = parse_url($link);
    parse_str((string)($p['query'] ?? ''), $q);
    $c = (int)($q['c'] ?? 0);
    $k = (string)($q['k'] ?? '');
    $path = (string)($p['path'] ?? '');
    if ($c <= 0 || !preg_match('/^[a-f0-9]{32}$/', $k) || !preg_match('#^(/[A-Za-z0-9._~/-]*)?/doc-share(\.php)?$#', $path)) return '';
    return $origin . $path . '?c=' . $c . '&k=' . $k;
}

/** URL ที่ใช้ดึงจริง (แนบที่อยู่ของเว็บเรา ให้เจ้าของรู้ว่าใครดึงไป) */
function docshare_fetch_url(string $link): string {
    return $link . '&from=' . rawurlencode(docshare_origin(abs_url('')));
}

/**
 * เซิร์ฟเวอร์ดึงข้อมูลจากลิงก์แบ่งปันเอง — คืน [ข้อความ JSON|null, ข้อความผิดพลาด]
 * ตาม redirect ได้ไม่เกิน 3 ครั้งและเฉพาะ http(s) (เว็บที่เปิด URL ซ่อน .php จะ 301 ไป /doc-share)
 */
function docshare_http_get(string $url, int $timeout = 8): array {
    $ua = 'AliceCMS-DocShare/' . APP_VERSION;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout), CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_NOPROGRESS => false,
            /* หยุดทันทีถ้าข้อมูลใหญ่ผิดปกติ ไม่ต้องรอโหลดจนจบ */
            CURLOPT_PROGRESSFUNCTION => fn($c, $dt, $dn) => $dn > DOCSHARE_MAX_BYTES ? 1 : 0,
        ];
        if (defined('CURLOPT_PROTOCOLS')) { $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS; $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) return [null, 'เชื่อมต่อเว็บต้นทางไม่ได้' . ($err !== '' ? ' (' . mb_strimwidth($err, 0, 120, '…') . ')' : '')];
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 3,
                                                 'ignore_errors' => true, 'user_agent' => $ua, 'header' => "Accept: application/json\r\n"]]);
        $body = @file_get_contents($url, false, $ctx, 0, DOCSHARE_MAX_BYTES + 1);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
        if ($body === false) return [null, 'เชื่อมต่อเว็บต้นทางไม่ได้'];
    }
    if (strlen($body) > DOCSHARE_MAX_BYTES) return [null, 'ข้อมูลจากเว็บต้นทางใหญ่เกินกำหนด'];
    if ($code === 404) return [null, 'เว็บต้นทางปิดการแชร์หมวดนี้แล้ว หรือรหัสในลิงก์ถูกเปลี่ยน (ขอลิงก์ใหม่จากเจ้าของ)'];
    if ($code !== 200) return [null, 'เว็บต้นทางตอบกลับ HTTP ' . $code];
    return [$body, ''];
}

/** ข้อความ → ตัดช่องว่าง + จำกัดความยาว */
function docshare_str($v, int $max): string {
    return mb_substr(trim(is_scalar($v) ? (string)$v : ''), 0, $max);
}

/**
 * ตรวจและทำความสะอาดข้อมูลที่ได้จากเว็บต้นทางทุกช่อง (ถือเป็นข้อมูลจากภายนอก ห้ามเชื่อ)
 * ลิงก์ไฟล์/ภาพปกต้องอยู่ในโดเมนเดียวกับลิงก์แบ่งปันเท่านั้น
 * คืน [ข้อมูลที่ใช้ได้|null, ข้อผิดพลาด]
 */
function docshare_validate(string $json, string $link): array {
    $data = json_decode($json, true);
    if (!is_array($data)) return [null, 'ข้อมูลที่ได้ไม่ใช่ JSON (เว็บต้นทางอาจตอบเป็นหน้าเว็บ เช่น หน้ายืนยันตัวตนของไฟร์วอลล์)'];
    if (($data['format'] ?? '') !== DOCSHARE_FORMAT) return [null, 'ไม่ใช่ข้อมูลแบ่งปันหมวดเอกสารของ AliceCMS'];
    if ((int)($data['version'] ?? 0) !== 1) return [null, 'รูปแบบข้อมูลรุ่นใหม่กว่าที่เว็บนี้รองรับ — อัปเดตระบบก่อน'];
    $origin = docshare_origin($link);
    $sameOrigin = function ($u) use ($origin): string {
        $u = is_string($u) ? trim($u) : '';
        if ($u === '' || mb_strlen($u) > 500 || docshare_origin($u) !== $origin) return '';
        return preg_match('#^https?://[^\s"\'<>]+$#i', $u) ? $u : '';
    };
    $isImg = fn(string $u) => $u !== '' && preg_match('#\.(jpe?g|png|webp|gif)$#i', (string)parse_url($u, PHP_URL_PATH));

    $c = is_array($data['category'] ?? null) ? $data['category'] : [];
    $name = docshare_str($c['name'] ?? '', 150);
    if ($name === '') return [null, 'ข้อมูลหมวดไม่ครบ (ไม่มีชื่อหมวด)'];
    $cover = $sameOrigin($c['cover'] ?? '');
    $bookConf = is_array($c['book_conf'] ?? null) ? json_encode($c['book_conf'], JSON_UNESCAPED_UNICODE) : '';
    $cat = [
        'name'      => $name,
        'intro'     => docshare_str($c['intro'] ?? '', 600),
        'icon'      => preg_match('/^[a-z0-9_]{1,50}$/', (string)($c['icon'] ?? '')) ? $c['icon'] : 'folder',
        'style'     => in_array($c['style'] ?? '', ['', 'special', 'warning'], true) ? $c['style'] : '',
        'layout'    => in_array($c['layout'] ?? '', ['list', 'book', 'shelf'], true) ? $c['layout'] : 'list',
        'cover'     => $isImg($cover) ? $cover : '',
        'book_conf' => strlen((string)$bookConf) <= 4000 ? (string)$bookConf : '',
    ];
    $s = is_array($data['site'] ?? null) ? $data['site'] : [];
    $site = ['name' => docshare_str($s['name'] ?? '', 200) ?: docshare_origin($link), 'url' => $sameOrigin($s['url'] ?? '') ?: $origin . '/'];

    $docs = [];
    $seen = [];
    foreach (array_slice(is_array($data['documents'] ?? null) ? $data['documents'] : [], 0, DOCSHARE_MAX_DOCS) as $d) {
        if (!is_array($d)) continue;
        $rid = (int)($d['id'] ?? 0);
        $title = docshare_str($d['title'] ?? '', 250);
        $url = $sameOrigin($d['url'] ?? '');
        if ($rid <= 0 || isset($seen[$rid]) || $title === '' || $url === '') continue;
        $seen[$rid] = true;
        $dCover = $sameOrigin($d['cover'] ?? '');
        $pd = (string)($d['pub_date'] ?? '');
        $ca = (string)($d['created_at'] ?? '');
        $ext = strtolower((string)($d['ext'] ?? ''));
        $docs[] = [
            'remote_id'  => $rid,
            'title'      => $title,
            'ext'        => preg_match('/^[a-z0-9]{1,5}$/', $ext) || $ext === 'link' ? $ext : 'link',
            'size'       => max(0, (int)($d['size'] ?? 0)),
            'url'        => $url,
            'cover'      => $isImg($dCover) ? $dCover : null,
            'grp'        => docshare_str($d['grp'] ?? '', 80),
            'pub_date'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', $pd) && strtotime($pd) ? $pd : null,
            'summary'    => docshare_str($d['summary'] ?? '', 600),
            'sort'       => (int)($d['sort'] ?? 0),
            'downloads'  => max(0, (int)($d['downloads'] ?? 0)),
            'created_at' => preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/', $ca) && ($t = strtotime($ca)) ? date('Y-m-d H:i:s', $t) : date('Y-m-d H:i:s'),
        ];
    }
    $toc = is_array($data['toc'] ?? null) ? $data['toc'] : [];
    return [['site' => $site, 'category' => $cat, 'documents' => $docs, 'toc' => $toc], ''];
}

/**
 * เขียนข้อมูลที่ตรวจแล้วลงหมวด $catId (ซึ่งต้องตั้ง src_url ไว้แล้ว)
 * เพิ่ม/แก้/ลบเอกสารให้ตรงกับต้นทาง · หมวด "ตามต้นทาง" อัปเดตชื่อ/คำอธิบาย/ปกด้วย
 * คืน ['added','updated','removed','toc','warn']
 */
function docshare_apply(int $catId, array $v): array {
    require_once __DIR__ . '/doc-book.php';
    $pdo = db();
    $out = ['added' => 0, 'updated' => 0, 'removed' => 0, 'toc' => 0, 'warn' => ''];
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, remote_id FROM documents WHERE category_id = ? AND remote_id IS NOT NULL');
        $st->execute([$catId]);
        $local = [];
        foreach ($st->fetchAll() as $r) $local[(int)$r['remote_id']] = (int)$r['id'];

        $ins = $pdo->prepare("INSERT INTO documents (category_id, remote_id, title, file, ext_url, file_size, ext, cover, grp, pub_date, summary, downloads, sort_order, created_at)
                              VALUES (?,?,?,'',?,?,?,?,?,?,?,?,?,?)");
        $upd = $pdo->prepare("UPDATE documents SET title=?, file='', ext_url=?, file_size=?, ext=?, cover=?, grp=?, pub_date=?, summary=?, downloads=?, sort_order=?, created_at=? WHERE id=?");
        $keep = [];
        foreach ($v['documents'] as $d) {
            $row = [$d['url'], $d['size'], $d['ext'], $d['cover'], $d['grp'], $d['pub_date'], $d['summary'], $d['downloads'], $d['sort'], $d['created_at']];
            if (isset($local[$d['remote_id']])) {
                $upd->execute(array_merge([$d['title']], $row, [$local[$d['remote_id']]]));
                $out['updated']++;
            } else {
                $ins->execute(array_merge([$catId, $d['remote_id'], $d['title']], $row));
                $local[$d['remote_id']] = (int)$pdo->lastInsertId();
                $out['added']++;
            }
            $keep[$d['remote_id']] = true;
        }
        /* ต้นทางลบแล้ว → ลบสำเนารายการ (ไม่มีไฟล์ในเว็บนี้ให้ลบ · ไม่ลงถังขยะ เพราะเป็นของเว็บอื่น) */
        $del = $pdo->prepare('DELETE FROM documents WHERE id = ?');
        foreach ($local as $rid => $id) {
            if (!isset($keep[$rid])) { $del->execute([$id]); $out['removed']++; }
        }

        $c = $v['category'];
        $pdo->prepare("UPDATE doc_categories SET src_name=?, src_home=?, book_conf=?, src_synced_at=NOW(), src_tried_at=NOW(), src_error='' WHERE id=?")
            ->execute([$v['site']['name'], $v['site']['url'], $c['book_conf'] !== '' ? $c['book_conf'] : null, $catId]);
        $pdo->prepare("UPDATE doc_categories SET name=?, intro=?, cover=? WHERE id=? AND src_follow = 1")
            ->execute([$c['name'], $c['intro'], $c['cover'] !== '' ? $c['cover'] : null, $catId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    /* สารบัญ: เปลี่ยนเลขเอกสารของต้นทางเป็นเลขในเว็บนี้ แล้วใช้ตัวตรวจ/นำเข้าเดียวกับปุ่มนำเข้า JSON */
    $map = function (array $items) use (&$map, $local): array {
        foreach ($items as &$it) {
            if (!is_array($it)) continue;
            if (isset($it['document_id'])) $it['document_id'] = $local[(int)$it['document_id']] ?? null;
            if (!empty($it['children']) && is_array($it['children'])) $it['children'] = $map($it['children']);
        }
        return $items;
    };
    if ($v['toc']) {
        $cat = docbook_category($catId);
        [$flat, $errs] = docbook_validate(json_encode(['items' => $map($v['toc'])], JSON_UNESCAPED_UNICODE), $catId, docbook_conf($cat));
        if ($errs) $out['warn'] = 'สารบัญจากต้นทางมีข้อผิดพลาด จึงยังใช้สารบัญเดิม: ' . $errs[0];
        else $out['toc'] = docbook_import($catId, $flat, true);
    } else {
        $pdo->prepare('DELETE FROM doc_toc WHERE category_id = ?')->execute([$catId]);
    }
    docshare_refresh_hosts();
    return $out;
}

/** โดเมนของทุกเว็บต้นทาง → setting docshare_hosts (init.php เพิ่มใน CSP img-src ให้แสดงภาพปกได้) */
function docshare_refresh_hosts(): void {
    $hosts = [];
    try {
        foreach (db()->query("SELECT src_url FROM doc_categories WHERE src_url <> ''")->fetchAll(PDO::FETCH_COLUMN) as $u) {
            if (($o = docshare_origin((string)$u)) !== '') $hosts[$o] = true;
        }
    } catch (Throwable $e) { return; }
    $val = implode(' ', array_keys($hosts));
    if ($val !== setting('docshare_hosts')) setting_set('docshare_hosts', $val);
}

/** โดเมนต้นทางทั้งหมด (ใช้เปิด connect-src ในหน้าแอดมินให้เบราว์เซอร์ช่วยดึงได้) */
function docshare_hosts(): array {
    $h = trim(setting('docshare_hosts'));
    return $h === '' ? [] : preg_split('/\s+/', $h);
}

/** บันทึกว่าซิงก์ไม่สำเร็จ (ข้อมูลเดิมยังแสดงต่อ) */
function docshare_fail(int $catId, string $msg): void {
    db()->prepare('UPDATE doc_categories SET src_tried_at = NOW(), src_error = ? WHERE id = ?')->execute([mb_substr($msg, 0, 300), $catId]);
}

/** ซิงก์หมวดเดียวโดยให้เซิร์ฟเวอร์ดึงเอง — คืน [สำเร็จ, ข้อความ, ผลการนับ] */
function docshare_sync(array $cat, int $timeout = 8): array {
    [$body, $err] = docshare_http_get(docshare_fetch_url((string)$cat['src_url']), $timeout);
    if ($body === null) { docshare_fail((int)$cat['id'], $err); return [false, $err, null]; }
    return docshare_sync_payload($cat, $body);
}

/** ซิงก์จากข้อความ JSON ที่ได้มาแล้ว (จากเบราว์เซอร์ของผู้ดูแล หรือไฟล์ที่อัปโหลด) */
function docshare_sync_payload(array $cat, string $json): array {
    [$v, $err] = docshare_validate($json, (string)$cat['src_url']);
    if (!$v) { docshare_fail((int)$cat['id'], $err); return [false, $err, null]; }
    try {
        $r = docshare_apply((int)$cat['id'], $v);
    } catch (Throwable $e) {
        docshare_fail((int)$cat['id'], 'บันทึกข้อมูลไม่สำเร็จ');
        return [false, 'บันทึกข้อมูลไม่สำเร็จ: ' . $e->getMessage(), null];
    }
    return [true, docshare_summary($r), $r];
}

function docshare_summary(array $r): string {
    $parts = [];
    if ($r['added'])   $parts[] = 'เพิ่ม ' . $r['added'];
    if ($r['updated']) $parts[] = 'ปรับปรุง ' . $r['updated'];
    if ($r['removed']) $parts[] = 'นำออก ' . $r['removed'];
    if ($r['toc'])     $parts[] = 'สารบัญ ' . $r['toc'] . ' หัวข้อ';
    return ($parts ? implode(' · ', $parts) : 'ไม่มีรายการ') . ($r['warn'] !== '' ? ' — ' . $r['warn'] : '');
}

/** รอบซิงก์อัตโนมัติ (นาที) — ตั้งได้ที่หน้าเอกสาร · ต่ำสุด 10 นาที */
function docshare_interval(): int {
    return max(10, (int)setting('docshare_interval', '60'));
}

/**
 * ซิงก์อัตโนมัติทีละหมวด (หมวดที่ลองครั้งล่าสุดนานเกินรอบ) — ไม่ต้องตั้ง cron
 * ตั้งเวลาที่ลองไว้ก่อนดึง กันผู้ชมหลายคนพร้อมกันดึงซ้ำ และกันต้นทางที่ล่มทำให้ลองถี่ทุกหน้า
 */
function docshare_maybe_sync(): void {
    try {
        $st = db()->prepare("SELECT * FROM doc_categories WHERE src_url <> ''
                             AND (src_tried_at IS NULL OR src_tried_at < NOW() - INTERVAL ? MINUTE)
                             ORDER BY src_tried_at ASC LIMIT 1");
        $st->execute([docshare_interval()]);
        $cat = $st->fetch();
        if (!$cat) return;
        $lock = db()->prepare('UPDATE doc_categories SET src_tried_at = NOW() WHERE id = ? AND (src_tried_at IS NULL OR src_tried_at < NOW() - INTERVAL ? MINUTE)');
        $lock->execute([(int)$cat['id'], docshare_interval()]);
        if ($lock->rowCount() === 0) return;                 /* คำขออื่นรับไปทำแล้ว */
        docshare_sync($cat, 6);
    } catch (Throwable $e) { /* ยังไม่ได้รัน migration ของ v1.67 หรือฐานข้อมูลสะดุด — ไม่ให้หน้าเว็บพัง */ }
}

/** เรียกซิงก์อัตโนมัติหลังส่งหน้าเว็บให้ผู้ชมเสร็จแล้ว (ผู้ชมไม่ต้องรอ) */
function docshare_maybe_sync_later(): void {
    static $queued = false;
    if ($queued) return;
    $queued = true;
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) @ob_end_flush();
            @flush();
        }
        docshare_maybe_sync();
    });
}

/** ป้าย "เอกสารจาก …" บนหน้าเว็บ (ลิงก์กลับไปเว็บเจ้าของ) */
function docshare_badge(array $cat, string $cls = ''): string {
    if (!docshare_is_mirror($cat)) return '';
    $name = trim((string)($cat['src_name'] ?? '')) ?: docshare_origin((string)$cat['src_url']);
    $home = docshare_origin((string)($cat['src_home'] ?? '')) === docshare_origin((string)$cat['src_url']) ? (string)$cat['src_home'] : docshare_origin((string)$cat['src_url']) . '/';
    return '<a class="dshare-src' . ($cls ? ' ' . $cls : '') . '" href="' . e($home) . '" target="_blank" rel="noopener">'
         . '<span class="material-symbols-rounded" aria-hidden="true">share</span>เอกสารจาก ' . e($name) . '</a>';
}
