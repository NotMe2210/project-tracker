<?php
/**
 * Projekttracker – Server-API
 *
 * Speichert die Daten des Trackers in einer Datenbank (SQLite oder MySQL/MariaDB),
 * damit alle Geräte automatisch denselben Stand haben.
 *
 * Konfiguration: config.php (Vorlage: config.sample.php) oder Umgebungsvariablen
 * (TRACKER_PASSWORD, TRACKER_PASSWORD_HASH, TRACKER_DB_DSN, TRACKER_DB_USER, TRACKER_DB_PASS, TRACKER_SESSION_DAYS,
 *  TRACKER_CRON_KEY, TRACKER_PUSH_CONTACT).
 *
 * Tägliche Erinnerung als Mitteilung (Web-Push): regelmäßig – z. B. alle 5 Minuten – aufrufen:
 *   php api.php push-run                                   (Cronjob auf dem Server)
 *   https://…/api.php?action=push-run&key=CRON_KEY          (externer Cron-Dienst)
 */

declare(strict_types=1);

const API_VERSION = 1;
const COOKIE_NAME = 'pt_session';
const HISTORY_KEEP_LATEST = 50;   // so viele letzte Stände bleiben immer erhalten
const HISTORY_KEEP_DAYS = 60;     // zusätzlich der letzte Stand jedes Tages für so viele Tage
const LOGIN_MAX_FAILS = 10;       // Fehlversuche pro IP …
const LOGIN_WINDOW = 900;         // … innerhalb von 15 Minuten
const MAX_BODY = 20 * 1024 * 1024;

if (PHP_SAPI !== 'cli') header('Content-Type: application/json; charset=utf-8');
if (PHP_SAPI !== 'cli') {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

set_exception_handler(function (Throwable $e) {
    error_log('Projekttracker: ' . $e->getMessage());
    respond(500, ['error' => 'server', 'message' => 'Interner Serverfehler. Details stehen im Fehlerprotokoll des Servers.']);
});

/* ---------------------------------------------------------------- Konfiguration */

function config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $file = __DIR__ . '/config.php';
    $cfg = is_file($file) ? (array) require $file : [];
    $env = [
        'password' => 'TRACKER_PASSWORD',
        'password_hash' => 'TRACKER_PASSWORD_HASH',
        'db_dsn' => 'TRACKER_DB_DSN',
        'db_user' => 'TRACKER_DB_USER',
        'db_pass' => 'TRACKER_DB_PASS',
        'session_days' => 'TRACKER_SESSION_DAYS',
        'cron_key' => 'TRACKER_CRON_KEY',
        'push_contact' => 'TRACKER_PUSH_CONTACT',
    ];
    foreach ($env as $key => $name) {
        $v = getenv($name);
        if ($v !== false && $v !== '') $cfg[$key] = $v;
    }
    $cfg += [
        'password' => '',
        'password_hash' => '',
        'db_dsn' => 'sqlite:' . __DIR__ . '/data/tracker.sqlite',
        'db_user' => null,
        'db_pass' => null,
        'session_days' => 365,
        'cron_key' => '',
        // Kontakt für die Push-Dienste (VAPID „sub“): mailto:… oder https://…
        'push_contact' => 'https://github.com/NotMe2210/project-tracker',
    ];
    return $cfg;
}

function passwordConfigured(): bool {
    $c = config();
    return $c['password_hash'] !== '' || $c['password'] !== '';
}

function checkPassword(string $given): bool {
    $c = config();
    if ($c['password_hash'] !== '') return password_verify($given, $c['password_hash']);
    if ($c['password'] !== '') return hash_equals((string) $c['password'], $given);
    return false;
}

/* ---------------------------------------------------------------- Datenbank */

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config();
    $dsn = $c['db_dsn'];
    if (str_starts_with($dsn, 'sqlite:')) {
        $dir = dirname(substr($dsn, 7));
        if (!is_dir($dir)) mkdir($dir, 0770, true);
        protectDataDir($dir);
    }
    $pdo = new PDO($dsn, $c['db_user'], $c['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $pdo->exec("SET NAMES utf8mb4");
        $text = 'LONGTEXT';
        $auto = 'INT AUTO_INCREMENT PRIMARY KEY';
        $suffix = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    } else {
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $text = 'TEXT';
        $auto = 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $suffix = '';
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_document (
        id INT PRIMARY KEY, rev INT NOT NULL, data $text NOT NULL, updated_at BIGINT NOT NULL, device VARCHAR(120) NOT NULL DEFAULT ''
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_history (
        id $auto, rev INT NOT NULL, data $text NOT NULL, saved_at BIGINT NOT NULL, day CHAR(10) NOT NULL, device VARCHAR(120) NOT NULL DEFAULT ''
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_sessions (
        token_hash CHAR(64) PRIMARY KEY, created_at BIGINT NOT NULL, expires_at BIGINT NOT NULL, device VARCHAR(120) NOT NULL DEFAULT ''
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_login_fails (
        ip VARCHAR(64) NOT NULL, at BIGINT NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_kv (
        k VARCHAR(64) PRIMARY KEY, v $text NOT NULL
    )$suffix");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pt_push (
        id CHAR(64) PRIMARY KEY, endpoint $text NOT NULL, remind_at CHAR(5) NOT NULL, tz VARCHAR(64) NOT NULL,
        days VARCHAR(20) NOT NULL, last_day CHAR(10) NOT NULL DEFAULT '', device VARCHAR(120) NOT NULL DEFAULT '', created_at BIGINT NOT NULL
    )$suffix");
    return $pdo;
}

/** Verhindert, dass der Webserver die SQLite-Datei direkt ausliefert (Apache). */
function protectDataDir(string $dir): void {
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
    $idx = $dir . '/index.html';
    if (!is_file($idx)) @file_put_contents($idx, '');
}

/* ---------------------------------------------------------------- Hilfen */

function respond(int $code, array $body): never {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array {
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY + 1);
    if ($raw === false || $raw === '') return [];
    if (strlen($raw) > MAX_BODY) respond(413, ['error' => 'too_large', 'message' => 'Die Daten sind zu groß.']);
    $json = json_decode($raw, true);
    if (!is_array($json)) respond(400, ['error' => 'bad_json', 'message' => 'Ungültige Anfrage.']);
    return $json;
}

function isHttps(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') return true;
    return ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function isLocalhost(): bool {
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

function clientIp(): string {
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}

function deviceName(array $in): string {
    $d = trim((string) ($in['device'] ?? ''));
    return function_exists('mb_substr') ? mb_substr($d, 0, 120) : substr($d, 0, 120);
}

function setSessionCookie(string $value, int $expires): void {
    setcookie(COOKIE_NAME, $value, [
        'expires' => $expires,
        'path' => rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/',
        'secure' => isHttps(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function currentSession(): ?array {
    $token = $_COOKIE[COOKIE_NAME] ?? '';
    if (!is_string($token) || strlen($token) !== 64) return null;
    $st = db()->prepare('SELECT * FROM pt_sessions WHERE token_hash = ? AND expires_at > ?');
    $st->execute([hash('sha256', $token), time()]);
    return $st->fetch() ?: null;
}

function requireAuth(): array {
    $s = currentSession();
    if (!$s) respond(401, ['error' => 'auth', 'message' => 'Bitte melde dich an.']);
    return $s;
}

/** Schreibende Anfragen müssen per fetch() aus der App kommen (Schutz vor Cross-Site-Anfragen). */
function requireAppRequest(): void {
    if (($_SERVER['HTTP_X_TRACKER'] ?? '') !== '1') respond(403, ['error' => 'forbidden', 'message' => 'Anfrage nicht erlaubt.']);
}

function currentDocument(): array {
    $row = db()->query('SELECT rev, data, updated_at, device FROM pt_document WHERE id = 1')->fetch();
    if (!$row) return ['rev' => 0, 'data' => null, 'updatedAt' => 0, 'device' => ''];
    return [
        'rev' => (int) $row['rev'],
        'data' => json_decode($row['data'], true),
        'updatedAt' => (int) $row['updated_at'],
        'device' => $row['device'],
    ];
}

function pruneHistory(PDO $pdo): void {
    $cutoff = date('Y-m-d', time() - HISTORY_KEEP_DAYS * 86400);
    $st = $pdo->prepare('DELETE FROM pt_history
        WHERE id NOT IN (SELECT id FROM (SELECT id FROM pt_history ORDER BY id DESC LIMIT ' . HISTORY_KEEP_LATEST . ') latest)
          AND id NOT IN (SELECT id FROM (SELECT MAX(id) AS id FROM pt_history WHERE day >= ? GROUP BY day) daily)');
    $st->execute([$cutoff]);
}

/* ---------------------------------------------------------------- Web-Push (tägliche Erinnerung)
   Gesendet werden Mitteilungen ohne Inhalt – der Service Worker zeigt den Text an, den die App
   beim Einschalten in der jeweiligen Sprache hinterlegt hat. Dadurch genügt die VAPID-Anmeldung
   (ES256-Signatur mit openssl), eine Verschlüsselung der Nachricht ist nicht nötig. */

function b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

function kvGet(string $k): ?string {
    $st = db()->prepare('SELECT v FROM pt_kv WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string) $v;
}
function kvSet(string $k, string $v): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM pt_kv WHERE k = ?')->execute([$k]);
    $pdo->prepare('INSERT INTO pt_kv (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

/** VAPID-Schlüsselpaar (P-256) – wird beim ersten Bedarf erzeugt und in der Datenbank abgelegt. */
function vapidKey() {
    $pem = kvGet('vapid_private');
    if ($pem === null) {
        if (!function_exists('openssl_pkey_new')) throw new RuntimeException('PHP-Erweiterung openssl fehlt');
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$key || !openssl_pkey_export($key, $pem)) throw new RuntimeException('VAPID-Schlüssel konnte nicht erzeugt werden');
        kvSet('vapid_private', $pem);
    }
    return openssl_pkey_get_private($pem);
}
function vapidPublic(): string {
    $d = openssl_pkey_get_details(vapidKey());
    return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
}
/** DER-Signatur (SEQUENCE{INTEGER r, INTEGER s}) → 64 Byte r||s, wie JWT/ES256 sie verlangt */
function derToRaw(string $der): string {
    $pos = 2;
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$pos + 1]);
        $int = substr($der, $pos + 2, $len);
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        $pos += 2 + $len;
    }
    return $out;
}
function vapidHeader(string $endpoint): string {
    $u = parse_url($endpoint);
    $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
    $head = b64url(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = b64url(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => (string) config()['push_contact']], JSON_UNESCAPED_SLASHES));
    openssl_sign("$head.$claims", $der, vapidKey(), OPENSSL_ALGO_SHA256);
    return 'vapid t=' . "$head.$claims." . b64url(derToRaw($der)) . ', k=' . b64url(vapidPublic());
}
/** Eine Mitteilung ohne Inhalt senden. Rückgabe: HTTP-Status des Push-Dienstes (0 = nicht erreichbar). */
function sendPush(string $endpoint): int {
    if (!preg_match('~^https://~', $endpoint)) return 400;
    $headers = ['Authorization: ' . vapidHeader($endpoint), 'TTL: 43200', 'Urgency: normal', 'Content-Length: 0'];
    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => '', 'ignore_errors' => true, 'timeout' => 15]]);
    @file_get_contents($endpoint, false, $ctx);
    return isset($http_response_header[0]) && preg_match('~\s(\d{3})\s~', $http_response_header[0], $m) ? (int) $m[1] : 0;
}
/** Heute (in der Zeitzone des Geräts) schon Zeit erfasst? Dann braucht es keine Erinnerung. */
function loggedOn(?array $data, string $day): bool {
    foreach (($data['timeEntries'] ?? []) as $e) if (($e['date'] ?? '') === $day) return true;
    return false;
}
/** Alle fälligen Erinnerungen senden (Cron). */
function runPush(): array {
    $doc = currentDocument();
    $sent = 0; $removed = 0; $skipped = 0;
    foreach (db()->query('SELECT * FROM pt_push')->fetchAll() as $row) {
        try { $now = new DateTime('now', new DateTimeZone($row['tz'])); } catch (Throwable $e) { $now = new DateTime('now'); }
        $day = $now->format('Y-m-d');
        if ($row['last_day'] === $day || $now->format('H:i') < $row['remind_at']) continue;
        if (!in_array($now->format('N'), explode(',', $row['days']), true)) continue;
        db()->prepare('UPDATE pt_push SET last_day = ? WHERE id = ?')->execute([$day, $row['id']]);
        if (loggedOn($doc['data'], $day)) { $skipped++; continue; }
        $code = sendPush($row['endpoint']);
        if ($code === 404 || $code === 410) { db()->prepare('DELETE FROM pt_push WHERE id = ?')->execute([$row['id']]); $removed++; }
        elseif ($code >= 200 && $code < 300) $sent++;
        else error_log("Projekttracker: Push fehlgeschlagen ($code)");
    }
    return ['sent' => $sent, 'skipped' => $skipped, 'removed' => $removed];
}

/* ---------------------------------------------------------------- Aktionen */

// Aufruf von der Kommandozeile: php api.php push-run
if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'push-run') { fwrite(STDERR, "Aufruf: php api.php push-run\n"); exit(1); }
    echo json_encode(runPush()), PHP_EOL;
    exit(0);
}

$action = (string) ($_GET['action'] ?? 'status');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

switch ($action) {
    case 'status': {
        $configured = passwordConfigured();
        $authed = false;
        $dbError = null;
        if ($configured) {
            try { $authed = currentSession() !== null; }
            catch (Throwable $e) { $dbError = 'Die Datenbank ist nicht erreichbar. Prüfe die Einstellungen in config.php.'; error_log('Projekttracker: ' . $e->getMessage()); }
        }
        respond(200, [
            'app' => 'projekttracker',
            'api' => API_VERSION,
            'configured' => $configured,
            'authenticated' => $authed,
            'secure' => isHttps() || isLocalhost(),
            'dbError' => $dbError,
            // Vorbereitung Stufe B: eigene Logins für Teammitglieder (noch nicht aktiv)
            'features' => ['accounts' => false, 'push' => function_exists('openssl_pkey_new')],
        ]);
    }

    case 'login': {
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        if (!passwordConfigured()) respond(503, ['error' => 'not_configured', 'message' => 'Auf dem Server ist noch kein Passwort festgelegt (config.php).']);
        $pdo = db();
        $ip = clientIp();
        $pdo->prepare('DELETE FROM pt_login_fails WHERE at < ?')->execute([time() - LOGIN_WINDOW]);
        $st = $pdo->prepare('SELECT COUNT(*) FROM pt_login_fails WHERE ip = ?');
        $st->execute([$ip]);
        if ((int) $st->fetchColumn() >= LOGIN_MAX_FAILS) {
            respond(429, ['error' => 'locked', 'message' => 'Zu viele Fehlversuche. Bitte warte 15 Minuten.']);
        }
        $in = body();
        if (!checkPassword((string) ($in['password'] ?? ''))) {
            $pdo->prepare('INSERT INTO pt_login_fails (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
            usleep(800000);
            respond(401, ['error' => 'wrong_password', 'message' => 'Falsches Passwort.']);
        }
        $pdo->prepare('DELETE FROM pt_login_fails WHERE ip = ?')->execute([$ip]);
        $pdo->prepare('DELETE FROM pt_sessions WHERE expires_at < ?')->execute([time()]);
        $token = bin2hex(random_bytes(32));
        $expires = time() + max(1, (int) config()['session_days']) * 86400;
        $pdo->prepare('INSERT INTO pt_sessions (token_hash, created_at, expires_at, device) VALUES (?, ?, ?, ?)')
            ->execute([hash('sha256', $token), time(), $expires, deviceName($in)]);
        setSessionCookie($token, $expires);
        respond(200, ['ok' => true]);
    }

    case 'logout': {
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        $token = $_COOKIE[COOKIE_NAME] ?? '';
        if (is_string($token) && $token !== '') {
            db()->prepare('DELETE FROM pt_sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
        setSessionCookie('', time() - 3600);
        respond(200, ['ok' => true]);
    }

    case 'data': {
        requireAuth();
        if ($method === 'GET') respond(200, currentDocument());
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        $in = body();
        if (!isset($in['data']) || !is_array($in['data']) || !isset($in['data']['projects']) || !is_array($in['data']['projects'])) {
            respond(400, ['error' => 'bad_data', 'message' => 'Keine gültigen Projekttracker-Daten.']);
        }
        $baseRev = (int) ($in['baseRev'] ?? -1);
        $device = deviceName($in);
        $json = json_encode($in['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $row = $pdo->query('SELECT rev FROM pt_document WHERE id = 1' . ($mysql ? ' FOR UPDATE' : ''))->fetch();
            $rev = $row ? (int) $row['rev'] : 0;
            if ($baseRev !== $rev) {
                $pdo->rollBack();
                respond(409, ['error' => 'conflict'] + currentDocument());
            }
            $now = (int) round(microtime(true) * 1000);
            $newRev = $rev + 1;
            if ($row) {
                $pdo->prepare('UPDATE pt_document SET rev = ?, data = ?, updated_at = ?, device = ? WHERE id = 1')
                    ->execute([$newRev, $json, $now, $device]);
            } else {
                $pdo->prepare('INSERT INTO pt_document (id, rev, data, updated_at, device) VALUES (1, ?, ?, ?, ?)')
                    ->execute([$newRev, $json, $now, $device]);
            }
            $pdo->prepare('INSERT INTO pt_history (rev, data, saved_at, day, device) VALUES (?, ?, ?, ?, ?)')
                ->execute([$newRev, $json, $now, date('Y-m-d'), $device]);
            pruneHistory($pdo);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        respond(200, ['ok' => true, 'rev' => $newRev, 'updatedAt' => $now]);
    }

    case 'history': {
        requireAuth();
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id > 0) {
            $st = db()->prepare('SELECT id, rev, data, saved_at, device FROM pt_history WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch();
            if (!$row) respond(404, ['error' => 'not_found', 'message' => 'Diesen Stand gibt es nicht mehr.']);
            respond(200, ['id' => (int) $row['id'], 'rev' => (int) $row['rev'], 'savedAt' => (int) $row['saved_at'], 'device' => $row['device'], 'data' => json_decode($row['data'], true)]);
        }
        $rows = db()->query('SELECT id, rev, saved_at, device, LENGTH(data) AS size FROM pt_history ORDER BY id DESC LIMIT 200')->fetchAll();
        respond(200, ['items' => array_map(fn ($r) => [
            'id' => (int) $r['id'], 'rev' => (int) $r['rev'], 'savedAt' => (int) $r['saved_at'], 'device' => $r['device'], 'size' => (int) $r['size'],
        ], $rows)]);
    }

    case 'push-key': {
        requireAuth();
        respond(200, ['key' => b64url(vapidPublic())]);
    }

    case 'push-subscribe': {
        requireAuth();
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        $in = body();
        $endpoint = (string) ($in['endpoint'] ?? '');
        if (!preg_match('~^https://[^\s]+$~', $endpoint) || strlen($endpoint) > 2000) respond(400, ['error' => 'bad_json', 'message' => 'Ungültige Anfrage.']);
        $at = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($in['time'] ?? '')) ? $in['time'] : '18:00';
        $tz = in_array($in['tz'] ?? '', timezone_identifiers_list(), true) ? $in['tz'] : date_default_timezone_get();
        $days = implode(',', array_values(array_unique(array_filter(array_map('strval', (array) ($in['days'] ?? [])), fn ($d) => preg_match('/^[1-7]$/', $d))))) ?: '1,2,3,4,5';
        $id = hash('sha256', $endpoint);
        $pdo = db();
        $pdo->prepare('DELETE FROM pt_push WHERE id = ?')->execute([$id]);
        // Schon heute nach der Uhrzeit eingeschaltet → erst ab morgen erinnern
        $today = (new DateTime('now', new DateTimeZone($tz)))->format('Y-m-d');
        $pdo->prepare('INSERT INTO pt_push (id, endpoint, remind_at, tz, days, last_day, device, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $endpoint, $at, $tz, $days, (new DateTime('now', new DateTimeZone($tz)))->format('H:i') >= $at ? $today : '', deviceName($in), time()]);
        respond(200, ['ok' => true]);
    }

    case 'push-unsubscribe': {
        requireAuth();
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        $in = body();
        db()->prepare('DELETE FROM pt_push WHERE id = ?')->execute([hash('sha256', (string) ($in['endpoint'] ?? ''))]);
        respond(200, ['ok' => true]);
    }

    case 'push-test': {
        requireAuth();
        if ($method !== 'POST') respond(405, ['error' => 'method']);
        requireAppRequest();
        $in = body();
        $code = sendPush((string) ($in['endpoint'] ?? ''));
        respond($code >= 200 && $code < 300 ? 200 : 502, ['ok' => $code >= 200 && $code < 300, 'status' => $code]);
    }

    case 'push-run': {
        $key = (string) config()['cron_key'];
        if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) respond(403, ['error' => 'forbidden', 'message' => 'Anfrage nicht erlaubt.']);
        respond(200, runPush());
    }

    default:
        respond(404, ['error' => 'unknown_action']);
}
