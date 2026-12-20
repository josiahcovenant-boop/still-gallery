<?php
/* Still: artist submissions (PHP).
   api.php?a=works   public list of approved works (read by the gallery)
   api.php?a=submit  artist form (POST)
   api.php?a=login | logout | me | list | add | update | delete   review page (password protected) */
declare(strict_types=1);

const MAX_AUDIO = 12 * 1024 * 1024;
const MAX_IMAGE = 15 * 1024 * 1024;
$FIELDS = ['title', 'artist', 'born', 'year', 'medium', 'size', 'note', 'quote', 'bio', 'price'];
$LIMITS = ['title' => 120, 'artist' => 120, 'born' => 120, 'year' => 20, 'medium' => 160, 'size' => 80, 'note' => 2500, 'quote' => 400, 'bio' => 1500, 'price' => 40];

$DIR = __DIR__;
$DATA = ($GLOBALS['STILL_DATA_DIR'] ?? $DIR . '/data');
$UP = ($GLOBALS['STILL_UPLOAD_DIR'] ?? $DIR . '/uploads');
$config = is_file($DIR . '/config.php') ? (require $DIR . '/config.php') : [];
$ADMIN_PASSWORD = (string)($config['admin_password'] ?? '');
if (!is_dir($DATA)) @mkdir($DATA, 0755, true);
if (!is_dir($UP)) @mkdir($UP, 0755, true);
$DB = $DATA . '/submissions.json';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cross-Origin-Resource-Policy: cross-origin');
header('Cache-Control: no-store');

function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }
function clean($v, int $max): string {
    $v = is_string($v) ? $v : '';
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

/* ---- tiny JSON store with a lock ---- */
function db_read(string $file): array {
    if (!is_file($file)) return ['submissions' => []];
    $j = json_decode((string)file_get_contents($file), true);
    return is_array($j) && isset($j['submissions']) ? $j : ['submissions' => []];
}
function db_edit(string $file, callable $fn) {
    $fh = fopen($file . '.lock', 'c');
    flock($fh, LOCK_EX);
    $db = db_read($file);
    $result = $fn($db);
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rename($tmp, $file);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

/* ---- simple per-visitor rate limit kept in a file ---- */
function limited(string $dir, string $key, int $max, int $seconds): bool {
    $f = $dir . '/rate-' . hash('sha256', $key) . '.json';
    $now = time();
    $hits = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $hits = array_values(array_filter($hits, fn($t) => $now - (int)$t < $seconds));
    $hits[] = $now;
    file_put_contents($f, json_encode($hits), LOCK_EX);
    return count($hits) > $max;
}
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? 'unknown'; }
function is_https(): bool { return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'; }
/* one line per failed login, so you can see if someone is guessing (never the password itself) */
function security_log(string $line): void {
    global $DATA;
    @file_put_contents($DATA . '/security.log', gmdate('c') . ' ' . client_ip() . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
}
/* admin changes must come from this site's own pages, never from another site */
function same_origin_only(): void {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o === '') return;
    $h = parse_url($o, PHP_URL_HOST); $mine = $_SERVER['HTTP_HOST'] ?? '';
    $mine = preg_replace('/:\d+$/', '', $mine);
    if (!$h || strcasecmp($h, $mine) !== 0) fail('Not allowed.', 403);
}

/* ---- sniff real file types (never trust the file name) ---- */
function sniff_image(string $b): ?string {
    if (strlen($b) < 12) return null;
    if (substr($b, 0, 3) === "\xFF\xD8\xFF") return 'jpg';
    if (substr($b, 0, 8) === "\x89PNG\r\n\x1a\n") return 'png';
    if (substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'webp';
    if (substr($b, 0, 3) === 'GIF') return 'gif';
    return null;
}
function sniff_audio(string $b): ?string {
    if (strlen($b) < 12) return null;
    if (substr($b, 0, 3) === 'ID3' || (ord($b[0]) === 0xFF && (ord($b[1]) & 0xE0) === 0xE0)) return 'mp3';
    if (substr($b, 0, 4) === 'OggS') return 'ogg';
    if (substr($b, 0, 4) === "\x1A\x45\xDF\xA3") return 'webm';
    if (substr($b, 4, 4) === 'ftyp') return 'm4a';
    if (substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WAVE') return 'wav';
    return null;
}
function public_work(array $s): array {
    global $FIELDS;
    $w = ['slot' => $s['slot'], 'id' => $s['id'], 'imageUrl' => '/uploads/' . $s['image'], 'clipUrl' => !empty($s['audio']) ? '/uploads/' . $s['audio'] : ''];
    foreach ($FIELDS as $f) $w[$f] = $s[$f] ?? '';
    return $w;
}

/* ---- admin session ---- */
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => is_https()]);
    session_name('still_admin');
    session_start();
}
function require_admin(): void {
    global $ADMIN_PASSWORD;
    start_session();
    if ($ADMIN_PASSWORD === '' || empty($_SESSION['ok']) || ($_SESSION['t'] ?? 0) < time() - 12 * 3600 || ($_SESSION['seen'] ?? 0) < time() - 2 * 3600) fail('Please log in.', 401);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') same_origin_only();
    $_SESSION['seen'] = time(); /* logs out after 2 hours of no activity */
}
function body(): array {
    $j = json_decode((string)file_get_contents('php://input'), true);
    return is_array($j) ? $j : [];
}

$a = $_GET['a'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

/* ================= public ================= */
if ($a === 'works') {
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: public, max-age=60');
    $db = db_read($DB);
    $works = [];
    foreach ($db['submissions'] as $s) {
        if (($s['status'] ?? '') === 'approved' && isset($s['slot']) && $s['slot'] !== null) $works[] = public_work($s);
    }
    out(['works' => $works]);
}

if ($a === 'submit') {
    if ($method !== 'POST') fail('Use the form to send your work.', 405);
    if (limited($DATA, 'sub:' . client_ip(), 8, 3600)) fail('Too many submissions from this connection. Please try again later.', 429);
    if (!empty($_POST['website'])) out(['ok' => true]); /* trap field: only bots fill it in */
    $img = $_FILES['image'] ?? null;
    $aud = $_FILES['audio'] ?? null;
    if (!$img || ($img['error'] ?? 4) === UPLOAD_ERR_NO_FILE) fail('Please add a picture of the work.');
    foreach ([$img, $aud] as $f) {
        if ($f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) fail('That file is too large. Pictures can be up to 15 MB and audio up to 2 minutes.');
    }
    if ($img['error'] !== UPLOAD_ERR_OK) fail('The picture did not upload. Please try again.');
    $title = clean($_POST['title'] ?? '', 120);
    $artist = clean($_POST['artist'] ?? '', 120);
    $email = clean($_POST['email'] ?? '', 200);
    if ($title === '') fail('Please add a title.');
    if ($artist === '') fail('Please add your name.');
    if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) fail('Please add an email so we can reach you.');
    if (($_POST['permission'] ?? '') !== 'yes') fail('Please tick the box to confirm you may show this work.');
    if ($img['size'] > MAX_IMAGE) fail('That picture is too large. Pictures can be up to 15 MB.');
    $ib = (string)file_get_contents($img['tmp_name']);
    $iext = sniff_image($ib);
    if (!$iext || @getimagesizefromstring($ib) === false) fail('The picture must be a JPG, PNG, WebP or GIF file.');
    $aext = null; $ab = '';
    if ($aud && $aud['error'] === UPLOAD_ERR_OK && $aud['size'] > 0) {
        if ($aud['size'] > MAX_AUDIO) fail('The audio clip is too large. Keep it to 2 minutes.');
        $ab = (string)file_get_contents($aud['tmp_name']);
        $aext = sniff_audio($ab);
        if (!$aext) fail('The audio must be an MP3, M4A, WAV, OGG or WebM file.');
    }
    $sid = bin2hex(random_bytes(9));
    $imageName = $sid . '-img.' . $iext;
    file_put_contents($UP . '/' . $imageName, $ib);
    $audioName = '';
    if ($aext) { $audioName = $sid . '-clip.' . $aext; file_put_contents($UP . '/' . $audioName, $ab); }
    $rec = ['id' => $sid, 'status' => 'pending', 'slot' => null, 'created' => gmdate('c'), 'email' => $email, 'image' => $imageName, 'audio' => $audioName];
    foreach ($FIELDS as $f) $rec[$f] = clean($_POST[$f] ?? '', $LIMITS[$f]);
    db_edit($DB, function (&$db) use ($rec) { array_unshift($db['submissions'], $rec); });
    out(['ok' => true]);
}

/* ================= admin ================= */
if ($a === 'login') {
    if ($method !== 'POST') fail('Use the login box.', 405);
    same_origin_only();
    if (limited($DATA, 'login:' . client_ip(), 8, 900)) { security_log('login blocked: too many tries'); fail('Too many tries. Wait a few minutes.', 429); }
    if (limited($DATA, 'login:all', 40, 3600)) { security_log('login blocked: too many tries overall'); fail('Login is paused for a while. Try again later.', 429); }
    $pw = (string)(body()['password'] ?? '');
    if ($ADMIN_PASSWORD === '' || !hash_equals(hash('sha256', $ADMIN_PASSWORD), hash('sha256', $pw))) { security_log('login failed'); usleep(700000); fail('That password is not right.', 401); }
    start_session();
    session_regenerate_id(true);
    $_SESSION['ok'] = true; $_SESSION['t'] = time(); $_SESSION['seen'] = time();
    out(['ok' => true]);
}
if ($a === 'logout') { start_session(); $_SESSION = []; session_destroy(); out(['ok' => true]); }
if ($a === 'me') { require_admin(); out(['ok' => true]); }
if ($a === 'list') { require_admin(); out(['submissions' => db_read($DB)['submissions']]); }

if ($a === 'update') {
    require_admin();
    if ($method !== 'POST') fail('Bad request.', 405);
    $id = (string)($_GET['id'] ?? '');
    $b = body();
    $res = db_edit($DB, function (&$db) use ($id, $b, $FIELDS, $LIMITS) {
        $idx = null;
        foreach ($db['submissions'] as $i => $s) if ($s['id'] === $id) { $idx = $i; break; }
        if ($idx === null) return ['error' => 'Not found.', 'code' => 404];
        $s = $db['submissions'][$idx];
        foreach ($FIELDS as $f) if (array_key_exists($f, $b)) $s[$f] = clean($b[$f], $LIMITS[$f]);
        if (array_key_exists('slot', $b)) {
            if ($b['slot'] === null || $b['slot'] === '') $s['slot'] = null;
            elseif (is_int($b['slot']) || (is_string($b['slot']) && ctype_digit($b['slot']))) $s['slot'] = (int)$b['slot'];
            else return ['error' => 'Pick a painting slot.', 'code' => 400];
        }
        if (array_key_exists('status', $b)) {
            if (!in_array($b['status'], ['pending', 'approved', 'rejected'], true)) return ['error' => 'Bad status.', 'code' => 400];
            if ($b['status'] === 'approved') {
                if ($s['slot'] === null) return ['error' => 'Pick which painting this replaces before approving.', 'code' => 400];
                /* one work per slot: whatever was approved there before goes back to "new" */
                foreach ($db['submissions'] as $i => $o) if ($i !== $idx && $o['status'] === 'approved' && $o['slot'] === $s['slot']) $db['submissions'][$i]['status'] = 'pending';
            }
            $s['status'] = $b['status'];
        }
        $db['submissions'][$idx] = $s;
        return ['ok' => true, 'submission' => $s];
    });
    if (isset($res['error'])) fail($res['error'], $res['code']);
    out($res);
}

if ($a === 'add') {
    /* the owner adds a work by hand: same checks on the files, no consent box or email needed */
    require_admin();
    if ($method !== 'POST') fail('Bad request.', 405);
    $img = $_FILES['image'] ?? null;
    $aud = $_FILES['audio'] ?? null;
    if (!$img || ($img['error'] ?? 4) === UPLOAD_ERR_NO_FILE) fail('Please add a picture of the work.');
    foreach ([$img, $aud] as $f) {
        if ($f && in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) fail('That file is too large. Pictures can be up to 15 MB and audio up to 12 MB.');
    }
    if ($img['error'] !== UPLOAD_ERR_OK) fail('The picture did not upload. Please try again.');
    $title = clean($_POST['title'] ?? '', 120);
    $artist = clean($_POST['artist'] ?? '', 120);
    if ($title === '') fail('Please add a title.');
    if ($artist === '') fail('Please add the artist name.');
    if ($img['size'] > MAX_IMAGE) fail('That picture is too large. Pictures can be up to 15 MB.');
    $ib = (string)file_get_contents($img['tmp_name']);
    $iext = sniff_image($ib);
    if (!$iext || @getimagesizefromstring($ib) === false) fail('The picture must be a JPG, PNG, WebP or GIF file.');
    $aext = null; $ab = '';
    if ($aud && $aud['error'] === UPLOAD_ERR_OK && $aud['size'] > 0) {
        if ($aud['size'] > MAX_AUDIO) fail('The audio clip is too large (12 MB at most).');
        $ab = (string)file_get_contents($aud['tmp_name']);
        $aext = sniff_audio($ab);
        if (!$aext) fail('The audio must be an MP3, M4A, WAV, OGG or WebM file.');
    }
    $slotRaw = (string)($_POST['slot'] ?? '');
    $slot = ($slotRaw !== '' && ctype_digit($slotRaw)) ? (int)$slotRaw : null;
    $hang = ($_POST['hang'] ?? '') === 'yes';
    if ($hang && $slot === null) fail('Pick which painting this replaces, or untick "Hang it now".');
    $email = clean($_POST['email'] ?? '', 200);
    $sid = bin2hex(random_bytes(9));
    $imageName = $sid . '-img.' . $iext;
    file_put_contents($UP . '/' . $imageName, $ib);
    $audioName = '';
    if ($aext) { $audioName = $sid . '-clip.' . $aext; file_put_contents($UP . '/' . $audioName, $ab); }
    $rec = ['id' => $sid, 'status' => $hang ? 'approved' : 'pending', 'slot' => $slot, 'created' => gmdate('c'), 'email' => $email, 'image' => $imageName, 'audio' => $audioName, 'added_by_owner' => true];
    foreach ($FIELDS as $f) $rec[$f] = clean($_POST[$f] ?? '', $LIMITS[$f]);
    db_edit($DB, function (&$db) use ($rec) {
        if ($rec['status'] === 'approved') {
            foreach ($db['submissions'] as $i => $o) if (($o['status'] ?? '') === 'approved' && ($o['slot'] ?? null) === $rec['slot']) $db['submissions'][$i]['status'] = 'pending';
        }
        array_unshift($db['submissions'], $rec);
    });
    out(['ok' => true, 'submission' => $rec]);
}

if ($a === 'delete') {
    require_admin();
    if ($method !== 'POST') fail('Bad request.', 405);
    $id = (string)($_GET['id'] ?? '');
    $gone = db_edit($DB, function (&$db) use ($id) {
        foreach ($db['submissions'] as $i => $s) if ($s['id'] === $id) { array_splice($db['submissions'], $i, 1); return $s; }
        return null;
    });
    if (!$gone) fail('Not found.', 404);
    foreach (['image', 'audio'] as $k) if (!empty($gone[$k])) @unlink($UP . '/' . basename($gone[$k]));
    out(['ok' => true]);
}

fail('Not found.', 404);
