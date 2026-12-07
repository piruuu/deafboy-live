<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');

require_once __DIR__ . '/app/bootstrap.php';

$channelId = deafboyEnv('DEAFBOY_YOUTUBE_CHANNEL_ID') ?? '';
$cacheFile = deafboyDataPath('youtube-feed-' . basename($channelId) . '.json');
$cacheTtl = 600;

function sendJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!preg_match('/^UC[A-Za-z0-9_-]{22}$/D', $channelId)) {
    sendJson(['videos' => []]);
}

if (is_file($cacheFile) && filemtime($cacheFile) > time() - $cacheTtl) {
    readfile($cacheFile);
    exit;
}

$feedUrl = 'https://www.youtube.com/feeds/videos.xml?channel_id=' . rawurlencode($channelId);
$body = false;

if (function_exists('curl_init')) {
    $curl = curl_init($feedUrl);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'Deafboy website feed reader/1.0',
    ] + deafboyCurlSecureOptions());
    $body = curl_exec($curl);
    curl_close($curl);
} else {
    $context = stream_context_create([
        'http' => [
            'timeout' => 10,
            'user_agent' => 'Deafboy website feed reader/1.0',
        ],
    ]);
    $body = @file_get_contents($feedUrl, false, $context);
}

$xml = is_string($body) ? simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA) : false;
$videos = [];

if ($xml !== false) {
    $namespaces = $xml->getNamespaces(true);
    $yt = $namespaces['yt'] ?? 'http://www.youtube.com/xml/schemas/2015';

    foreach ($xml->entry as $entry) {
        $videoId = trim((string) $entry->children($yt)->videoId);
        if ($videoId === '') {
            continue;
        }

        $videos[] = [
            'id' => $videoId,
            'title' => trim((string) $entry->title),
            'published' => trim((string) $entry->published),
            'url' => 'https://www.youtube.com/watch?v=' . rawurlencode($videoId),
            'thumbnail' => 'https://i.ytimg.com/vi/' . rawurlencode($videoId) . '/hqdefault.jpg',
        ];

        if (count($videos) >= 6) {
            break;
        }
    }
}

if (!$videos && is_file($cacheFile)) {
    readfile($cacheFile);
    exit;
}

if ($xml === false) {
    sendJson(['videos' => [], 'error' => 'No se pudo cargar el feed de YouTube.'], 502);
}

$payload = [
    'channel' => 'https://www.youtube.com/channel/' . $channelId,
    'videos' => $videos,
    'updatedAt' => gmdate('c'),
];

try {
    deafboyEnsureDataDir();
    if (file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        error_log('No se pudo guardar la caché de YouTube.');
    }
} catch (Throwable $error) {
    error_log('No se pudo guardar la caché de YouTube: ' . $error->getMessage());
}
sendJson($payload);