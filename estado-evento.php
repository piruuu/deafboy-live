<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Método no permitido.']);
    exit;
}

require_once __DIR__ . '/song-events.php';

try {
    $event = currentSongEvent(songEventDatabase());
    echo json_encode([
        'active' => (int)$event['active'] === 1,
        'name' => (string)$event['name'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('No se pudo consultar el estado público del evento: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo consultar el evento.']);
}
