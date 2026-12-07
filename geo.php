<?php
require_once __DIR__ . '/app/bootstrap.php';

function geoEnsureSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS geo_cache (
        ip         TEXT PRIMARY KEY,
        city       TEXT NOT NULL DEFAULT '',
        region     TEXT NOT NULL DEFAULT '',
        country    TEXT NOT NULL DEFAULT '',
        checked_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%S','now'))
    )");

    $columns = $pdo->query('PRAGMA table_info(visits)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('geo_consent', $columns, true)) {
        $pdo->exec('ALTER TABLE visits ADD COLUMN geo_consent INTEGER NOT NULL DEFAULT 0');
    }
    // Identificador seudónimo del visitante (HMAC de la IP); la IP se guarda anonimizada.
    if (!in_array('visitor_hash', $columns, true)) {
        $pdo->exec("ALTER TABLE visits ADD COLUMN visitor_hash TEXT NOT NULL DEFAULT ''");
    }
}

function geoLookup(PDO $pdo, string $ip): array {
    $empty = ['city' => '', 'region' => '', 'country' => ''];
    $publicIp = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if (!$publicIp) return $empty;

    $stmt = $pdo->prepare('SELECT city, region, country, checked_at FROM geo_cache WHERE ip = :ip');
    $stmt->execute([':ip' => $ip]);
    $cached = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($cached) {
        $ttl = ($cached['city'] || $cached['region'] || $cached['country']) ? 90 * 86400 : 86400;
        if (strtotime($cached['checked_at']) >= time() - $ttl) {
            return ['city' => $cached['city'], 'region' => $cached['region'], 'country' => $cached['country']];
        }
    }

    if (!function_exists('curl_init')) return $empty;

    $url = 'https://ipwho.is/' . rawurlencode($ip) . '?lang=es&fields=success,country,region,city';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 1000,
        CURLOPT_TIMEOUT_MS => 2500,
        CURLOPT_USERAGENT => 'DEAFBOY-Analytics/1.0',
    ] + deafboyCurlSecureOptions());
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    $location = $empty;
    $data = is_string($response) && $status === 200 ? json_decode($response, true) : null;
    if (is_array($data) && !empty($data['success'])) {
        foreach (['city', 'region', 'country'] as $field) {
            $location[$field] = isset($data[$field]) && is_string($data[$field])
                ? substr(trim($data[$field]), 0, 100)
                : '';
        }
    }

    $save = $pdo->prepare("INSERT OR REPLACE INTO geo_cache (ip, city, region, country, checked_at)
        VALUES (:ip, :city, :region, :country, strftime('%Y-%m-%dT%H:%M:%S','now'))");
    $save->execute([
        ':ip' => $ip,
        ':city' => $location['city'],
        ':region' => $location['region'],
        ':country' => $location['country'],
    ]);

    return $location;
}