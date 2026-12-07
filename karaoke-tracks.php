<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/app/bootstrap.php';

$playlistId = deafboyEnv('DEAFBOY_SPOTIFY_PLAYLIST_ID') ?? '';
if (!preg_match('/^[A-Za-z0-9]{22}$/D', $playlistId)) {
    echo '{"tracks":[],"count":0}';
    exit;
}
$url        = "https://open.spotify.com/playlist/{$playlistId}";
$cacheFile  = deafboyDataPath('karaoke-tracks-' . $playlistId . '.json');
$cacheTtl   = 3600;

// Caché local: evita que el endpoint se use para lanzar peticiones a Spotify en bucle.
if (is_file($cacheFile) && filemtime($cacheFile) > time() - $cacheTtl) {
    readfile($cacheFile);
    exit;
}

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 3,
    CURLOPT_TIMEOUT        => 12,
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => [
        'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Cache-Control: no-cache',
    ],
] + deafboyCurlSecureOptions());

$html     = curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!is_string($html) || $html === '' || $httpCode !== 200) {
    error_log('karaoke-tracks: no se pudo leer la playlist de Spotify (HTTP ' . $httpCode . ').');
    if (is_file($cacheFile)) {
        readfile($cacheFile);
        exit;
    }
    echo json_encode(['tracks' => [], 'error' => 'No se pudo cargar la playlist.']);
    exit;
}

// Extraer todos los track IDs únicos del HTML
preg_match_all('/spotify:track:([A-Za-z0-9]{22})/', $html, $matches);
$trackIds = array_values(array_unique($matches[1]));

if (empty($trackIds)) {
    // Intentar extraer desde URLs de /track/
    preg_match_all('#/track/([A-Za-z0-9]{22})#', $html, $matches2);
    $trackIds = array_values(array_unique($matches2[1]));
}

$payload = json_encode([
    'playlist' => $playlistId,
    'tracks' => $trackIds,
    'count'  => count($trackIds),
]);

if ($trackIds) {
    try {
        deafboyEnsureDataDir();
        @file_put_contents($cacheFile, $payload, LOCK_EX);
    } catch (Throwable $error) {
        error_log('karaoke-tracks: no se pudo guardar la caché: ' . $error->getMessage());
    }
}

echo $payload;
