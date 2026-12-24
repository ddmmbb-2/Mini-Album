<?php
declare(strict_types=1);

/**
 * Mini Album v4.4 API for Synology NAS (Web Station + PHP 8.2)
 * - Client-side (Web) smart compression & thumbnail generation -> minimal NAS CPU load
 * - Server still supports server-side GD fallback & EXIF indexing for future App uploads
 * - No ffmpeg required! Browser generates video poster thumbnails & bitrate-based compression
 * - First-run Admin setup & Session-based multi-user isolated storage
 * - Day/Month timeline + HTTP Range streaming for videos
 */

// ====== 基本設定 ======
const MAX_LONG_EDGE      = 2048;
const JPEG_QUALITY       = 82;
const SKIP_COMPRESS_BPP  = 0.80;
const THUMB_LONG_EDGE    = 420;
const THUMB_QUALITY      = 76;

const DATA_DIR           = __DIR__ . '/data';
const USERS_DIR          = DATA_DIR . '/users';
const DB_PATH            = DATA_DIR . '/album.sqlite';
const MAX_UPLOAD_BYTES   = 500 * 1024 * 1024;

const IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
const VIDEO_EXTS  = ['mp4', 'mov', 'm4v', 'mkv', 'webm', 'avi', '3gp'];

// ====== Session ======
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('MINI_ALBUM_SESS');
session_set_cookie_params([
    'lifetime' => 86400 * 14,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => $isHttps,
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function json_out(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): never {
    json_out(['ok' => false, 'error' => $message], $status);
}

function ensure_base_dirs(): void {
    foreach ([DATA_DIR, USERS_DIR] as $dir) {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            fail('無法建立 data/ 目錄，請確認 Synology Web Station 已賦予 http 群組讀寫權限。', 500);
        }
    }
}

function user_base_dir(string $userId): string {
    return USERS_DIR . '/' . $userId;
}

function check_extensions(): array {
    return [
        'php_version'   => PHP_VERSION,
        'pdo_sqlite'    => extension_loaded('pdo_sqlite'),
        'gd'            => extension_loaded('gd') && function_exists('imagecreatefromstring'),
        'exif'          => extension_loaded('exif') && function_exists('exif_read_data'),
        'data_writable' => is_dir(DATA_DIR) && is_writable(DATA_DIR),
    ];
}

function get_db(): PDO {
    ensure_base_dirs();
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id            TEXT PRIMARY KEY,
            username      TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            role          TEXT NOT NULL DEFAULT 'user',
            created_at    TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS assets (
            id                 TEXT PRIMARY KEY,
            user_id            TEXT NOT NULL,
            media_type         TEXT NOT NULL DEFAULT 'image',
            mime_type          TEXT NOT NULL DEFAULT 'image/jpeg',
            original_hash      TEXT NOT NULL,
            filename           TEXT NOT NULL,
            taken_at           TEXT NOT NULL,
            year_month         TEXT NOT NULL,
            year_day           TEXT NOT NULL DEFAULT '',
            width              INTEGER NOT NULL DEFAULT 0,
            height             INTEGER NOT NULL DEFAULT 0,
            duration           REAL,
            orig_size          INTEGER NOT NULL,
            compressed_size    INTEGER NOT NULL,
            bpp                REAL,
            compression_status TEXT NOT NULL DEFAULT 'compressed',
            camera_make        TEXT,
            camera_model       TEXT,
            lens_model         TEXT,
            focal_length       TEXT,
            f_number           TEXT,
            exposure_time      TEXT,
            iso                INTEGER,
            note               TEXT NOT NULL DEFAULT '',
            gps_lat            REAL,
            gps_lon            REAL,
            gps_source         TEXT NOT NULL DEFAULT '',
            media_path         TEXT NOT NULL,
            thumb_path         TEXT,
            exif_preserved     INTEGER NOT NULL DEFAULT 0,
            created_at         TEXT NOT NULL,
            UNIQUE(user_id, original_hash),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE INDEX IF NOT EXISTS idx_assets_user_taken ON assets (user_id, taken_at DESC);
        CREATE INDEX IF NOT EXISTS idx_assets_user_ym    ON assets (user_id, year_month DESC, taken_at DESC);
        CREATE TABLE IF NOT EXISTS sync_devices (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            name TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, created_at TEXT NOT NULL,
            last_used_at TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_sync_devices_user ON sync_devices(user_id);
        CREATE TABLE IF NOT EXISTS sync_web_access (
            device_id TEXT PRIMARY KEY REFERENCES sync_devices(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS sync_pair_requests (
            id TEXT PRIMARY KEY, secret_hash TEXT NOT NULL UNIQUE, name TEXT NOT NULL,
            expires_at INTEGER NOT NULL, approved_device TEXT REFERENCES sync_devices(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS sync_web_tickets (
            ticket_hash TEXT PRIMARY KEY, device_id TEXT NOT NULL REFERENCES sync_web_access(device_id) ON DELETE CASCADE,
            expires_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_sync_web_tickets_device ON sync_web_tickets(device_id);
    SQL);

    // 舊資料庫原地升級；以寫入鎖避免不同使用者同時補欄位。
    $schemaReady = (int)$pdo->query('PRAGMA user_version')->fetchColumn() >= 5;
    if (!$schemaReady) {
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $cols = array_column($pdo->query('PRAGMA table_info(assets)')->fetchAll(), 'name');
        if (!in_array('year_day', $cols, true)) {
            $pdo->exec("ALTER TABLE assets ADD COLUMN year_day TEXT NOT NULL DEFAULT ''");
            $pdo->exec("UPDATE assets SET year_day = substr(taken_at, 1, 10) WHERE year_day = ''");
        }
        if (!in_array('note', $cols, true)) {
            $pdo->exec("ALTER TABLE assets ADD COLUMN note TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('gps_source', $cols, true)) {
            $pdo->exec("ALTER TABLE assets ADD COLUMN gps_source TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS albums (
                id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                title TEXT NOT NULL, created_at TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS album_items (
                album_id TEXT NOT NULL REFERENCES albums(id) ON DELETE CASCADE,
                asset_id TEXT NOT NULL REFERENCES assets(id) ON DELETE CASCADE,
                PRIMARY KEY(album_id, asset_id)
            );
            CREATE INDEX IF NOT EXISTS idx_album_items_asset ON album_items(asset_id);
            CREATE INDEX IF NOT EXISTS idx_albums_user ON albums(user_id);
            CREATE TABLE IF NOT EXISTS collections (
                id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                title TEXT NOT NULL, created_at TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS collection_albums (
                collection_id TEXT NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                album_id TEXT NOT NULL REFERENCES albums(id) ON DELETE CASCADE,
                PRIMARY KEY(collection_id, album_id)
            );
            CREATE INDEX IF NOT EXISTS idx_collection_albums_album ON collection_albums(album_id);
            CREATE INDEX IF NOT EXISTS idx_collections_user ON collections(user_id);
        SQL);
        $pdo->exec('PRAGMA user_version = 5');
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
    }

    return $pdo;
}

function uuidv4(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function is_valid_uuid(string $id): bool {
    return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $id) === 1;
}

// A device-originated browser session remains valid only while its device is authorized.
function device_session_valid(PDO $db, string $uid): bool {
    if (!isset($_SESSION['sync_device_id'])) return true;
    $s=$db->prepare('SELECT 1 FROM sync_web_access w JOIN sync_devices d ON d.id=w.device_id WHERE d.id=? AND d.user_id=?');
    $s->execute([$_SESSION['sync_device_id'],$uid]);
    return (bool)$s->fetchColumn();
}
function current_user(PDO $db): ?array {
    $uid = $_SESSION['user_id'] ?? null;
    if (!is_string($uid) || !is_valid_uuid($uid)) return null;
    if (!device_session_valid($db,$uid)) { $_SESSION=[]; return null; }
    $stmt = $db->prepare('SELECT id, username, role, created_at FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$uid]);
    $u = $stmt->fetch();
    if (!$u) { $_SESSION = []; return null; }
    return $u;
}

function require_auth(PDO $db): array {
    $u = current_user($db);
    if (!$u) fail('請先登入。', 401);
    return $u;
}

// Native upload credentials are intentionally NOT accepted by require_auth()/admin or media reads.
function sync_device_auth(PDO $db): array {
    $token = $_SERVER['HTTP_X_MINI_ALBUM_TOKEN'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) fail('裝置授權碼無效。', 401);
    $s=$db->prepare('SELECT d.id AS device_id,d.name AS device_name,u.id,u.username FROM sync_devices d JOIN users u ON u.id=d.user_id WHERE d.token_hash=?');
    $s->execute([hash('sha256',$token)]); $user=$s->fetch();
    if (!$user) fail('裝置授權已撤銷或無效，請重新配對。',401);
    $db->prepare("UPDATE sync_devices SET last_used_at=? WHERE id=? AND (last_used_at IS NULL OR last_used_at<?)")->execute([gmdate('c'),$user['device_id'],gmdate('c',time()-60)]);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    return $user;
}
function require_upload_auth(PDO $db): array {
    return isset($_SERVER['HTTP_X_MINI_ALBUM_TOKEN']) ? sync_device_auth($db) : require_auth($db);
}

function require_admin(PDO $db): array {
    $u = require_auth($db);
    if ($u['role'] !== 'admin') fail('需要管理者權限。', 403);
    return $u;
}

// 新增的寫入 API 僅接受同源 JSON POST，避免跨站表單觸發寫入。
function json_body(): array {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Method Not Allowed', 405);
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('需要 JSON 格式。', 415);
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) fail('資料太大。', 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) fail('無效的 JSON。');
    return $body;
}

function owned_id(PDO $db, string $table, mixed $id, string $uid): string {
    if (!in_array($table, ['assets', 'albums', 'collections'], true) || !is_string($id) || !is_valid_uuid($id)) fail('無效的 ID。');
    $stmt = $db->prepare("SELECT 1 FROM $table WHERE id = ? AND user_id = ?");
    $stmt->execute([$id, $uid]);
    if (!$stmt->fetchColumn()) fail('找不到該項目。', 404);
    return $id;
}

function name_field(mixed $value): string {
    if (!is_string($value)) fail('請輸入名稱。');
    $value = trim($value);
    if ($value === '' || strlen($value) > 480 || preg_match('/[\x00-\x1f\x7f]/', $value)) fail('名稱不可空白、過長或含控制字元。');
    return $value;
}

function ids_field(mixed $value): array {
    if (!is_array($value) || count($value) > 5000) fail('每次最多操作 5000 個項目。');
    foreach ($value as $id) {
        if (!is_string($id) || !is_valid_uuid($id)) fail('無效的項目 ID。');
    }
    return array_values(array_unique($value));
}

// 所有資料以帳號限定，集合中的照片使用 EXISTS，避免同圖重複出現。
function asset_scope(PDO $db, string $uid): array {
    $where = 'WHERE assets.user_id = ?';
    $params = [$uid];
    $album = $_GET['album'] ?? '';
    $collection = $_GET['collection'] ?? '';
    if ($album !== '') {
        $id = owned_id($db, 'albums', $album, $uid);
        $where .= ' AND EXISTS (SELECT 1 FROM album_items ai WHERE ai.asset_id = assets.id AND ai.album_id = ?)';
        $params[] = $id;
    } elseif ($collection !== '') {
        $id = owned_id($db, 'collections', $collection, $uid);
        $where .= ' AND EXISTS (SELECT 1 FROM collection_albums ca JOIN albums al ON al.id = ca.album_id JOIN album_items ai ON ai.album_id = al.id WHERE ca.collection_id = ? AND ai.asset_id = assets.id AND al.user_id = assets.user_id)';
        $params[] = $id;
    }
    return [$where, $params];
}

function location_number(mixed $value, float $max): float {
    if (!is_numeric($value) || !is_finite((float)$value) || abs((float)$value) > $max) fail('GPS 座標超出範圍。');
    return round((float)$value, 6);
}

// ====== EXIF 數值解析 helper ======
function parse_rational(mixed $val): ?float {
    if ($val === null || $val === '') return null;
    if (is_numeric($val)) return (float)$val;
    if (is_string($val) && str_contains($val, '/')) {
        [$num, $den] = array_pad(explode('/', $val, 2), 2, '1');
        if (!is_numeric($num) || !is_numeric($den)) return null;
        $d = (float)$den; $n = (float)$num;
        return $d != 0.0 && is_finite($d) && is_finite($n) ? $n / $d : null;
    }
    return null;
}

function format_exposure(mixed $raw): ?string {
    $val = parse_rational($raw);
    if ($val === null || $val <= 0) return null;
    if ($val >= 1.0) return rtrim(rtrim(number_format($val, 1, '.', ''), '0'), '.') . 's';
    $denom = (int)round(1.0 / $val);
    return $denom > 0 ? "1/{$denom}s" : null;
}

function parse_exif_date(?string $raw): ?string {
    if (!$raw) return null;
    $raw = trim($raw);
    $dt = DateTimeImmutable::createFromFormat('Y:m:d H:i:s', $raw);
    if ($dt instanceof DateTimeImmutable) return $dt->format('Y-m-d\TH:i:s');
    $ts = strtotime($raw);
    return $ts !== false ? date('Y-m-d\TH:i:s', $ts) : null;
}

function parse_gps_coord(mixed $coordArray, mixed $ref, array $allowedRefs = ['N','S','E','W']): ?float {
    if (!is_array($coordArray) || count($coordArray) < 3 || !is_string($ref)) return null;
    $ref = strtoupper(trim($ref));
    if (!in_array($ref, $allowedRefs, true)) return null;
    $d = parse_rational($coordArray[0] ?? null);
    $m = parse_rational($coordArray[1] ?? null);
    $s = parse_rational($coordArray[2] ?? null);
    if ($d === null || $m === null || $s === null || !is_finite($d) || !is_finite($m) || !is_finite($s)
        || $d < 0 || $m < 0 || $m > 60 || $s < 0 || $s > 60) return null;
    $dec = $d + $m / 60 + $s / 3600;
    if ($dec > (in_array($ref, ['N','S'], true) ? 90 : 180)) return null;
    return round(in_array($ref, ['S','W'], true) ? -$dec : $dec, 6);
}

function extract_image_metadata(string $filePath): array {
    $meta = [
        'taken_at' => null, 'orientation' => 1, 'camera_make' => null,
        'camera_model' => null, 'lens_model' => null, 'focal_length' => null,
        'f_number' => null, 'exposure_time' => null, 'iso' => null,
        'gps_lat' => null, 'gps_lon' => null,
    ];
    if (!function_exists('exif_read_data')) return $meta;
    $exif = @exif_read_data($filePath, 'ANY_TAG', true);
    if (!is_array($exif)) return $meta;

    $ifd0 = $exif['IFD0'] ?? [];
    $ex   = $exif['EXIF'] ?? [];
    $gps  = $exif['GPS'] ?? [];

    $meta['orientation'] = (int)($ifd0['Orientation'] ?? 1);
    $meta['taken_at'] = parse_exif_date($ex['DateTimeOriginal'] ?? null)
        ?? parse_exif_date($ex['DateTimeDigitized'] ?? null)
        ?? parse_exif_date($ifd0['DateTime'] ?? null);

    $make = trim((string)($ifd0['Make'] ?? ''));
    $model = trim((string)($ifd0['Model'] ?? ''));
    $meta['camera_make'] = $make !== '' ? $make : null;
    $meta['camera_model'] = $model !== '' ? $model : null;

    $lens = trim((string)($ex['UndefinedTag:0xA434'] ?? ($ex['LensModel'] ?? '')));
    $meta['lens_model'] = $lens !== '' ? $lens : null;

    $fl = parse_rational($ex['FocalLength'] ?? null);
    if ($fl !== null && $fl > 0) $meta['focal_length'] = rtrim(rtrim(number_format($fl, 1, '.', ''), '0'), '.') . 'mm';

    $fn = parse_rational($ex['FNumber'] ?? null);
    if ($fn !== null && $fn > 0) $meta['f_number'] = 'f/' . rtrim(rtrim(number_format($fn, 1, '.', ''), '0'), '.');

    $meta['exposure_time'] = format_exposure($ex['ExposureTime'] ?? null);

    if (isset($ex['ISOSpeedRatings'])) {
        $isoVal = is_array($ex['ISOSpeedRatings']) ? reset($ex['ISOSpeedRatings']) : $ex['ISOSpeedRatings'];
        if (is_numeric($isoVal) && (int)$isoVal > 0) $meta['iso'] = (int)$isoVal;
    }
    if (isset($gps['GPSLatitude'], $gps['GPSLatitudeRef'], $gps['GPSLongitude'], $gps['GPSLongitudeRef'])) {
        $meta['gps_lat'] = parse_gps_coord($gps['GPSLatitude'], $gps['GPSLatitudeRef'], ['N','S']);
        $meta['gps_lon'] = parse_gps_coord($gps['GPSLongitude'], $gps['GPSLongitudeRef'], ['E','W']);
    }
    return $meta;
}

// GPS 全零常為隱私遮蔽的結果；只在使用者明確手動指定時允許 0,0。
function valid_auto_gps(mixed $lat, mixed $lon): bool {
    return is_numeric($lat) && is_numeric($lon) && is_finite((float)$lat) && is_finite((float)$lon)
        && abs((float)$lat) <= 90 && abs((float)$lon) <= 180
        && !((float)$lat == 0.0 && (float)$lon == 0.0);
}
function gps_missing_sql(): string {
    return "(gps_lat IS NULL OR gps_lon IS NULL OR gps_lat NOT BETWEEN -90 AND 90 OR gps_lon NOT BETWEEN -180 AND 180 OR (gps_lat=0 AND gps_lon=0 AND gps_source<>'manual'))";
}
// 只檢查屬於目前帳號的實際媒體，使用 PHP EXIF，不解碼圖片、不重新寫入照片。
function rescan_stored_gps(PDO $db, string $uid, array $row): bool {
    if (($row['media_type'] ?? '') !== 'image' || ($row['gps_source'] ?? '') === 'removed') return false;
    if (valid_auto_gps($row['gps_lat'], $row['gps_lon']) || ($row['gps_source'] ?? '') === 'manual') return false;
    $file = safe_asset_file($uid, $row['media_path']);
    if (!$file) return false;
    $meta = extract_image_metadata($file);
    if (!valid_auto_gps($meta['gps_lat'],$meta['gps_lon'])) return false;
    $fix=$db->prepare("UPDATE assets SET gps_lat=?,gps_lon=?,gps_source='stored-exif' WHERE id=? AND user_id=? AND gps_source<>'removed' AND ".gps_missing_sql());
    $fix->execute([$meta['gps_lat'],$meta['gps_lon'],$row['id'],$uid]);
    return $fix->rowCount()>0;
}

// ====== 支援 Range 串流（影片拖曳進度條必備）======
function serve_file_with_range(string $fullPath, string $mimeType, string $etag, bool $download = false, string $downloadName = 'file'): never {
    // 讀取已通過帳號驗證；釋放 session 鎖讓多張縮圖及其他 API 並行。
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Cache-Control: private, no-cache');
    header('ETag: ' . $etag);
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
        http_response_code(304);
        exit;
    }

    $size = filesize($fullPath);
    header('Content-Type: ' . $mimeType);
    header('Accept-Ranges: bytes');
    header('X-Content-Type-Options: nosniff');
    if ($download) {
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    }

    $start = 0;
    $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') $start = (int)$m[1];
        if ($m[2] !== '') $end = min($size - 1, (int)$m[2]);
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    }

    $length = $end - $start + 1;
    header('Content-Length: ' . $length);
    $fp = fopen($fullPath, 'rb');
    if ($fp === false) exit;
    fseek($fp, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = fread($fp, min(65536, $remaining));
        if ($chunk === false) break;
        echo $chunk;
        $remaining -= strlen($chunk);
    }
    fclose($fp);
    exit;
}

function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if (!is_array($items)) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $p = $dir . '/' . $item;
        if (is_dir($p)) rrmdir($p);
        else @unlink($p);
    }
    @rmdir($dir);
}

require_once __DIR__ . '/preview-lib.php';

// ====== 路由 ======
$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? '')));

if (in_array($action, ['preview', 'save_preview'], true)) preview_request($action);

if ($action === 'health') {
    $ext = check_extensions();
    $allOk = $ext['pdo_sqlite'] && $ext['exif'] && $ext['data_writable'];
    json_out(['ok' => $allOk, 'env' => $ext]);
}

$ext = check_extensions();
if (!$ext['pdo_sqlite']) fail('PHP 尚未啟用 pdo_sqlite 擴充模組。', 500);
$db = get_db();

switch ($action) {
    case 'auth_status': {
        $userCount = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $u = current_user($db);
        json_out([
            'ok'             => true,
            'setup_required' => ($userCount === 0),
            'logged_in'      => ($u !== null),
            'user'           => $u,
            'device_session' => $u !== null && isset($_SESSION['sync_device_id']),
        ]);
    }

    case 'setup': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) fail('系統已完成初始化，請直接登入。', 403);
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $username)) fail('帳號需為 3-32 字元的英數字、點、底線或連字號。');
        if (strlen($password) < 6) fail('密碼長度至少需 6 個字元。');

        $uid = uuidv4();
        $db->prepare('INSERT INTO users (id, username, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)')
           ->execute([$uid, $username, password_hash($password, PASSWORD_DEFAULT), 'admin', date('Y-m-d\TH:i:s')]);
        @mkdir(user_base_dir($uid) . '/photos', 0775, true);
        @mkdir(user_base_dir($uid) . '/thumbs', 0775, true);
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['user_id'] = $uid;
        json_out(['ok' => true, 'user' => ['id' => $uid, 'username' => $username, 'role' => 'admin']]);
    }

    case 'login': {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $stmt = $db->prepare('SELECT id, username, password_hash, role FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([trim((string)($body['username'] ?? ''))]);
        $u = $stmt->fetch();
        if (!$u || !password_verify((string)($body['password'] ?? ''), $u['password_hash'])) fail('帳號或密碼錯誤。', 401);
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['user_id'] = $u['id'];
        json_out(['ok' => true, 'user' => ['id' => $u['id'], 'username' => $u['username'], 'role' => $u['role']]]);
    }

    case 'logout': {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        json_out(['ok' => true]);
    }

    case 'admin_users': {
        require_admin($db);
        $rows = $db->query(<<<'SQL'
            SELECT u.id, u.username, u.role, u.created_at,
                   COUNT(a.id) AS asset_count,
                   COALESCE(SUM(a.compressed_size), 0) AS used_bytes
            FROM users u
            LEFT JOIN assets a ON a.user_id = u.id
            GROUP BY u.id
            ORDER BY u.created_at ASC
        SQL)->fetchAll();
        foreach ($rows as &$r) {
            $r['asset_count'] = (int)$r['asset_count'];
            $r['used_bytes'] = (int)$r['used_bytes'];
        }
        json_out(['ok' => true, 'users' => $rows]);
    }

    case 'admin_create_user': {
        require_admin($db);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $role = ($body['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $username)) fail('帳號需為 3-32 字元的英數字、點、底線或連字號。');
        if (strlen($password) < 6) fail('密碼長度至少需 6 個字元。');

        $chk = $db->prepare('SELECT 1 FROM users WHERE username = ? LIMIT 1');
        $chk->execute([$username]);
        if ($chk->fetchColumn()) fail('此帳號已存在。', 409);

        $uid = uuidv4();
        $db->prepare('INSERT INTO users (id, username, password_hash, role, created_at) VALUES (?, ?, ?, ?, ?)')
           ->execute([$uid, $username, password_hash($password, PASSWORD_DEFAULT), $role, date('Y-m-d\TH:i:s')]);
        @mkdir(user_base_dir($uid) . '/photos', 0775, true);
        @mkdir(user_base_dir($uid) . '/thumbs', 0775, true);
        json_out(['ok' => true, 'user' => ['id' => $uid, 'username' => $username, 'role' => $role]]);
    }

    case 'admin_delete_user': {
        $admin = require_admin($db);
        if ($_SERVER['REQUEST_METHOD'] !== 'DELETE' && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        $targetId = (string)($_GET['id'] ?? $_POST['id'] ?? '');
        if (!is_valid_uuid($targetId)) fail('無效的使用者 ID。');
        if ($targetId === $admin['id']) fail('無法刪除目前登入的管理者帳號。');
        $del = $db->prepare('DELETE FROM users WHERE id = ?');
        $del->execute([$targetId]);
        if ($del->rowCount() === 0) fail('找不到該使用者。', 404);
        $dir = realpath(user_base_dir($targetId));
        $usersReal = realpath(USERS_DIR);
        if ($dir && $usersReal && str_starts_with($dir, $usersReal . DIRECTORY_SEPARATOR)) rrmdir($dir);
        json_out(['ok' => true, 'deleted' => $targetId]);
    }

    // Signed-in browser creates/revokes upload-only device tokens. Plaintext is returned once.
    case 'sync_device_create': {
        $u=require_auth($db);$body=json_body();$name=name_field($body['name']??'');
        $count=$db->prepare('SELECT COUNT(*) FROM sync_devices WHERE user_id=?');$count->execute([$u['id']]);
        if ((int)$count->fetchColumn()>=30) fail('每個帳號最多 30 個裝置，請撤銷不用的裝置。',409);
        $id=uuidv4();$token=bin2hex(random_bytes(32));
        $db->prepare('INSERT INTO sync_devices(id,user_id,name,token_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,$u['id'],$name,hash('sha256',$token),gmdate('c')]);
        header('Cache-Control: no-store');json_out(['ok'=>true,'id'=>$id,'token'=>$token,'name'=>$name]);
    }
    case 'sync_devices': {
        $u=require_auth($db);$s=$db->prepare('SELECT d.id,d.name,d.created_at,d.last_used_at,EXISTS(SELECT 1 FROM sync_web_access w WHERE w.device_id=d.id) AS web_login FROM sync_devices d WHERE d.user_id=? ORDER BY d.created_at DESC');
        $s->execute([$u['id']]);header('Cache-Control: no-store');json_out(['ok'=>true,'devices'=>$s->fetchAll()]);
    }
    case 'sync_device_revoke': {
        $u=require_auth($db);$body=json_body();$id=$body['id']??'';
        if (!is_string($id)||!is_valid_uuid($id)) fail('裝置 ID 無效。');
        $s=$db->prepare('DELETE FROM sync_devices WHERE id=? AND user_id=?');$s->execute([$id,$u['id']]);
        if (!$s->rowCount()) fail('找不到裝置。',404);json_out(['ok'=>true]);
    }
    // Browser-approved pairing. No account password or long-lived credential travels in a URL.
    case 'sync_pair_start': {
        if (!$isHttps) fail('裝置配對需要 HTTPS。',403);
        $body=json_body();$name=name_field($body['name']??'');
        $id=uuidv4();$secret=bin2hex(random_bytes(32));$now=time();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('DELETE FROM sync_pair_requests WHERE expires_at<=?')->execute([$now]);
            if ((int)$db->query('SELECT COUNT(*) FROM sync_pair_requests')->fetchColumn()>=100) {
                $db->exec('ROLLBACK');fail('裝置配對忙碌，請稍後再試。',429);
            }
            $db->prepare('INSERT INTO sync_pair_requests(id,secret_hash,name,expires_at) VALUES(?,?,?,?)')->execute([$id,hash('sha256',$secret),$name,$now+300]);
            $db->exec('COMMIT');
        } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
        header('Cache-Control: no-store');
        json_out(['ok'=>true,'request_id'=>$id,'secret'=>$secret,'expires_in'=>300]);
    }
    case 'sync_pair_info': {
        if (!$isHttps) fail('裝置配對需要 HTTPS。',403);
        $u=require_auth($db);$body=json_body();$id=$body['id']??'';
        if (isset($_SESSION['sync_device_id'])) fail('請先以帳密登入網頁，才可允許新裝置。',403);
        if (!is_string($id)||!is_valid_uuid($id)) fail('裝置請求無效。');
        $q=$db->prepare('SELECT name FROM sync_pair_requests WHERE id=? AND expires_at>? AND approved_device IS NULL');
        $q->execute([$id,time()]);$r=$q->fetch();
        if (!$r) fail('配對已完成或逾時，請回 APP 重新配對。',404);
        header('Cache-Control: no-store');json_out(['ok'=>true,'name'=>$r['name'],'username'=>$u['username'],'code'=>strtoupper(substr($id,0,6))]);
    }
    case 'sync_pair_approve': {
        if (!$isHttps) fail('裝置配對需要 HTTPS。',403);
        $u=require_auth($db);$body=json_body();$id=$body['id']??'';
        if (isset($_SESSION['sync_device_id'])) fail('請先以帳密登入網頁，才可允許新裝置。',403);
        if (!is_string($id)||!is_valid_uuid($id)) fail('裝置請求無效。');
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q=$db->prepare('SELECT secret_hash,name FROM sync_pair_requests WHERE id=? AND expires_at>? AND approved_device IS NULL');
            $q->execute([$id,time()]);$r=$q->fetch();
            if (!$r) { $db->exec('ROLLBACK');fail('配對已完成或逾時。',404); }
            $q=$db->prepare('SELECT COUNT(*) FROM sync_devices WHERE user_id=?');$q->execute([$u['id']]);
            if ((int)$q->fetchColumn()>=30) { $db->exec('ROLLBACK');fail('已達裝置上限，請先撤銷不用的裝置。',409); }
            $db->prepare('INSERT INTO sync_devices(id,user_id,name,token_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,$u['id'],$r['name'],$r['secret_hash'],gmdate('c')]);
            $db->prepare('INSERT INTO sync_web_access(device_id) VALUES(?)')->execute([$id]);
            $db->prepare('UPDATE sync_pair_requests SET approved_device=? WHERE id=?')->execute([$id,$id]);
            $db->exec('COMMIT');
        } catch(Throwable $e) { $db->exec('ROLLBACK');throw $e; }
        header('Cache-Control: no-store');json_out(['ok'=>true]);
    }
    case 'sync_pair_status': {
        if (!$isHttps) fail('裝置配對需要 HTTPS。',403);
        $body=json_body();$id=$body['id']??'';$secret=$_SERVER['HTTP_X_MINI_ALBUM_TOKEN']??'';
        if (!is_string($id)||!is_valid_uuid($id)||!is_string($secret)||!preg_match('/^[a-f0-9]{64}$/D',$secret)) fail('裝置請求無效。',401);
        $q=$db->prepare('SELECT r.approved_device,d.user_id,u.username FROM sync_pair_requests r LEFT JOIN sync_devices d ON d.id=r.approved_device LEFT JOIN users u ON u.id=d.user_id WHERE r.id=? AND r.secret_hash=? AND r.expires_at>?');
        $q->execute([$id,hash('sha256',$secret),time()]);$r=$q->fetch();
        if (!$r) fail('配對逾時或已撤銷。',404);
        header('Cache-Control: no-store');json_out(['ok'=>true,'approved'=>$r['approved_device']!==null,'device_id'=>$r['approved_device'],'user_id'=>$r['user_id'],'username'=>$r['username']]);
    }
    case 'sync_web_ticket': {
        if (!$isHttps) fail('網頁登入需要 HTTPS。',403);
        json_body();$u=sync_device_auth($db);
        $ticket=bin2hex(random_bytes(32));$now=time();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q=$db->prepare('SELECT 1 FROM sync_web_access WHERE device_id=?');$q->execute([$u['device_id']]);
            if (!$q->fetchColumn()) { $db->exec('ROLLBACK');fail('此裝置只允許上傳，請以網頁許可方式重新配對。',403); }
            $db->prepare('DELETE FROM sync_web_tickets WHERE expires_at<=? OR device_id=?')->execute([$now,$u['device_id']]);
            $db->prepare('INSERT INTO sync_web_tickets(ticket_hash,device_id,expires_at) VALUES(?,?,?)')->execute([hash('sha256',$ticket),$u['device_id'],$now+60]);
            $db->exec('COMMIT');
        } catch(Throwable $e) { $db->exec('ROLLBACK');throw $e; }
        header('Cache-Control: no-store');json_out(['ok'=>true,'ticket'=>$ticket]);
    }
    case 'sync_web_login': {
        if (!$isHttps) fail('網頁登入需要 HTTPS。',403);
        $body=json_body();$ticket=$body['ticket']??'';
        if (!is_string($ticket)||!preg_match('/^[a-f0-9]{64}$/D',$ticket)) fail('登入憑證無效。',401);
        $hash=hash('sha256',$ticket);
        $db->exec('BEGIN IMMEDIATE');
        try {
            $q=$db->prepare('SELECT d.id,d.user_id FROM sync_web_tickets t JOIN sync_web_access w ON w.device_id=t.device_id JOIN sync_devices d ON d.id=w.device_id WHERE t.ticket_hash=? AND t.expires_at>?');
            $q->execute([$hash,time()]);$r=$q->fetch();
            if (!$r) { $db->exec('ROLLBACK');fail('登入憑證已失效，請回 APP 再開啟一次。',401); }
            $db->prepare('DELETE FROM sync_web_tickets WHERE ticket_hash=?')->execute([$hash]);
            $db->exec('COMMIT');
        } catch(Throwable $e) { $db->exec('ROLLBACK');throw $e; }
        session_regenerate_id(true);$_SESSION=['user_id'=>$r['user_id'],'sync_device_id'=>$r['id']];
        header('Cache-Control: no-store');json_out(['ok'=>true]);
    }
    case 'sync_ping': {
        $u=sync_device_auth($db);header('Cache-Control: no-store');
        json_out(['ok'=>true,'protocol'=>1,'user_id'=>$u['id'],'username'=>$u['username'],'device_id'=>$u['device_id'],'device_name'=>$u['device_name'],'max_upload_bytes'=>MAX_UPLOAD_BYTES]);
    }

    case 'check': {
        $user = require_upload_auth($db);
        $body = json_body();
        if (!is_array($body['hashes']??null)||count($body['hashes'])>500) fail('每次最多驗證 500 組雜湊。');
        $clean = [];
        foreach (($body['hashes'] ?? []) as $h) {
            if (is_string($h) && preg_match('/^[a-fA-F0-9]{64}$/', $h)) $clean[] = strtolower($h);
        }
        $clean = array_values(array_unique($clean));
        if (!$clean) json_out(['ok' => true, 'missing' => [], 'existing_count' => 0]);

        $ph = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $db->prepare("SELECT original_hash FROM assets WHERE user_id = ? AND original_hash IN ($ph)");
        $stmt->execute(array_merge([$user['id']], $clean));
        $existing = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
        $missing = array_values(array_filter($clean, static fn(string $h): bool => !isset($existing[$h])));
        json_out(['ok' => true, 'missing' => $missing, 'existing_count' => count($existing)]);
    }

    // 只在使用者勾選修復時補登同一帳號、相同原檔雜湊且缺失 GPS 的照片。
    case 'repair_gps': {
        $user = require_auth($db);
        $body = json_body();
        $hash = $body['hash'] ?? '';
        if (!is_string($hash) || !preg_match('/^[a-fA-F0-9]{64}$/', $hash)) fail('無效的原檔雜湊。');
        $lat = location_number($body['lat'] ?? null, 90);
        $lon = location_number($body['lon'] ?? null, 180);
        if (!valid_auto_gps($lat,$lon)) fail('原始檔的 GPS 無效或全零。');
        $stmt = $db->prepare("UPDATE assets SET gps_lat=?, gps_lon=?,gps_source='repaired-original' WHERE user_id=? AND original_hash=? AND media_type='image' AND ".gps_missing_sql());
        $stmt->execute([$lat, $lon, $user['id'], strtolower($hash)]);
        json_out(['ok'=>true, 'updated'=>$stmt->rowCount()]);
    }

    // 接收前端「已判斷/已壓縮」的檔案與縮圖，Server 僅負責存檔與寫入 EXIF/DB（極低負載）
    case 'upload': {
        $user = require_upload_auth($db);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) fail('未收到上傳檔案 (file)。');

        $file = $_FILES['file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $c = (int)($file['error'] ?? -1);
            fail($c === UPLOAD_ERR_INI_SIZE || $c === UPLOAD_ERR_FORM_SIZE
                ? '檔案超過 PHP 上傳大小限制。' : "上傳錯誤 (代碼 {$c})。", 400);
        }

        $tmpPath = (string)$file['tmp_name'];
        $storedSize = (int)filesize($tmpPath);
        if ($storedSize <= 0 || $storedSize > MAX_UPLOAD_BYTES) fail('檔案大小異常或超過上限。');

        $origName = basename((string)($_POST['orig_filename'] ?? $file['name'] ?? 'upload.bin'));
        $fileExt = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!$fileExt) $fileExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // 優先採用前端算好的「原圖 SHA-256」去重（因為前端可能已先壓縮）
        $clientHash = strtolower(trim((string)($_POST['orig_hash'] ?? '')));
        $origHash = preg_match('/^[a-f0-9]{64}$/', $clientHash)
            ? $clientHash
            : strtolower((string)hash_file('sha256', $tmpPath));

        $dupStmt = $db->prepare('SELECT id, filename, media_type, taken_at, orig_size, compressed_size FROM assets WHERE user_id = ? AND original_hash = ? LIMIT 1');
        $dupStmt->execute([$user['id'], $origHash]);
        if ($dup = $dupStmt->fetch()) {
            $repaired = false;
            $lat = $_POST['gps_lat'] ?? null;
            $lon = $_POST['gps_lon'] ?? null;
            if (!isset($user['device_id']) && ($_POST['repair_missing_gps'] ?? '') === '1'
                && valid_auto_gps($lat,$lon)) {
                $fix = $db->prepare("UPDATE assets SET gps_lat=?,gps_lon=?,gps_source='repaired-original' WHERE id=? AND user_id=? AND media_type='image' AND ".gps_missing_sql());
                $fix->execute([round((float)$lat,6),round((float)$lon,6),$dup['id'],$user['id']]);
                $repaired = $fix->rowCount() > 0;
            }
            json_out(['ok' => true, 'duplicate' => true, 'gps_repaired'=>$repaired, 'asset' => $dup]);
        }

        $imgInfo = @getimagesize($tmpPath);
        $isImage = $imgInfo && in_array($imgInfo[2], IMAGE_TYPES, true);
        $isVideo = !$isImage && in_array($fileExt, VIDEO_EXTS, true);
        if (!$isImage && !$isVideo) {
            fail('不支援的檔案格式。');
        }

        $origSize = (isset($_POST['orig_size']) && is_numeric($_POST['orig_size']) && (int)$_POST['orig_size'] > 0)
            ? (int)$_POST['orig_size'] : $storedSize;
        $bpp = (isset($_POST['bpp']) && is_numeric($_POST['bpp'])) ? round((float)$_POST['bpp'], 3) : null;
        $duration = (isset($_POST['duration']) && is_numeric($_POST['duration'])) ? round((float)$_POST['duration'], 2) : null;
        $compStatus = trim((string)($_POST['compression_status'] ?? 'client_uploaded'));
        $exifPreserved = (int)($_POST['exif_preserved'] ?? 0);

        $id = uuidv4();
        $meta = $isImage && ($imgInfo[2] === IMAGETYPE_JPEG) ? extract_image_metadata($tmpPath) : [
            'taken_at' => null, 'orientation' => 1, 'camera_make' => null,
            'camera_model' => null, 'lens_model' => null, 'focal_length' => null,
            'f_number' => null, 'exposure_time' => null, 'iso' => null,
            'gps_lat' => null, 'gps_lon' => null,
        ];
        $inputGps = $_POST['gps_input_status'] ?? '';
        if (!is_string($inputGps)) $inputGps='';
        $gpsSource = $isImage ? (in_array($inputGps,['missing','invalid','zero','unreadable'],true) ? $inputGps : 'unknown') : '';
        if ($isImage) {
            if (valid_auto_gps($meta['gps_lat'],$meta['gps_lon'])) {
                $gpsSource='embedded-exif';
            } else {
                $lat=$_POST['gps_lat']??null; $lon=$_POST['gps_lon']??null;
                if (valid_auto_gps($lat,$lon)) {
                    $meta['gps_lat']=round((float)$lat,6);$meta['gps_lon']=round((float)$lon,6);
                    $gpsSource=$inputGps==='xmp'?'original-xmp':($inputGps==='exif'?'original-exif':'original');
                } else {
                    if ((is_numeric($lat)&&is_numeric($lon)&&(float)$lat==0.0&&(float)$lon==0.0)
                        ||($meta['gps_lat']!==null&&$meta['gps_lon']!==null&&(float)$meta['gps_lat']==0.0&&(float)$meta['gps_lon']==0.0)) $gpsSource='zero';
                    $meta['gps_lat']=null;$meta['gps_lon']=null;
                }
            }
        }
        if ($isVideo && valid_auto_gps($_POST['gps_lat']??null,$_POST['gps_lon']??null)) {
            $meta['gps_lat']=round((float)$_POST['gps_lat'],6);$meta['gps_lon']=round((float)$_POST['gps_lon'],6);
            $gpsSource='original-video';
        }
        if ($isImage && $imgInfo[2] === IMAGETYPE_JPEG && $meta['camera_model'] !== null) {
            $exifPreserved = 1;
        }

        $fallbackTs = null;
        if (!empty($_POST['taken_at']) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', (string)$_POST['taken_at'])) {
            $fallbackTs = (string)$_POST['taken_at'];
        } elseif (isset($_POST['last_modified']) && is_numeric($_POST['last_modified'])) {
            $tsSec = (int)round(((float)$_POST['last_modified']) / 1000);
            if ($tsSec > 946684800 && $tsSec < 4102444800) {
                $fallbackTs = date('Y-m-d\TH:i:s', $tsSec);
            }
        }
        $takenAt = $meta['taken_at'] ?? $fallbackTs ?? date('Y-m-d\TH:i:s');
        $yearMonth = substr($takenAt, 0, 7);
        $yearDay   = substr($takenAt, 0, 10);
        $yearDir   = substr($takenAt, 0, 4);
        $monthDir  = substr($takenAt, 5, 2);

        $userBase = user_base_dir($user['id']);
        $photoDirAbs = "{$userBase}/photos/{$yearDir}/{$monthDir}";
        $thumbDirAbs = "{$userBase}/thumbs/{$yearDir}/{$monthDir}";
        foreach ([$photoDirAbs, $thumbDirAbs] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) fail('無法建立儲存目錄。', 500);
        }

        if ($isImage) {
            $mimeMap = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_WEBP => ['webp', 'image/webp'], IMAGETYPE_GIF => ['gif', 'image/gif']];
            [$saveExt, $mimeType] = $mimeMap[$imgInfo[2]] ?? ['jpg', 'image/jpeg'];
            $width = (int)$imgInfo[0];
            $height = (int)$imgInfo[1];
            $mediaType = 'image';
        } else {
            $saveExt = in_array($fileExt, VIDEO_EXTS, true) ? $fileExt : 'mp4';
            $mimeMap = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', '3gp' => 'video/3gpp'];
            $mimeType = $mimeMap[$saveExt] ?? 'video/mp4';
            $width = (int)($_POST['width'] ?? 0);
            $height = (int)($_POST['height'] ?? 0);
            $mediaType = 'video';
        }

        $relMedia = "users/{$user['id']}/photos/{$yearDir}/{$monthDir}/{$id}.{$saveExt}";
        $absMedia = DATA_DIR . '/' . $relMedia;
        if (!move_uploaded_file($tmpPath, $absMedia)) {
            if (!@copy($tmpPath, $absMedia)) fail('儲存檔案失敗。', 500);
        }

        // 儲存前端產生好的縮圖（圖片與影片共用，免 server CPU）
        $relThumb = null;
        if (isset($_FILES['thumb']) && is_array($_FILES['thumb']) && ($_FILES['thumb']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $thumbRelCandidate = "users/{$user['id']}/thumbs/{$yearDir}/{$monthDir}/{$id}.jpg";
            $thumbAbsCandidate = DATA_DIR . '/' . $thumbRelCandidate;
            if (move_uploaded_file((string)$_FILES['thumb']['tmp_name'], $thumbAbsCandidate)) {
                $relThumb = $thumbRelCandidate;
            }
        }

        // 若前端未附縮圖且是圖片，後端用 GD 補一張
        if ($relThumb === null && $isImage && extension_loaded('gd')) {
            $raw = @file_get_contents($absMedia);
            $src = $raw ? @imagecreatefromstring($raw) : false;
            if ($src instanceof GdImage) {
                $sw = imagesx($src); $sh = imagesy($src);
                $sc = min(1.0, THUMB_LONG_EDGE / max($sw, $sh));
                $dw = max(1, (int)round($sw * $sc)); $dh = max(1, (int)round($sh * $sc));
                $dst = imagecreatetruecolor($dw, $dh);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
                $thumbRelCandidate = "users/{$user['id']}/thumbs/{$yearDir}/{$monthDir}/{$id}.jpg";
                if (@imagejpeg($dst, DATA_DIR . '/' . $thumbRelCandidate, THUMB_QUALITY)) {
                    $relThumb = $thumbRelCandidate;
                }
                imagedestroy($dst);
                imagedestroy($src);
            }
        }

        $ins = $db->prepare(<<<'SQL'
            INSERT INTO assets (
                id, user_id, media_type, mime_type, original_hash, filename,
                taken_at, year_month, year_day, width, height, duration,
                orig_size, compressed_size, bpp, compression_status,
                camera_make, camera_model, lens_model,
                focal_length, f_number, exposure_time, iso,
                gps_lat, gps_lon, gps_source, media_path, thumb_path,
                exif_preserved, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        SQL);
        try { $ins->execute([
            $id, $user['id'], $mediaType, $mimeType, $origHash, $origName,
            $takenAt, $yearMonth, $yearDay, $width, $height, $duration,
            $origSize, $storedSize, $bpp, $compStatus,
            $meta['camera_make'], $meta['camera_model'], $meta['lens_model'],
            $meta['focal_length'], $meta['f_number'], $meta['exposure_time'], $meta['iso'],
            $meta['gps_lat'], $meta['gps_lon'], $gpsSource, $relMedia, $relThumb,
            $exifPreserved, date('Y-m-d\TH:i:s'),
        ]); } catch (PDOException $e) {
            @unlink($absMedia);
            if ($relThumb!==null) @unlink(DATA_DIR.'/'.$relThumb);
            $dupStmt->execute([$user['id'],$origHash]);
            if ($dup=$dupStmt->fetch()) json_out(['ok'=>true,'duplicate'=>true,'gps_repaired'=>false,'asset'=>$dup]);
            throw $e;
        }

        // 新版瀏覽器另附微型預覽，存檔即可、NAS 不需解碼。
        $hasPreview = preview_from_upload($user['id'], $id);

        json_out([
            'ok'        => true,
            'duplicate' => false,
            'asset'     => [
                'id'                 => $id,
                'media_type'         => $mediaType,
                'filename'           => $origName,
                'taken_at'           => $takenAt,
                'orig_size'          => $origSize,
                'compressed_size'    => $storedSize,
                'bpp'                => $bpp,
                'compression_status' => $compStatus,
                'exif_preserved'     => (bool)$exifPreserved,
                'has_thumb'          => ($relThumb !== null),
                'has_preview'        => $hasPreview,
                'gps_saved'          => valid_auto_gps($meta['gps_lat'],$meta['gps_lon']),
                'gps_source'         => $gpsSource,
                'gps_lat'            => $meta['gps_lat'],
                'gps_lon'            => $meta['gps_lon'],
            ],
        ]);
    }

    case 'save_note': {
        $user = require_auth($db);
        $body = json_body();
        $id = owned_id($db, 'assets', $body['id'] ?? null, $user['id']);
        $note = $body['note'] ?? null;
        if (!is_string($note) || strlen($note) > 16000) fail('備註過長（最多 16000 位元組）。');
        $db->prepare('UPDATE assets SET note = ? WHERE id = ? AND user_id = ?')->execute([$note, $id, $user['id']]);
        json_out(['ok' => true, 'note' => $note]);
    }

    case 'save_location': {
        $user = require_auth($db);
        $body = json_body();
        $id = owned_id($db, 'assets', $body['id'] ?? null, $user['id']);
        if (!array_key_exists('lat', $body) || !array_key_exists('lon', $body)) fail('請提供完整座標。');
        $lat = $body['lat']; $lon = $body['lon'];
        if ($lat !== null || $lon !== null) {
            $lat = location_number($lat, 90);
            $lon = location_number($lon, 180);
        }
        $source = $lat === null ? 'removed' : (($body['source'] ?? '')==='original-file'?'repaired-original':'manual');
        if ($source==='repaired-original' && !valid_auto_gps($lat,$lon)) fail('原始檔 GPS 無效。');
        $db->prepare('UPDATE assets SET gps_lat = ?, gps_lon = ?, gps_source=? WHERE id = ? AND user_id = ?')->execute([$lat, $lon, $source, $id, $user['id']]);
        json_out(['ok' => true, 'lat' => $lat, 'lon' => $lon, 'source'=>$source]);
    }

    // 使用者主動要求時才掃描已入庫且缺少定位的照片。按 ID 分批，不解碼影像。
    case 'rescan_gps': {
        $user=require_auth($db);$body=json_body();
        if (!function_exists('exif_read_data')) fail('請在 NAS 的 PHP 設定啟用 exif 擴充。');
        if (!empty($body['id'])) {
            $id=owned_id($db,'assets',$body['id'],$user['id']);
            $s=$db->prepare('SELECT id,media_type,media_path,gps_lat,gps_lon,gps_source FROM assets WHERE id=? AND user_id=?');
            $s->execute([$id,$user['id']]);$row=$s->fetch();
            if (!$row) fail('找不到照片。',404);
            $updated=rescan_stored_gps($db,$user['id'],$row);
            $s->execute([$id,$user['id']]);$row=$s->fetch();
            if (!$row) fail('找不到照片。',404);
            if ($row['gps_source']!=='manual' && !valid_auto_gps($row['gps_lat'],$row['gps_lon'])) {
                if ($row['gps_lat']!==null&&$row['gps_lon']!==null&&(float)$row['gps_lat']==0.0&&(float)$row['gps_lon']==0.0) $row['gps_source']='zero';
                $row['gps_lat']=null;$row['gps_lon']=null;
            }
            json_out(['ok'=>true,'updated'=>$updated,'lat'=>$row['gps_lat'],'lon'=>$row['gps_lon'],'source'=>$row['gps_source']]);
        }
        $after=$body['after']??'';
        if (!is_string($after)||($after!==''&&!is_valid_uuid($after))) fail('無效的掃描游標。');
        $stmt=$db->prepare("SELECT id,media_type,media_path,gps_lat,gps_lon,gps_source FROM assets WHERE user_id=? AND id>? AND media_type='image' AND gps_source<>'removed' AND ".gps_missing_sql()." ORDER BY id LIMIT 25");
        $stmt->execute([$user['id'],$after]);$rows=$stmt->fetchAll();$updated=0;
        foreach ($rows as $row) { if (rescan_stored_gps($db,$user['id'],$row)) $updated++; $after=$row['id']; }
        json_out(['ok'=>true,'checked'=>count($rows),'updated'=>$updated,'next'=>$after,'done'=>count($rows)<25]);
    }

    case 'albums': {
        $user = require_auth($db);
        $stmt = $db->prepare(<<<'SQL'
            SELECT al.id, al.title, al.created_at, COUNT(a.id) AS item_count,
                   (SELECT aa.id FROM album_items x JOIN assets aa ON aa.id=x.asset_id
                    WHERE x.album_id=al.id AND aa.user_id=al.user_id
                    ORDER BY aa.taken_at DESC, aa.id DESC LIMIT 1) AS cover_id,
                   (SELECT aa.thumb_path IS NOT NULL FROM album_items x JOIN assets aa ON aa.id=x.asset_id
                    WHERE x.album_id=al.id AND aa.user_id=al.user_id
                    ORDER BY aa.taken_at DESC, aa.id DESC LIMIT 1) AS cover_thumb
            FROM albums al LEFT JOIN album_items ai ON ai.album_id=al.id
            LEFT JOIN assets a ON a.id=ai.asset_id AND a.user_id=al.user_id
            WHERE al.user_id=? GROUP BY al.id ORDER BY al.created_at DESC, al.id DESC
        SQL);
        $stmt->execute([$user['id']]);
        json_out(['ok' => true, 'albums' => $stmt->fetchAll()]);
    }

    case 'collections': {
        $user = require_auth($db);
        $stmt = $db->prepare(<<<'SQL'
            SELECT c.id, c.title, c.created_at, COUNT(DISTINCT al.id) AS album_count,
                   COUNT(DISTINCT a.id) AS item_count,
                   (SELECT aa.id FROM collection_albums x JOIN albums ax ON ax.id=x.album_id
                    JOIN album_items i ON i.album_id=ax.id JOIN assets aa ON aa.id=i.asset_id
                    WHERE x.collection_id=c.id AND ax.user_id=c.user_id AND aa.user_id=c.user_id
                    ORDER BY aa.taken_at DESC, aa.id DESC LIMIT 1) AS cover_id,
                   (SELECT aa.thumb_path IS NOT NULL FROM collection_albums x JOIN albums ax ON ax.id=x.album_id
                    JOIN album_items i ON i.album_id=ax.id JOIN assets aa ON aa.id=i.asset_id
                    WHERE x.collection_id=c.id AND ax.user_id=c.user_id AND aa.user_id=c.user_id
                    ORDER BY aa.taken_at DESC, aa.id DESC LIMIT 1) AS cover_thumb
            FROM collections c LEFT JOIN collection_albums ca ON ca.collection_id=c.id
            LEFT JOIN albums al ON al.id=ca.album_id AND al.user_id=c.user_id
            LEFT JOIN album_items ai ON ai.album_id=al.id
            LEFT JOIN assets a ON a.id=ai.asset_id AND a.user_id=c.user_id
            WHERE c.user_id=? GROUP BY c.id ORDER BY c.created_at DESC, c.id DESC
        SQL);
        $stmt->execute([$user['id']]);
        $rows = $stmt->fetchAll();
        $stmt = $db->prepare('SELECT ca.collection_id, ca.album_id FROM collection_albums ca JOIN collections c ON c.id=ca.collection_id JOIN albums al ON al.id=ca.album_id WHERE c.user_id=? AND al.user_id=c.user_id');
        $stmt->execute([$user['id']]);
        $members = [];
        foreach ($stmt->fetchAll() as $r) $members[$r['collection_id']][] = $r['album_id'];
        foreach ($rows as &$r) $r['album_ids'] = $members[$r['id']] ?? [];
        unset($r);
        json_out(['ok' => true, 'collections' => $rows]);
    }

    case 'save_album':
    case 'save_collection': {
        $user = require_auth($db);
        $body = json_body();
        $uid = $user['id'];
        $isAlbum = $action === 'save_album';
        $table = $isAlbum ? 'albums' : 'collections';
        $title = name_field($body['title'] ?? null);
        $create = empty($body['id']);
        $id = $create ? uuidv4() : owned_id($db, $table, $body['id'], $uid);
        $members = ids_field($body[$isAlbum ? 'asset_ids' : 'album_ids'] ?? []);
        // 先驗證所有引用，拒絕混入他人資料。
        foreach ($members as $member) owned_id($db, $isAlbum ? 'assets' : 'albums', $member, $uid);
        $db->beginTransaction();
        try {
            if ($create) {
                $db->prepare("INSERT INTO $table (id,user_id,title,created_at) VALUES (?,?,?,?)")
                    ->execute([$id,$uid,$title,date('Y-m-d\TH:i:s')]);
            } else {
                $db->prepare("UPDATE $table SET title=? WHERE id=? AND user_id=?")->execute([$title,$id,$uid]);
            }
            if ($isAlbum) {
                $stmt = $db->prepare('INSERT OR IGNORE INTO album_items(album_id,asset_id) VALUES (?,?)');
            } else {
                // 相簿集編輯為取代成員；一般相簿編輯名稱不移除原本照片。
                $db->prepare('DELETE FROM collection_albums WHERE collection_id=?')->execute([$id]);
                $stmt = $db->prepare('INSERT INTO collection_albums(collection_id,album_id) VALUES (?,?)');
            }
            foreach ($members as $member) $stmt->execute([$id,$member]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            fail('儲存失敗，請重新整理後再試。', 409);
        }
        json_out(['ok' => true, 'id' => $id]);
    }

    case 'album_items': {
        $user = require_auth($db);
        $body = json_body();
        $id = owned_id($db, 'albums', $body['id'] ?? null, $user['id']);
        $items = ids_field($body['asset_ids'] ?? []);
        $mode = $body['mode'] ?? '';
        if (!in_array($mode, ['add','remove'], true)) fail('無效操作。');
        foreach ($items as $item) owned_id($db, 'assets', $item, $user['id']);
        $db->beginTransaction();
        try {
            $stmt = $db->prepare($mode === 'add' ? 'INSERT OR IGNORE INTO album_items(album_id,asset_id) VALUES (?,?)' : 'DELETE FROM album_items WHERE album_id=? AND asset_id=?');
            foreach ($items as $item) $stmt->execute([$id,$item]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            fail('變更失敗，請重新整理後再試。', 409);
        }
        json_out(['ok' => true]);
    }

    case 'delete_album':
    case 'delete_collection': {
        $user = require_auth($db);
        $body = json_body();
        $table = $action === 'delete_album' ? 'albums' : 'collections';
        $id = owned_id($db, $table, $body['id'] ?? null, $user['id']);
        $db->prepare("DELETE FROM $table WHERE id=? AND user_id=?")->execute([$id,$user['id']]);
        json_out(['ok' => true]);
    }

    case 'map_assets': {
        $user = require_auth($db);
        [$where, $params] = asset_scope($db, $user['id']);
        $stmt = $db->prepare("SELECT COUNT(*) FROM assets $where");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();
        $where .= ' AND gps_lat BETWEEN -90 AND 90 AND gps_lon BETWEEN -180 AND 180 AND ((gps_lat<>0 OR gps_lon<>0) OR gps_source=\'manual\')';
        $stmt = $db->prepare("SELECT id, filename, media_type, taken_at, gps_lat, gps_lon, thumb_path IS NOT NULL AS has_thumb, note <> '' AS has_note FROM assets $where ORDER BY taken_at DESC, id DESC");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        json_out(['ok' => true, 'items' => $rows, 'total' => $total, 'located' => count($rows)]);
    }

    // 依「日 (year_day)」分組時間軸，並回傳各月份索引給右側 Google Photos 式滑桿
    case 'timeline': {
        $user = require_auth($db);
        [$where, $params] = asset_scope($db, $user['id']);
        $monthFilter = trim((string)($_GET['month'] ?? ''));
        $search = trim((string)($_GET['q'] ?? ''));
        $limit = max(1, min(3000, (int)($_GET['limit'] ?? 3000)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $statsStmt = $db->prepare('SELECT COUNT(*) AS total_items, COALESCE(SUM(orig_size),0) AS total_orig, COALESCE(SUM(compressed_size),0) AS total_comp FROM assets WHERE user_id=?');
        $statsStmt->execute([$user['id']]);
        $stats = $statsStmt->fetch();
        $mStmt = $db->prepare("SELECT year_month, COUNT(*) AS cnt FROM assets $where GROUP BY year_month ORDER BY year_month DESC");
        $mStmt->execute($params);
        $months = $mStmt->fetchAll();
        if (preg_match('/^\d{4}-\d{2}$/', $monthFilter)) {
            $where .= ' AND year_month=?'; $params[] = $monthFilter;
        }
        if ($search !== '') {
            if (strlen($search) > 480) fail('搜尋文字過長。');
            $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where .= " AND (filename LIKE ? ESCAPE '!' OR note LIKE ? ESCAPE '!')";
            array_push($params, $like, $like);
        }
        $countStmt = $db->prepare("SELECT COUNT(*) FROM assets $where");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $stmt = $db->prepare("SELECT id, media_type, filename, taken_at, year_month, year_day, width, height, duration,
            orig_size, compressed_size, compression_status, thumb_path IS NOT NULL AS has_thumb,
            note <> '' AS has_note FROM assets $where ORDER BY taken_at DESC, created_at DESC, id DESC LIMIT $limit OFFSET $offset");
        $stmt->execute($params);
        $days = [];
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $yd = $row['year_day'] ?: substr($row['taken_at'], 0, 10);
            unset($row['year_day']);
            $days[$yd][] = $row;
        }
        $totalOrig = (int)$stats['total_orig']; $totalComp = (int)$stats['total_comp'];
        json_out(['ok'=>true, 'stats'=>[
            'total_photos'=>(int)$stats['total_items'], 'total_orig_size'=>$totalOrig,
            'total_comp_size'=>$totalComp, 'saved_percent'=>$totalOrig>0 ? round((1-$totalComp/$totalOrig)*100,1) : 0
        ], 'months'=>$months, 'days'=>$days, 'total'=>$total, 'next_offset'=>$offset+count($rows)]);
    }

    case 'meta': {
        $user = require_auth($db);
        $id = (string)($_GET['id'] ?? '');
        if (!is_valid_uuid($id)) fail('無效的 ID。');
        $stmt = $db->prepare(
            'SELECT id, media_type, mime_type, filename, taken_at, year_month, width, height, duration,
                    orig_size, compressed_size, bpp, compression_status,
                    camera_make, camera_model, lens_model, focal_length, f_number, exposure_time,
                    iso, gps_lat, gps_lon, gps_source, note, exif_preserved, created_at
             FROM assets WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$id, $user['id']]);
        $row = $stmt->fetch();
        if (!$row) fail('找不到該項目。', 404);
        $row['width'] = (int)$row['width'];
        $row['height'] = (int)$row['height'];
        $row['duration'] = $row['duration'] !== null ? (float)$row['duration'] : null;
        $row['orig_size'] = (int)$row['orig_size'];
        $row['compressed_size'] = (int)$row['compressed_size'];
        $row['bpp'] = $row['bpp'] !== null ? (float)$row['bpp'] : null;
        $row['iso'] = $row['iso'] !== null ? (int)$row['iso'] : null;
        $row['gps_lat'] = $row['gps_lat'] !== null ? (float)$row['gps_lat'] : null;
        $row['gps_lon'] = $row['gps_lon'] !== null ? (float)$row['gps_lon'] : null;
        if ($row['gps_source']!=='manual' && !valid_auto_gps($row['gps_lat'],$row['gps_lon'])) {
            if ($row['gps_lat']!==null&&$row['gps_lon']!==null&&(float)$row['gps_lat']==0.0&&(float)$row['gps_lon']==0.0) $row['gps_source']='zero';
            $row['gps_lat']=null;$row['gps_lon']=null;
        }
        $row['exif_preserved'] = (bool)$row['exif_preserved'];
        $row['has_preview'] = preview_file($user['id'], $id) !== null;
        json_out(['ok' => true, 'asset' => $row]);
    }

    case 'thumb':
    case 'photo': {
        $user = require_auth($db);
        $id = (string)($_GET['id'] ?? '');
        if (!is_valid_uuid($id)) { http_response_code(400); exit; }
        $col = $action === 'thumb' ? 'thumb_path' : 'media_path';
        $stmt = $db->prepare("SELECT {$col} AS rel_path, mime_type, filename FROM assets WHERE id = ? AND user_id = ? LIMIT 1");
        $stmt->execute([$id, $user['id']]);
        $row = $stmt->fetch();
        if (!$row || empty($row['rel_path'])) { http_response_code(404); exit; }
        $userReal = realpath(user_base_dir($user['id']));
        $fullPath = realpath(DATA_DIR . '/' . $row['rel_path']);
        if (!$userReal || !$fullPath || !str_starts_with($fullPath, $userReal . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
            http_response_code(404);
            exit;
        }
        $mime = $action === 'thumb' ? 'image/jpeg' : (string)$row['mime_type'];
        $etag = '"' . $action . '-' . $id . '-' . filemtime($fullPath) . '"';
        $dl = isset($_GET['download']) && $_GET['download'] === '1';
        $ext = pathinfo($fullPath, PATHINFO_EXTENSION) ?: 'bin';
        $dlName = preg_replace('/[^\w.\-]/u', '_', pathinfo($row['filename'], PATHINFO_FILENAME)) . '.' . $ext;
        serve_file_with_range($fullPath, $mime, $etag, $dl, $dlName);
    }

    case 'delete': {
        $user = require_auth($db);
        if ($_SERVER['REQUEST_METHOD'] !== 'DELETE' && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('Method Not Allowed', 405);
        $id = (string)($_GET['id'] ?? $_POST['id'] ?? '');
        if (!is_valid_uuid($id)) fail('無效的 ID。');
        $stmt = $db->prepare('SELECT media_path, thumb_path FROM assets WHERE id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$id, $user['id']]);
        $row = $stmt->fetch();
        if (!$row) fail('找不到該項目。', 404);
        $db->prepare('DELETE FROM assets WHERE id = ? AND user_id = ?')->execute([$id, $user['id']]);
        preview_remove($user['id'], $id);
        $userReal = realpath(user_base_dir($user['id']));
        if ($userReal) {
            foreach ([$row['media_path'], $row['thumb_path']] as $rel) {
                if (!$rel) continue;
                $fp = realpath(DATA_DIR . '/' . $rel);
                if ($fp && str_starts_with($fp, $userReal . DIRECTORY_SEPARATOR)) @unlink($fp);
            }
        }
        json_out(['ok' => true, 'deleted' => $id]);
    }

    default:
        fail('未知的 API action。', 404);
}
