<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('DEAFBOY_DEMO_MODE') !== '1') {
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';
require DEAFBOY_ROOT . '/song-events.php';

$database = songEventDatabase();
$database->exec('BEGIN IMMEDIATE');
try {
    $event = currentSongEvent($database);
    if ($event['name'] !== '' || (int)$event['active'] !== 0 || listEventSongs($database)) {
        $database->exec('COMMIT');
        fwrite(STDOUT, "An event already exists. It was left intact.\n");
        exit;
    }

    $insert = $database->prepare('INSERT INTO event_songs (position, artist, title) VALUES (?, ?, ?)');
    $insert->execute([1, 'Demo Ensemble', 'Midnight Signals']);
    $insert->execute([2, 'Sample Selectors', 'Neon Echoes']);
    $insert->execute([3, 'Example Orchestra', 'Last Light']);
    updateSongEvent($database, 'DEAFBOY Demo Session', true);
    $database->exec('COMMIT');
} catch (Throwable $error) {
    $database->exec('ROLLBACK');
    throw $error;
}
fwrite(STDOUT, "Demo event created.\n");
