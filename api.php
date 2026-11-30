<?php
/*
 * TDC Maintenance Tracker – data API
 *
 * The page (index.html) talks to this file with POST requests; every request except
 * "login" and "status" needs the sign-in cookie this file hands out. This file only checks
 * requests and the office password: all reading and writing of the database is in store.php.
 *
 * Settings live in config.php (copy config.sample.php). Tables are created
 * automatically on first use.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

require __DIR__ . '/store.php';

const COOKIE      = 'tdc_auth';
const TOKEN_DAYS  = 90;
const MAX_FAILS   = 10;      // failed sign-ins per IP …
const FAIL_WINDOW = 900;     // … per 15 minutes

function out(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $code, string $error, string $message): void {
    out($code, ['ok' => false, 'error' => $error, 'message' => $message]);
}

/* ---------- configuration ---------- */
if (!store_config()) {
    fail(500, 'not_configured', 'The tracker is not set up yet: create config.php from config.sample.php.');
}
if (!defined('OFFICE_PASSWORD') || (string)OFFICE_PASSWORD === '' || OFFICE_PASSWORD === 'change-me') {
    fail(500, 'not_configured', 'Set OFFICE_PASSWORD in config.php.');
}

/* ---------- request guard ---------- */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'method', 'Use POST.');
// Only the tracker page sends this header; a form on another site cannot.
if (($_SERVER['HTTP_X_TDC'] ?? '') !== '1') fail(400, 'bad_request', 'Missing request header.');
$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 2 * 1024 * 1024) fail(413, 'too_large', 'Request too large.');
$req = json_decode($raw, true);
if (!is_array($req) || !isset($req['op']) || !is_string($req['op'])) fail(400, 'bad_request', 'Bad request.');
$op = $req['op'];

/* ---------- database ---------- */
try { store_db(); }
catch (StoreUnavailable $e) {
    if ($e->busy) fail(503, 'db_busy', 'The database is busy. Try again in a moment.');
    fail(500, 'db_connect', 'Could not connect to the database. Check the DB_ settings in config.php.');
}
catch (Throwable $e) { fail(500, 'db_schema', 'Could not set up the database tables.'); }

/* ---------- sign-in ---------- */
function pw_fp(): string { return substr(hash('sha256', 'tdc|' . OFFICE_PASSWORD), 0, 16); }
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); }
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
function set_cookie(string $value, int $expires): void {
    setcookie(COOKIE, $value, [
        'expires' => $expires, 'path' => '/', 'secure' => is_https(),
        'httponly' => true, 'samesite' => 'Strict',
    ]);
}
function signed_in(): bool {
    $t = $_COOKIE[COOKIE] ?? '';
    if (!is_string($t) || !preg_match('/^[a-f0-9]{64}$/', $t)) return false;
    // A changed office password signs every device out (pw_fp no longer matches).
    return store_token_valid(hash('sha256', $t), pw_fp());
}

/* ---------- checks on what the page sends ---------- */
function col_ok($c): string {
    if (!is_string($c) || !in_array($c, STORE_COLLECTIONS, true)) fail(400, 'invalid_argument', 'Unknown collection.');
    return $c;
}
function id_ok($id): string {
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_\-.~:@+]{1,191}$/', $id) || $id === '.' || $id === '..') {
        fail(400, 'invalid_argument', 'Bad document id.');
    }
    return $id;
}
function data_ok($d): array {
    if (!is_array($d) || (count($d) > 0 && array_is_list($d))) fail(400, 'invalid_argument', 'Document must be an object.');
    return $d;
}
function read_get(array $r): array {
    $d = store_get(col_ok($r['col'] ?? null), id_ok($r['id'] ?? null));
    return ['exists' => $d !== null, 'data' => $d === null ? null : (object)$d];
}
function read_query(array $r): array {
    $col = col_ok($r['col'] ?? null);
    $where = [];
    foreach (($r['where'] ?? []) as $w) {
        // Only the time stamp field "at" is filterable; it has its own column.
        if (!is_array($w) || count($w) !== 3 || $w[0] !== 'at' || !is_string($w[2]) || !is_string($w[1])) fail(400, 'invalid_argument', 'Unsupported filter.');
        $where[] = [$w[1], $w[2]];
    }
    $order = null;
    $ob = $r['orderBy'] ?? null;
    if ($ob !== null) {
        if (!is_array($ob) || ($ob[0] ?? '') !== 'at') fail(400, 'invalid_argument', 'Unsupported order.');
        $order = (($ob[1] ?? 'asc') === 'desc') ? 'desc' : 'asc';
    }
    $docs = [];
    foreach (store_query($col, $where, $order, (int)($r['limit'] ?? 1000)) as $d) $docs[] = ['id' => $d['id'], 'data' => (object)$d['data']];
    return ['docs' => $docs];
}

try {
    switch ($op) {
        case 'status': {
            $in = signed_in();
            $res = ['ok' => true, 'signedIn' => $in];
            if (!$in) {
                // The sign-in screen shows the logo uploaded in Setup > Logo (an image only; nothing else is sent).
                $logo = [];
                foreach (['l' => 'logo-light', 'd' => 'logo-dark'] as $k => $id) {
                    $d = store_get('settings', $id);
                    $src = is_array($d) && isset($d['src']) && is_string($d['src']) ? $d['src'] : '';
                    if ($src !== '' && strlen($src) < 240000 && preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$#', $src)) $logo[$k] = $src;
                }
                $res['logo'] = (object)$logo;
            }
            out(200, $res);
        }

        case 'login': {
            $ip = client_ip();
            if (store_fails($ip, FAIL_WINDOW) >= MAX_FAILS) {
                fail(429, 'too_many', 'Too many wrong passwords. Wait 15 minutes and try again.');
            }
            $pw = $req['password'] ?? '';
            if (!is_string($pw) || !hash_equals((string)OFFICE_PASSWORD, $pw)) {
                store_fail_add($ip);
                usleep(600000);
                fail(401, 'wrong_password', 'That password isn\'t right.');
            }
            $token = bin2hex(random_bytes(32));
            $exp = time() + TOKEN_DAYS * 86400;
            store_token_add(hash('sha256', $token), pw_fp(), $exp);
            set_cookie($token, $exp);
            out(200, ['ok' => true]);
        }

        case 'logout': {
            $t = $_COOKIE[COOKIE] ?? '';
            if (is_string($t) && $t !== '') store_token_delete(hash('sha256', $t));
            set_cookie('', 1);
            out(200, ['ok' => true]);
        }
    }

    if (!signed_in()) fail(401, 'signed_out', 'Please sign in again.');

    switch ($op) {
        case 'tiletoken': {
            // The Dental Dashboard's tile code (TDC-Office-Plan#23): see whether it's on, copy it,
            // make a new one or turn tiles off. A code in config.php wins and can't be changed here.
            $do = (string)($req['do'] ?? 'status');
            $cfgTok = defined('TILE_TOKEN') ? trim((string)TILE_TOKEN) : '';
            $dbTok = store_secret('TILE_TOKEN');
            if ($do === 'new' || $do === 'off') {
                if ($cfgTok !== '') fail(400, 'invalid_argument', 'The tile code is set in config.php on the server, so change it there.');
                $dbTok = $do === 'new' ? bin2hex(random_bytes(32)) : '';
                store_secret_set('TILE_TOKEN', $dbTok);
            }
            $tok = $cfgTok !== '' ? $cfgTok : $dbTok;
            $res = ['ok' => true, 'on' => strlen($tok) >= 32, 'source' => $cfgTok !== '' ? 'config' : ($dbTok !== '' ? 'setup' : '')];
            if ($do !== 'status') $res['key'] = $tok;      // only sent when someone asks to copy it
            out(200, $res);
        }

        case 'rev':
            out(200, ['ok' => true, 'rev' => store_rev()]);

        case 'get':
            out(200, ['ok' => true] + read_get($req) + ['rev' => store_rev()]);

        case 'query':
            out(200, ['ok' => true] + read_query($req) + ['rev' => store_rev()]);

        case 'multi': {
            // Several reads in one request (one database connection instead of many).
            $reads = $req['reads'] ?? null;
            if (!is_array($reads) || count($reads) > 20) fail(400, 'invalid_argument', 'Bad read list.');
            $res = [];
            foreach ($reads as $r) {
                if (!is_array($r)) fail(400, 'invalid_argument', 'Bad read.');
                $res[] = (($r['kind'] ?? '') === 'get') ? read_get($r) : read_query($r);
            }
            out(200, ['ok' => true, 'results' => $res, 'rev' => store_rev()]);
        }

        case 'batch': {
            // Many writes in one request and one transaction (used by Import).
            $writes = $req['writes'] ?? null;
            if (!is_array($writes) || count($writes) === 0 || count($writes) > 200) fail(400, 'invalid_argument', 'Bad write list.');
            foreach ($writes as $w) {   // check everything before writing anything
                if (!is_array($w) || !in_array($w['op'] ?? '', ['set', 'update', 'delete'], true)) fail(400, 'invalid_argument', 'Bad write.');
                col_ok($w['col'] ?? null); id_ok($w['id'] ?? null);
                if ($w['op'] !== 'delete') data_ok($w['data'] ?? null);
            }
            $rev = store_tx(function () use ($writes) {
                $rev = 0;
                foreach ($writes as $w) {
                    if ($w['op'] === 'set')        $rev = store_set($w['col'], $w['id'], $w['data']);
                    elseif ($w['op'] === 'update') $rev = store_update($w['col'], $w['id'], $w['data']) ?? $rev;
                    else                           $rev = store_delete($w['col'], $w['id']);
                }
                return $rev;
            });
            out(200, ['ok' => true, 'count' => count($writes), 'rev' => $rev]);
        }

        case 'set': {
            $col = col_ok($req['col'] ?? null); $id = id_ok($req['id'] ?? null); $d = data_ok($req['data'] ?? null);
            out(200, ['ok' => true, 'rev' => store_set($col, $id, $d)]);
        }

        case 'add': {
            $col = col_ok($req['col'] ?? null); $d = data_ok($req['data'] ?? null);
            $id = substr(bin2hex(random_bytes(10)), 0, 20);
            out(200, ['ok' => true, 'id' => $id, 'rev' => store_set($col, $id, $d)]);
        }

        case 'update': {
            $col = col_ok($req['col'] ?? null); $id = id_ok($req['id'] ?? null); $patch = data_ok($req['data'] ?? null);
            $rev = store_update($col, $id, $patch);   // top-level fields replace
            if ($rev === null) fail(400, 'invalid_argument', 'That item no longer exists.');
            out(200, ['ok' => true, 'rev' => $rev]);
        }

        case 'delete': {
            $col = col_ok($req['col'] ?? null); $id = id_ok($req['id'] ?? null);
            out(200, ['ok' => true, 'rev' => store_delete($col, $id)]);
        }

        default:
            fail(400, 'bad_request', 'Unknown operation.');
    }
} catch (StoreRefused $e) {
    fail(400, 'invalid_argument', $e->getMessage());
} catch (Throwable $e) {
    error_log('tdc api: ' . $e->getMessage());
    fail(503, 'unavailable', 'The server had a problem saving or loading. Try again.');
}
