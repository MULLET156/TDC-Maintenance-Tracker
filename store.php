<?php
/*
 * TDC Maintenance Tracker – the data layer.
 *
 * EVERY read and write of the tracker's database happens in this file. api.php (the page's
 * data calls) and tiles.php (the Dashboard tiles) only check requests and call the functions
 * below; neither contains SQL. When the tracker becomes a TDC Office module later
 * (TDC-Office-Plan PLAN.md, "Standalone apps become modules", phase 6), this file is the one
 * to replace, and README.md › "What the tracker stores" lists everything it keeps.
 *
 * Tables (created automatically on first use):
 *   tdc_docs     the documents: collections tasks, log, settings (see STORE_COLLECTIONS)
 *   tdc_meta     one counter, "rev", that goes up on every change so open pages can refresh
 *   tdc_tokens   signed-in devices (only a hash of each sign-in cookie, and its expiry)
 *   tdc_fails    wrong-password attempts per address, kept 15 minutes, to slow guessing
 *   tdc_secrets  the Dashboard tile code; never readable through the document calls
 *   tdc_tilerate how many tile requests arrived each minute (last few minutes only)
 */

declare(strict_types=1);

// Opened directly in a browser: answer nothing.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) { http_response_code(404); exit; }

const STORE_COLLECTIONS = ['tasks', 'log', 'settings'];
const STORE_MAX_DOC     = 262144;   // 256 KB per document

/** A request the store refuses (bad input, too large). Its message is safe to show. */
final class StoreRefused extends RuntimeException {}
/** The database could not be reached. $busy is true when the host is just out of connections. */
final class StoreUnavailable extends RuntimeException { public bool $busy = false; }

/* ---------- connection ---------- */

/** Reads config.php once. Returns false if it's missing. */
function store_config(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $f = __DIR__ . '/config.php';
    if (!is_file($f)) return $ok = false;
    require_once $f;
    return $ok = true;
}

function store_driver(): string { return (defined('DB_DRIVER') && DB_DRIVER === 'sqlite') ? 'sqlite' : 'mysql'; }

/**
 * The one database connection for this request, with the tables made on first use.
 * $tries: shared hosting limits open connections, so the page's calls retry a busy moment;
 * the tiles call doesn't wait (the Dashboard asks again later).
 */
function store_db(int $tries = 6): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $last = null;
    for ($try = 0; $try < $tries && $pdo === null; $try++) {
        if ($try > 0) usleep(random_int(150000, 350000) * $try);
        try {
            $pdo = store_driver() === 'sqlite'
                ? new PDO('sqlite:' . DB_SQLITE_PATH)
                : new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
                    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3]);
        } catch (Throwable $e) { $last = $e; $pdo = null; }
    }
    if ($pdo === null) {
        $u = new StoreUnavailable('database unavailable');
        // 1040 too many connections / 1203 max_user_connections: busy, not misconfigured
        $u->busy = (bool)preg_match('/\b(1040|1203)\b|max_user_connections|Too many connections/i', $last ? $last->getMessage() : '');
        throw $u;
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    store_schema($pdo);
    return $pdo;
}

function store_schema(PDO $pdo): void {
    $cs = store_driver() === 'mysql' ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_docs (
        col VARCHAR(32) NOT NULL,
        id VARCHAR(191) NOT NULL,
        data LONGTEXT NOT NULL,
        at_key VARCHAR(64) NULL,
        rev BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (col, id)
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_meta (
        k VARCHAR(32) NOT NULL PRIMARY KEY,
        v BIGINT NOT NULL DEFAULT 0
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_tokens (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        pw_fp CHAR(16) NOT NULL,
        expires BIGINT NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_secrets (
        k VARCHAR(32) NOT NULL PRIMARY KEY,
        v VARCHAR(255) NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_fails (
        ip VARCHAR(64) NOT NULL,
        ts BIGINT NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tdc_tilerate (
        minute BIGINT NOT NULL PRIMARY KEY,
        hits INT NOT NULL
    )$cs");
    // Indexes: ignore "already exists" so this stays safe to run every time.
    foreach (['CREATE INDEX tdc_docs_at ON tdc_docs (col, at_key)',
              'CREATE INDEX tdc_fails_ip ON tdc_fails (ip, ts)'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* exists */ }
    }
    $has = $pdo->query("SELECT COUNT(*) AS n FROM tdc_meta WHERE k = 'rev'")->fetch();
    if ((int)$has['n'] === 0) $pdo->exec("INSERT INTO tdc_meta (k, v) VALUES ('rev', 0)");
}

/** Runs $fn in one transaction (nested calls join the outer one). */
function store_tx(callable $fn) {
    $pdo = store_db();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try { $r = $fn(); $pdo->commit(); return $r; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/* ---------- documents ---------- */

function store_col(string $col): string {
    if (!in_array($col, STORE_COLLECTIONS, true)) throw new StoreRefused('Unknown collection.');
    return $col;
}

function store_rev(): int { return (int)store_db()->query("SELECT v FROM tdc_meta WHERE k = 'rev'")->fetch()['v']; }

function store_bump(): int {
    store_db()->exec("UPDATE tdc_meta SET v = v + 1 WHERE k = 'rev'");
    return store_rev();
}

/** One document, or null if it doesn't exist. */
function store_get(string $col, string $id): ?array {
    $st = store_db()->prepare('SELECT data FROM tdc_docs WHERE col = ? AND id = ?');
    $st->execute([store_col($col), $id]);
    $r = $st->fetch();
    return $r ? (json_decode($r['data'], true) ?: []) : null;
}

/** Writes a whole document (creates or replaces it). Returns the new rev. */
function store_set(string $col, string $id, array $d): int {
    store_col($col);
    $json = json_encode((object)$d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > STORE_MAX_DOC) throw new StoreRefused('Document too large.');
    $at = (isset($d['at']) && is_string($d['at'])) ? substr($d['at'], 0, 64) : null;
    return store_tx(function () use ($col, $id, $json, $at) {
        $pdo = store_db();
        $rev = store_bump();
        $st = $pdo->prepare('SELECT COUNT(*) AS n FROM tdc_docs WHERE col = ? AND id = ?');
        $st->execute([$col, $id]);
        if ((int)$st->fetch()['n'] > 0) {
            $pdo->prepare('UPDATE tdc_docs SET data = ?, at_key = ?, rev = ? WHERE col = ? AND id = ?')->execute([$json, $at, $rev, $col, $id]);
        } else {
            $pdo->prepare('INSERT INTO tdc_docs (col, id, data, at_key, rev) VALUES (?, ?, ?, ?, ?)')->execute([$col, $id, $json, $at, $rev]);
        }
        return $rev;
    });
}

/** Replaces the top-level fields given in $patch. Returns the new rev, or null if the document is gone. */
function store_update(string $col, string $id, array $patch): ?int {
    return store_tx(function () use ($col, $id, $patch) {
        $cur = store_get($col, $id);
        if ($cur === null) return null;
        foreach ($patch as $k => $v) $cur[$k] = $v;
        return store_set($col, $id, $cur);
    });
}

function store_delete(string $col, string $id): int {
    store_col($col);
    return store_tx(function () use ($col, $id) {
        $rev = store_bump();
        store_db()->prepare('DELETE FROM tdc_docs WHERE col = ? AND id = ?')->execute([$col, $id]);
        return $rev;
    });
}

/**
 * The documents of one collection, optionally filtered and sorted by their "at" time stamp
 * (the only field with its own column). $where: list of [op, value] with op < <= > >= ==.
 * Returns a list of [id, data].
 */
function store_query(string $col, array $where = [], ?string $order = null, int $limit = 1000): array {
    $sql = 'SELECT id, data FROM tdc_docs WHERE col = ?'; $args = [store_col($col)];
    $ops = ['<' => '<', '<=' => '<=', '>' => '>', '>=' => '>=', '==' => '='];
    foreach ($where as [$op, $val]) {
        if (!isset($ops[$op])) throw new StoreRefused('Unsupported filter.');
        $sql .= ' AND at_key IS NOT NULL AND at_key ' . $ops[$op] . ' ?'; $args[] = (string)$val;
    }
    $sql .= $order === null ? ' ORDER BY id' : ' ORDER BY at_key ' . ($order === 'desc' ? 'DESC' : 'ASC') . ', id';
    $sql .= ' LIMIT ' . max(1, min(1000, $limit));
    $st = store_db()->prepare($sql); $st->execute($args);
    $out = [];
    foreach ($st->fetchAll() as $row) $out[] = ['id' => $row['id'], 'data' => json_decode($row['data'], true) ?: []];
    return $out;
}

/* ---------- sign-in ---------- */

/** True if this cookie hash belongs to a signed-in device that hasn't expired and the office password hasn't changed since. */
function store_token_valid(string $tokenHash, string $pwFp): bool {
    $st = store_db()->prepare('SELECT pw_fp, expires FROM tdc_tokens WHERE token_hash = ?');
    $st->execute([$tokenHash]);
    $row = $st->fetch();
    return $row && $row['pw_fp'] === $pwFp && (int)$row['expires'] > time();
}

function store_token_add(string $tokenHash, string $pwFp, int $expires): void {
    $pdo = store_db();
    $pdo->prepare('DELETE FROM tdc_tokens WHERE expires < ?')->execute([time()]);
    $pdo->prepare('INSERT INTO tdc_tokens (token_hash, pw_fp, expires) VALUES (?, ?, ?)')->execute([$tokenHash, $pwFp, $expires]);
}

function store_token_delete(string $tokenHash): void {
    store_db()->prepare('DELETE FROM tdc_tokens WHERE token_hash = ?')->execute([$tokenHash]);
}

/** Wrong passwords from this address in the last $window seconds (older ones are cleared). */
function store_fails(string $ip, int $window): int {
    $pdo = store_db();
    $pdo->prepare('DELETE FROM tdc_fails WHERE ts < ?')->execute([time() - $window]);
    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM tdc_fails WHERE ip = ?');
    $st->execute([$ip]);
    return (int)$st->fetch()['n'];
}

function store_fail_add(string $ip): void {
    store_db()->prepare('INSERT INTO tdc_fails (ip, ts) VALUES (?, ?)')->execute([$ip, time()]);
}

/* ---------- secrets (the tile code) ---------- */

function store_secret(string $k): string {
    $st = store_db()->prepare('SELECT v FROM tdc_secrets WHERE k = ?'); $st->execute([$k]);
    return (string)($st->fetch()['v'] ?? '');
}

/** Saves a secret, or removes it when $v is empty. */
function store_secret_set(string $k, string $v): void {
    store_tx(function () use ($k, $v) {
        $pdo = store_db();
        $pdo->prepare('DELETE FROM tdc_secrets WHERE k = ?')->execute([$k]);
        if ($v !== '') $pdo->prepare('INSERT INTO tdc_secrets (k, v) VALUES (?, ?)')->execute([$k, $v]);
    });
}

/* ---------- tile rate limit ---------- */

/** Counts one tile request in the current minute and returns how many there have been this minute. */
function store_tile_hit(): int {
    $pdo = store_db();
    $m = intdiv(time(), 60);
    $pdo->prepare('DELETE FROM tdc_tilerate WHERE minute < ?')->execute([$m - 5]);
    $pdo->prepare(store_driver() === 'mysql'
        ? 'INSERT INTO tdc_tilerate (minute, hits) VALUES (?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1'
        : 'INSERT INTO tdc_tilerate (minute, hits) VALUES (?, 1) ON CONFLICT(minute) DO UPDATE SET hits = hits + 1')->execute([$m]);
    $st = $pdo->prepare('SELECT hits FROM tdc_tilerate WHERE minute = ?'); $st->execute([$m]);
    return (int)($st->fetch()['hits'] ?? 0);
}
