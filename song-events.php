<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';

function songEventDatabase(): PDO
{
    $database = new PDO('sqlite:' . deafboyEnsureDataDir() . DIRECTORY_SEPARATOR . 'analytics.db');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->setAttribute(PDO::ATTR_TIMEOUT, 5);
    $database->exec("CREATE TABLE IF NOT EXISTS song_event (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        name TEXT NOT NULL DEFAULT '',
        active INTEGER NOT NULL DEFAULT 0 CHECK (active IN (0, 1)),
        updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%S','now'))
    )");
    $database->exec("INSERT OR IGNORE INTO song_event (id, name, active) VALUES (1, '', 0)");
    $database->exec("CREATE TABLE IF NOT EXISTS event_songs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        position INTEGER NOT NULL DEFAULT 0,
        artist TEXT NOT NULL DEFAULT '',
        title TEXT NOT NULL,
        likes INTEGER NOT NULL DEFAULT 0 CHECK (likes >= 0),
        preview_track_id INTEGER NOT NULL DEFAULT -1
    )");
    $columns = $database->query('PRAGMA table_info(event_songs)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('preview_track_id', $columns, true)) {
        $database->exec('ALTER TABLE event_songs ADD COLUMN preview_track_id INTEGER NOT NULL DEFAULT -1');
    }

    return $database;
}

function listEventSongs(PDO $database): array
{
    $rows = $database
        ->query('SELECT id, position, artist, title, likes FROM event_songs ORDER BY likes DESC, position ASC')
        ->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

function replaceEventSongs(PDO $database, array $songs): void
{
    $database->beginTransaction();
    try {
        $database->exec('DELETE FROM event_songs');
        $statement = $database->prepare('INSERT INTO event_songs (position, artist, title) VALUES (:position, :artist, :title)');
        foreach (array_values($songs) as $index => $song) {
            $statement->execute([
                ':position' => $index + 1,
                ':artist' => $song['artist'],
                ':title' => $song['title'],
            ]);
        }
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

function toggleEventSongLike(PDO $database, int $songId, bool $like): ?int
{
    $statement = $database->prepare($like
        ? 'UPDATE event_songs SET likes = likes + 1 WHERE id = :id'
        : 'UPDATE event_songs SET likes = MAX(likes - 1, 0) WHERE id = :id');
    $statement->execute([':id' => $songId]);
    if ($statement->rowCount() === 0) {
        return null;
    }

    $query = $database->prepare('SELECT likes FROM event_songs WHERE id = :id');
    $query->execute([':id' => $songId]);
    $likes = $query->fetchColumn();

    return $likes === false ? null : (int)$likes;
}

function deezerJson(string $url): ?array
{
    if (deafboyEnv('DEAFBOY_DEMO_MODE') === '1' || !function_exists('curl_init')) {
        return null;
    }
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_MAXFILESIZE => 1048576,
        CURLOPT_USERAGENT => 'DEAFBOY Live Experience',
    ] + deafboyCurlSecureOptions());
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if (!is_string($response) || $status !== 200) {
        return null;
    }
    $data = json_decode($response, true);

    return is_array($data) ? $data : null;
}

/** Devuelve el id de pista en Deezer, 0 si no hay resultados o null si la API falló. */
function findDeezerTrackId(string $artist, string $title): ?int
{
    $artist = trim(str_replace('"', '', $artist));
    $title = trim(str_replace('"', '', $title));
    $queries = [];
    if ($artist !== '') {
        $queries[] = 'artist:"' . $artist . '" track:"' . $title . '"';
    }
    $queries[] = trim($artist . ' ' . $title);

    foreach ($queries as $query) {
        $data = deezerJson('https://api.deezer.com/search?limit=1&q=' . rawurlencode($query));
        if ($data === null) {
            return null;
        }
        $track = $data['data'][0] ?? null;
        if (is_array($track) && isset($track['id'])) {
            return (int)$track['id'];
        }
    }

    return 0;
}

/**
 * Busca (y cachea) la pista en Deezer y devuelve la URL de su previa de 30 s.
 * La URL caduca en minutos, así que se cachea el id y la URL se pide fresca cada vez.
 */
function eventSongPreviewUrl(PDO $database, int $songId): array
{
    $query = $database->prepare('SELECT artist, title, preview_track_id FROM event_songs WHERE id = :id');
    $query->execute([':id' => $songId]);
    $song = $query->fetch(PDO::FETCH_ASSOC);
    if (!is_array($song)) {
        return ['exists' => false, 'url' => null];
    }

    $trackId = (int)$song['preview_track_id'];
    if ($trackId === -1) {
        $trackId = findDeezerTrackId((string)$song['artist'], (string)$song['title']);
        if ($trackId === null) {
            // Deezer no respondió: no cachear para reintentar más tarde
            return ['exists' => true, 'url' => null];
        }
        $update = $database->prepare('UPDATE event_songs SET preview_track_id = :track WHERE id = :id');
        $update->execute([':track' => $trackId, ':id' => $songId]);
    }
    if ($trackId <= 0) {
        return ['exists' => true, 'url' => null];
    }

    $track = deezerJson('https://api.deezer.com/track/' . $trackId);
    $preview = is_array($track) && isset($track['preview']) && is_string($track['preview']) ? $track['preview'] : '';

    return ['exists' => true, 'url' => isSafeDeezerPreviewUrl($preview) ? $preview : null];
}

/** Solo se entregan al navegador previas HTTPS servidas por la CDN de Deezer. */
function isSafeDeezerPreviewUrl(string $url): bool
{
    if ($url === '' || strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parts = parse_url($url);
    $host = strtolower((string)($parts['host'] ?? ''));

    return ($parts['scheme'] ?? '') === 'https'
        && ($host === 'dzcdn.net' || substr($host, -strlen('.dzcdn.net')) === '.dzcdn.net'
            || $host === 'deezer.com' || substr($host, -strlen('.deezer.com')) === '.deezer.com');
}

function currentSongEvent(PDO $database): array
{
    $event = $database->query('SELECT name, active, updated_at FROM song_event WHERE id = 1')
        ->fetch(PDO::FETCH_ASSOC);

    if (!is_array($event)) {
        throw new RuntimeException('No se pudo leer el evento actual.');
    }

    return $event;
}

function updateSongEvent(PDO $database, string $name, bool $active): void
{
    $statement = $database->prepare("UPDATE song_event
        SET name = :name, active = :active, updated_at = strftime('%Y-%m-%dT%H:%M:%S','now')
        WHERE id = 1");
    $statement->execute([
        ':name' => $name,
        ':active' => $active ? 1 : 0,
    ]);
}
