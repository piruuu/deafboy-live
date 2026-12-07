<?php
/**
 * registro.php — Receptor de eventos de analíticas DEAFBOY
 * Acepta sólo POST con JSON. Guarda en SQLite con IPs anonimizadas.
 */
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/geo.php';

if (deafboyEnv('DEAFBOY_ANALYTICS_ENABLED') !== '1' || deafboyEnv('DEAFBOY_DEMO_MODE') === '1') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// Limitar tamaño del payload
$raw = file_get_contents('php://input');
if (!$raw || strlen($raw) > 2048) {
    http_response_code(400);
    exit;
}

$d = json_decode($raw, true);
if (!is_array($d)) {
    http_response_code(400);
    exit;
}

// --- IP real: X-Forwarded-For solo se acepta desde proxies de confianza (DEAFBOY_TRUSTED_PROXIES) ---
$clientIp = deafboyClientIp();

// --- Límite anti-abuso por IP (un visitante normal genera pocas decenas de eventos) ---
try {
    $rateSubject = deafboyRateLimitSubject($clientIp);
    if (deafboyRateLimitRetryAfter('analytics', $rateSubject, 300, 600) > 0) {
        http_response_code(429);
        exit;
    }
    deafboyRateLimitHit('analytics', $rateSubject);
} catch (Throwable $e) {
    error_log('No se pudo aplicar el límite de analíticas: ' . $e->getMessage());
}

// --- Privacidad: se guarda la IP anonimizada y un identificador seudónimo, nunca la IP completa ---
$ip = deafboyAnonymizeIp($clientIp);
try {
    $visitorHash = deafboyVisitorHash($clientIp);
} catch (Throwable $e) {
    error_log('No se pudo seudonimizar la IP del visitante: ' . $e->getMessage());
    $visitorHash = '';
}

// --- Lista blanca de eventos permitidos ---
$allowedEvents = ['pageview', 'leave', 'section', 'click_music', 'click_social', 'contact_submit', 'geo_consent'];
$event = in_array(isset($d['event']) ? $d['event'] : '', $allowedEvents)
    ? $d['event']
    : 'pageview';

// Keep paths and referring hosts while dropping credentials, queries and fragments.
$pagePath = parse_url(deafboyInputString($d, 'page'), PHP_URL_PATH);
$page = is_string($pagePath) && str_starts_with($pagePath, '/') ? substr($pagePath, 0, 255) : '/';
$referrer = deafboyInputString($d, 'referrer') ?: deafboyInputString($_SERVER, 'HTTP_REFERER');
$refHost = parse_url($referrer, PHP_URL_HOST);
$ref = is_string($refHost) ? substr($refHost, 0, 255) : '';
$screen = preg_replace('/[^0-9x]/', '', substr(deafboyInputString($d, 'screen'), 0, 15));
$lang = preg_replace('/[^a-zA-Z\-]/', '', substr(deafboyInputString($d, 'language'), 0, 10));
$timeOn = max(0, min(86400, filter_var($d['timeOnPage'] ?? 0, FILTER_VALIDATE_INT) ?: 0));
$section = preg_replace('/[^a-zA-Z0-9\-_]/', '', substr(deafboyInputString($d, 'section'), 0, 50));
$isNew = (int)filter_var($d['isNew'] ?? false, FILTER_VALIDATE_BOOL);
$geoConsent = (int)in_array($d['geoConsent'] ?? null, [1, '1'], true);

$ua = substr(deafboyInputString($_SERVER, 'HTTP_USER_AGENT'), 0, 512);

// --- Detección de navegador ---
function detectBrowser(string $ua): string {
    if (strpos($ua, 'Edg/')    !== false) return 'Edge';
    if (strpos($ua, 'Chrome')  !== false) return 'Chrome';
    if (strpos($ua, 'Firefox') !== false) return 'Firefox';
    if (strpos($ua, 'OPR/')    !== false || strpos($ua, 'Opera') !== false) return 'Opera';
    if (strpos($ua, 'Safari')  !== false) return 'Safari';
    if (strpos($ua, 'Trident') !== false || strpos($ua, 'MSIE') !== false) return 'IE';
    return 'Otro';
}

// --- Detección de SO ---
function detectOS(string $ua): string {
    if (strpos($ua, 'Android') !== false) return 'Android';
    if (strpos($ua, 'iPhone')  !== false || strpos($ua, 'iPad') !== false) return 'iOS';
    if (strpos($ua, 'Windows') !== false) return 'Windows';
    if (strpos($ua, 'Mac OS')  !== false) return 'macOS';
    if (strpos($ua, 'Linux')   !== false) return 'Linux';
    return 'Otro';
}

// --- Detección de dispositivo ---
function detectDevice(string $ua): string {
    if (preg_match('/iPad/i', $ua)) return 'Tablet';
    if (preg_match('/Mobile|Android|iPhone|iPod|BlackBerry|IEMobile|Opera Mini/i', $ua)) return 'Móvil';
    return 'Escritorio';
}

$browser = detectBrowser($ua);
$os      = detectOS($ua);
$device  = detectDevice($ua);

// --- Directorio de datos protegido (crea .htaccess de Apache 2.4 si falta) ---
try {
    $dataDir = deafboyEnsureDataDir();
} catch (Throwable $e) {
    error_log('No se pudo preparar el directorio de datos: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

// --- Guardar en SQLite ---
try {
    $pdo = new PDO('sqlite:' . $dataDir . '/analytics.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_TIMEOUT, 5);

    $pdo->exec("CREATE TABLE IF NOT EXISTS visits (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        ip         TEXT,
        browser    TEXT,
        os         TEXT,
        device     TEXT,
        referrer   TEXT,
        page       TEXT,
        event      TEXT,
        screen     TEXT,
        language   TEXT,
        time_on    INTEGER DEFAULT 0,
        section    TEXT,
        is_new     INTEGER DEFAULT 0,
        geo_consent INTEGER NOT NULL DEFAULT 0,
        created_at TEXT DEFAULT (strftime('%Y-%m-%dT%H:%M:%S','now'))
    )");
    geoEnsureSchema($pdo);
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_date  ON visits(created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_event ON visits(event)");

    if (in_array($event, ['pageview', 'geo_consent'], true) && $geoConsent) {
        geoLookup($pdo, $ip);
    }

    if ($event === 'geo_consent' && $geoConsent) {
        $consentVisit = $pdo->prepare("UPDATE visits SET geo_consent=1 WHERE id=(
            SELECT id FROM visits WHERE ip=:ip AND visitor_hash=:vh AND page=:page AND event='pageview' ORDER BY id DESC LIMIT 1
        )");
        $consentVisit->execute([':ip' => $ip, ':vh' => $visitorHash, ':page' => $page]);
    }

    $stmt = $pdo->prepare("
        INSERT INTO visits
            (ip, visitor_hash, browser, os, device, referrer, page, event, screen, language, time_on, section, is_new, geo_consent)
        VALUES
            (:ip, :vh, :br, :os, :dev, :ref, :page, :ev, :scr, :lang, :ton, :sec, :new, :geo_consent)
    ");
    $stmt->execute([
        ':ip'   => $ip,      ':vh'   => $visitorHash,      ':br'   => $browser, ':os'   => $os,
        ':dev'  => $device,  ':ref'  => $ref,      ':page' => $page,
        ':ev'   => $event,   ':scr'  => $screen,   ':lang' => $lang,
        ':ton'  => $timeOn,  ':sec'  => $section,  ':new'  => $isNew,
        ':geo_consent' => $geoConsent,
    ]);

    header('Content-Type: application/json');
    echo '{"ok":true}';
} catch (Throwable $e) {
    error_log('No se pudo registrar el evento de analíticas: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"ok":false}';
}
