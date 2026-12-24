<?php
declare(strict_types=1);

// 只供 api.php 載入。預覽是可重建的快取，不變更原始照片或資料庫 schema。
if (!defined('DATA_DIR')) { http_response_code(404); exit; }
const PREVIEW_EDGE = 256;
const PREVIEW_QUALITY = 66;
const PREVIEW_MAX_BYTES = 128 * 1024;
const LEGACY_THUMB_EDGE = 512;
const LEGACY_THUMB_BYTES = 512 * 1024;

function preview_rel(string $uid, string $id): string {
    return "users/$uid/previews/v1/" . substr($id, 0, 2) . "/$id.jpg";
}

function safe_asset_file(string $uid, ?string $rel): ?string {
    if (!$rel) return null;
    $base = realpath(user_base_dir($uid));
    $path = realpath(DATA_DIR . '/' . $rel);
    return $base && $path && is_file($path) && str_starts_with($path, $base . DIRECTORY_SEPARATOR) ? $path : null;
}

function preview_file(string $uid, string $id): ?string {
    $file = safe_asset_file($uid, preview_rel($uid, $id));
    if (!$file) return null;
    $size = @filesize($file);
    return $size !== false && $size > 0 && $size <= PREVIEW_MAX_BYTES ? $file : null;
}

function valid_preview_jpeg(string $file, int $edge = PREVIEW_EDGE, int $maxBytes = PREVIEW_MAX_BYTES): bool {
    $size = @filesize($file);
    if (!$size || $size > $maxBytes) return false;
    $info = @getimagesize($file);
    return is_array($info) && ($info[2] ?? 0) === IMAGETYPE_JPEG
        && $info[0] > 0 && $info[1] > 0 && max($info[0], $info[1]) <= $edge;
}

function preview_target_dir(string $uid, string $id): ?string {
    $base = realpath(user_base_dir($uid));
    if (!$base) return null;
    $dir = dirname(DATA_DIR . '/' . preview_rel($uid, $id));
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
    $actual = realpath($dir);
    return $actual && str_starts_with($actual, $base . DIRECTORY_SEPARATOR) ? $actual : null;
}

// 寫入暫存檔、檢查 JPEG，最後原子換名；並行請求不會讀到半張預覽。
function persist_preview_file(string $uid, string $id, string $src): bool {
    if (!valid_preview_jpeg($src)) return false;
    if (preview_file($uid, $id)) return true;
    $dir = preview_target_dir($uid, $id);
    if (!$dir) return false;
    $tmp = @tempnam($dir, '.preview-');
    if ($tmp === false) return false;
    try {
        if (!@copy($src, $tmp) || !valid_preview_jpeg($tmp)) return false;
        @chmod($tmp, 0664);
        return @rename($tmp, "$dir/$id.jpg");
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

function preview_from_upload(string $uid, string $id): bool {
    $f = $_FILES['preview'] ?? null;
    return is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
        && is_string($f['tmp_name'] ?? null) && is_uploaded_file($f['tmp_name'])
        && persist_preview_file($uid, $id, $f['tmp_name']);
}

// PHP memory_limit 解析；非標準值保守採 128MB。
function preview_memory_limit(): int {
    $v = trim((string)ini_get('memory_limit'));
    if ($v === '-1') return PHP_INT_MAX;
    if (!preg_match('/^(\d+)\s*([KMG]?)$/i', $v, $m)) return 128 * 1024 * 1024;
    return (int)$m[1] * match(strtoupper($m[2])) {
        'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1
    };
}

function preview_orientation(GdImage $img, string $file, bool $fromOriginal): GdImage {
    if (!$fromOriginal || !function_exists('exif_read_data')) return $img;
    $ex = @exif_read_data($file, 'IFD0', true);
    $o = (int)($ex['IFD0']['Orientation'] ?? 1);
    if (in_array($o, [2, 5, 7], true)) imageflip($img, IMG_FLIP_HORIZONTAL);
    if ($o === 4) imageflip($img, IMG_FLIP_VERTICAL);
    $angle = match($o) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
    if ($angle !== 0) {
        $rotated = @imagerotate($img, $angle, 0xFFFFFF);
        if ($rotated instanceof GdImage) { imagedestroy($img); return $rotated; }
    }
    return $img;
}

function generate_cached_preview(string $uid, string $id, string $source, bool $fromOriginal): bool {
    if (!extension_loaded('gd') || !function_exists('imagecreatetruecolor')) return false;
    $info = @getimagesize($source);
    $size = @filesize($source);
    if (!$info || !$size || $size > ($fromOriginal ? 24 * 1024 * 1024 : LEGACY_THUMB_BYTES)) return false;
    $w = (int)$info[0]; $h = (int)$info[1]; $pixels = (float)$w * $h;
    // 不解碼超大原圖。GD 在不同平台的記憶體計量會有差異，因此另外加保守硬限制。
    if ($w < 1 || $h < 1 || $pixels > 12000000 || max($w, $h) > 10000) return false;
    $estimate = $pixels * 8 + $size * 2 + 24 * 1024 * 1024;
    if ($estimate > 128 * 1024 * 1024 || $estimate + memory_get_usage(true) > preview_memory_limit()) return false;
    $decoder = match((int)$info[2]) {
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG => 'imagecreatefrompng',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
        IMAGETYPE_GIF => 'imagecreatefromgif',
        default => null,
    };
    if ($decoder === null || !function_exists($decoder)) return false;
    $lock = null;
    if ($fromOriginal) {
        // 無縮圖的舊原檔才需解碼較大的圖片；整台 NAS 同時只做一張。
        $lock = @fopen(DATA_DIR . '/.preview-gd.lock', 'c');
        if (!$lock) return false;
        $locked = false;
        for ($i = 0; $i < 20; $i++) {
            if (@flock($lock, LOCK_EX | LOCK_NB)) { $locked = true; break; }
            usleep(50000);
        }
        if (!$locked) { fclose($lock); return false; }
    }
    $src = null; $dst = null; $tmp = null;
    try {
        if (preview_file($uid, $id)) return true;
        $src = @$decoder($source);
        if (!$src instanceof GdImage) return false;
        $scale = min(1.0, PREVIEW_EDGE / max($w, $h));
        $dw = max(1, (int)round($w * $scale)); $dh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($dw, $dh);
        if (!$dst instanceof GdImage) return false;
        imagefill($dst, 0, 0, 0xFFFFFF);
        if (!imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $w, $h)) return false;
        imagedestroy($src); $src = null;
        if ($info[2] === IMAGETYPE_JPEG) $dst = preview_orientation($dst, $source, $fromOriginal);
        $dir = preview_target_dir($uid, $id);
        if (!$dir) return false;
        $tmp = @tempnam($dir, '.preview-');
        if ($tmp === false) return false;
        if (!@imagejpeg($dst, $tmp, PREVIEW_QUALITY)) return false;
        if (!valid_preview_jpeg($tmp)) {
            if (!@imagejpeg($dst, $tmp, 50) || !valid_preview_jpeg($tmp)) return false;
        }
        @chmod($tmp, 0664);
        return @rename($tmp, "$dir/$id.jpg");
    } catch (Throwable $e) {
        return false;
    } finally {
        if ($src instanceof GdImage) imagedestroy($src);
        if ($dst instanceof GdImage) imagedestroy($dst);
        if (is_string($tmp) && is_file($tmp)) @unlink($tmp);
        if (is_resource($lock)) { @flock($lock, LOCK_UN); fclose($lock); }
    }
}

function preview_remove(string $uid, string $id): void {
    $p = safe_asset_file($uid, preview_rel($uid, $id));
    if ($p) @unlink($p);
}

function preview_asset(PDO $db, string $uid, string $id): ?array {
    $s = $db->prepare('SELECT a.id,a.media_type,a.thumb_path,a.media_path FROM assets a JOIN users u ON u.id=a.user_id WHERE a.id=? AND a.user_id=?');
    $s->execute([$id, $uid]);
    return $s->fetch() ?: null;
}

// 預覽首頁是熱路徑：只連 SQLite 查詢所屬帳號，不執行一般 API 的初始化 DDL。
function preview_request(string $action): never {
    $uid = $_SESSION['user_id'] ?? '';
    if (!is_string($uid) || !is_valid_uuid($uid)) fail('請先登入。', 401);
    $id = $_GET['id'] ?? '';
    if (!is_string($id) || !is_valid_uuid($id)) fail('無效的 ID。');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($action === 'preview' && $method !== 'GET') fail('Method Not Allowed',405);
    if ($action === 'save_preview' && ($method !== 'POST' || ($_SERVER['HTTP_X_MINI_ALBUM_PREVIEW'] ?? '') !== '1')) fail('Method Not Allowed',405);
    if (!is_file(DB_PATH) || !extension_loaded('pdo_sqlite')) fail('找不到相簿。', 404);
    $db = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout=2000');
    if (!device_session_valid($db,$uid)) { $_SESSION=[]; fail('裝置已撤銷，請重新登入。',401); }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $row = preview_asset($db, $uid, $id);
    if (!$row) fail('找不到該項目。', 404);
    if ($action === 'save_preview') {
        if (!preview_file($uid, $id) && !preview_from_upload($uid, $id)) fail('無法儲存預覽，需為 256px 以內的 JPEG。', 400);
        if (!preview_asset($db,$uid,$id)) { preview_remove($uid,$id); fail('找不到該項目。',404); }
        json_out(['ok'=>true]);
    }
    $path = preview_file($uid,$id);
    $cached = $path !== null;
    if (!$path) {
        $thumb = safe_asset_file($uid, $row['thumb_path']);
        if ($thumb && !valid_preview_jpeg($thumb, LEGACY_THUMB_EDGE, LEGACY_THUMB_BYTES)) $thumb = null;
        // 現有 256px 以內的舊縮圖可直接使用，免重複寫檔。
        if ($thumb && valid_preview_jpeg($thumb)) {
            $path = $thumb;
        } elseif ($thumb) {
            if (generate_cached_preview($uid, $id, $thumb, false)) { $path = preview_file($uid,$id); $cached = $path !== null; }
            // 無 GD 或縮圖轉換失敗時仍可用舊的低容量縮圖（絕不傳完整照片）。
            if (!$path) $path = $thumb;
        } elseif ($row['media_type'] === 'image') {
            $original = safe_asset_file($uid, $row['media_path']);
            if ($original && generate_cached_preview($uid, $id, $original, true)) { $path = preview_file($uid,$id); $cached = $path !== null; }
        }
        // 若同時刪除照片，移除可能剛生成的孤立預覽。
        if (!preview_asset($db, $uid, $id)) { preview_remove($uid,$id); fail('找不到該項目。',404); }
    }
    if (!$path) { header('Cache-Control: private, no-store'); fail('尚無預覽。', 404); }
    header('X-Album-Preview: ' . ($cached ? 'small' : 'legacy-thumb'));
    $etag = '"' . ($cached ? 'preview256' : 'legacythumb') . '-' . $id . '-' . filemtime($path) . '-' . filesize($path) . '"';
    serve_file_with_range($path, 'image/jpeg', $etag);
}
