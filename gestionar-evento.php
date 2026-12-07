<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
deafboyRequireAdmin();

require_once __DIR__ . '/song-events.php';

function escapeEventHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function eventNameLength(string $value): int
{
    $length = preg_match_all('/./us', $value);
    return $length === false ? PHP_INT_MAX : $length;
}

function extractPlaylistLines(string $contents): array
{
    // Elimina el BOM y normaliza a UTF-8 (los .m3u antiguos suelen venir en Windows-1252)
    $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
    if (!mb_check_encoding($contents, 'UTF-8')) {
        $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
    }

    $lines = [];
    $previousWasExtinf = false;
    foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/^#EXTINF:[^,]*,(.+)$/u', $line, $match)) {
            // "#EXTINF:320,Artista - Título" → "Artista - Título"
            $lines[] = trim($match[1]);
            $previousWasExtinf = true;
            continue;
        }
        if (str_starts_with($line, '#')) {
            continue;
        }
        // Línea de ruta: si venía de un EXTINF la canción ya está contada; si no
        // (m3u plano), usa el nombre de archivo sin extensión ni número de pista
        if (!$previousWasExtinf) {
            $name = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', basename(str_replace('\\', '/', $line))) ?? '';
            $name = trim(preg_replace('/^\d{1,3}\s*[-.]\s*/', '', $name) ?? $name);
            if ($name !== '') {
                $lines[] = $name;
            }
        }
        $previousWasExtinf = false;
    }

    return $lines;
}

/**
 * Devuelve el contenido de la lista subida, null si no se subió archivo o false si no es válida.
 */
function readUploadedPlaylist(mixed $upload): string|false|null
{
    if (!is_array($upload) || !isset($upload['error']) || !is_int($upload['error'])) {
        return null;
    }
    if ($upload['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $tmpName = $upload['tmp_name'] ?? null;
    $name = $upload['name'] ?? null;
    $size = $upload['size'] ?? null;
    if ($upload['error'] !== UPLOAD_ERR_OK || !is_string($tmpName) || !is_string($name) || !is_int($size)
        || $size > 1048576 || !preg_match('/\.m3u8?$/i', $name) || !is_uploaded_file($tmpName)
    ) {
        return false;
    }
    $contents = file_get_contents($tmpName, false, null, 0, 1048577);
    if (!is_string($contents) || strlen($contents) > 1048576 || str_contains($contents, "\0")) {
        return false;
    }

    return $contents;
}

$notice = $_SESSION['song_event_notice'] ?? null;
unset($_SESSION['song_event_notice']);
$databaseError = false;
$database = null;
$event = ['name' => '', 'active' => 0, 'updated_at' => ''];
$songs = [];

try {
    $database = songEventDatabase();
    $event = currentSongEvent($database);
    $songs = listEventSongs($database);
} catch (Throwable $error) {
    error_log('No se pudo cargar el gestor de eventos de canciones: ' . $error->getMessage());
    $databaseError = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $database instanceof PDO) {
    $message = '';
    $type = 'error';
    $token = deafboyInputString($_POST, 'csrf_token');
    $action = deafboyInputString($_POST, 'action');

    if (!deafboyCsrfValid($token)) {
        $message = 'La sesión del formulario ha caducado. Recarga la página e inténtalo de nuevo.';
    } elseif ($action === 'activate') {
        $name = trim(deafboyInputString($_POST, 'event_name'));
        if ($name === '' || eventNameLength($name) > 100 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            $message = 'Escribe un nombre de evento válido (hasta 100 caracteres).';
        } else {
            try {
                updateSongEvent($database, $name, true);
                $message = 'Evento activado. Ya se pueden enviar peticiones con el QR.';
                $type = 'success';
            } catch (Throwable $error) {
                error_log('No se pudo activar el evento de canciones: ' . $error->getMessage());
                $message = 'No se pudo guardar el evento. Inténtalo de nuevo.';
            }
        }
    } elseif ($action === 'finish') {
        try {
            updateSongEvent($database, (string)$event['name'], false);
            $message = 'Evento finalizado. El formulario público ya no acepta peticiones.';
            $type = 'success';
        } catch (Throwable $error) {
            error_log('No se pudo finalizar el evento de canciones: ' . $error->getMessage());
            $message = 'No se pudo finalizar el evento. Inténtalo de nuevo.';
        }
    } elseif ($action === 'save_songs') {
        $playlist = readUploadedPlaylist($_FILES['playlist_file'] ?? null);
        $uploadError = $playlist === false;
        if (is_string($playlist)) {
            $raw = implode("\n", extractPlaylistLines($playlist));
        } else {
            $raw = str_replace("\r", "\n", deafboyInputString($_POST, 'song_list'));
        }
        if ($uploadError) {
            $message = 'No se pudo leer el archivo. Sube una lista .m3u o .m3u8 de menos de 1 MB.';
        } elseif (strlen($raw) > 60000) {
            $message = 'La lista es demasiado larga.';
        } else {
            $parsed = [];
            $invalid = 0;
            foreach (explode("\n", $raw) as $line) {
                $line = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $line) ?? '');
                if ($line === '') {
                    continue;
                }
                if (eventNameLength($line) > 160) {
                    $invalid++;
                    continue;
                }
                $parts = explode(' - ', $line, 2);
                $parsed[] = count($parts) === 2
                    ? ['artist' => trim($parts[0]), 'title' => trim($parts[1])]
                    : ['artist' => '', 'title' => $line];
            }
            if (count($parsed) > 300) {
                $message = 'La lista admite un máximo de 300 canciones.';
            } else {
                try {
                    replaceEventSongs($database, $parsed);
                    $type = 'success';
                    $message = $parsed === []
                        ? 'Lista vaciada. El formulario público vuelve a ser solo de texto libre.'
                        : 'Lista guardada con ' . count($parsed) . ' canciones. Los likes se han reiniciado.';
                    if ($invalid > 0) {
                        $message .= " Se omitieron {$invalid} líneas de más de 160 caracteres.";
                    }
                } catch (Throwable $error) {
                    error_log('No se pudo guardar la lista de canciones del evento: ' . $error->getMessage());
                    $message = 'No se pudo guardar la lista. Inténtalo de nuevo.';
                }
            }
        }
    } else {
        $message = 'Acción no válida.';
    }

    $_SESSION['song_event_notice'] = ['type' => $type, 'message' => $message];
    header('Location: gestionar-evento.php', true, 303);
    exit;
}

$csrfToken = deafboyCsrfToken();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Gestionar peticiones — DEAFBOY</title>
  <link rel="stylesheet" href="style.css">
</head>
<body class="request-page event-admin-page">
  <main class="section">
    <div class="container">
      <header class="request-heading">
        <p class="section-label">PANEL PRIVADO · DEAFBOY</p>
        <h1 class="section-title">Peticiones de <span>canciones</span></h1>
        <p class="request-intro">Pon nombre al evento, activa las solicitudes y prepara el QR para imprimir.</p>
      </header>

      <?php if ($databaseError): ?>
      <p class="request-status request-status--error" role="alert">No se pudo acceder a los datos del evento. Comprueba que la carpeta data tenga permisos de escritura.</p>
      <?php endif; ?>
      <?php if (is_array($notice)): ?>
      <p class="request-status request-status--<?= escapeEventHtml($notice['type'] === 'success' ? 'success' : 'error') ?>" role="status">
        <?= escapeEventHtml((string)$notice['message']) ?>
      </p>
      <?php endif; ?>

      <section class="request-card event-admin-card">
        <p class="event-admin-state <?= (int)$event['active'] === 1 ? 'event-admin-state--active' : 'event-admin-state--closed' ?>">
          <?= (int)$event['active'] === 1 ? 'Solicitudes activas' : 'Solicitudes desactivadas' ?>
        </p>
        <?php if ((string)$event['name'] !== ''): ?>
        <p class="event-admin-current">Evento: <strong><?= escapeEventHtml((string)$event['name']) ?></strong></p>
        <?php endif; ?>

        <form class="request-form" method="post" action="gestionar-evento.php">
          <input type="hidden" name="csrf_token" value="<?= escapeEventHtml($csrfToken) ?>">
          <input type="hidden" name="action" value="activate">
          <div>
            <label for="event_name">Nombre del evento</label>
            <input id="event_name" name="event_name" type="text" maxlength="100" required
              value="<?= escapeEventHtml((string)$event['name']) ?>" placeholder="Ej.: Cumpleaños de María">
          </div>
          <button type="submit" class="btn btn-primary" <?= $databaseError ? 'disabled' : '' ?>>
            <i class="fas fa-play" aria-hidden="true"></i> Guardar y activar
          </button>
        </form>

        <?php if ((int)$event['active'] === 1): ?>
        <form class="event-admin-finish" method="post" action="gestionar-evento.php">
          <input type="hidden" name="csrf_token" value="<?= escapeEventHtml($csrfToken) ?>">
          <input type="hidden" name="action" value="finish">
          <button type="submit" class="btn btn-outline">Finalizar evento</button>
        </form>
        <?php endif; ?>

        <a class="btn btn-outline event-admin-print-link" href="imprimir-qr.php">
          <i class="fas fa-print" aria-hidden="true"></i> Abrir apartado para imprimir el QR
        </a>
      </section>

      <?php
        $songsForEditing = $songs;
        usort($songsForEditing, static fn(array $a, array $b): int => (int)$a['position'] <=> (int)$b['position']);
        $songListText = implode("\n", array_map(
            static fn(array $song): string => (string)$song['artist'] !== ''
                ? $song['artist'] . ' - ' . $song['title']
                : (string)$song['title'],
            $songsForEditing
        ));
      ?>
      <section class="request-card event-admin-card">
        <h2>Lista de canciones del evento</h2>
        <p>Una canción por línea con el formato <strong>Artista - Título</strong> (el artista es opcional). El público podrá pedirlas y darles like. Al guardar se sustituye la lista anterior y se reinician los likes.</p>
        <form class="request-form" method="post" action="gestionar-evento.php" enctype="multipart/form-data">
          <input type="hidden" name="csrf_token" value="<?= escapeEventHtml($csrfToken) ?>">
          <input type="hidden" name="action" value="save_songs">
          <div>
            <label for="playlist_file">Importar lista .m3u8 (por ejemplo, exportada de rekordbox)</label>
            <input id="playlist_file" name="playlist_file" type="file" accept=".m3u,.m3u8,audio/x-mpegurl,application/vnd.apple.mpegurl">
            <p class="event-admin-hint">Si eliges un archivo, se importa en lugar del texto de abajo.</p>
          </div>
          <div>
            <label for="song_list">Canciones (<?= count($songs) ?> guardadas)</label>
            <textarea id="song_list" name="song_list" rows="10"
              placeholder="Gigi D'Agostino - L'Amour Toujours&#10;Paul Elstak - Rainbow in the Sky"><?= escapeEventHtml($songListText) ?></textarea>
          </div>
          <button type="submit" class="btn btn-primary" <?= $databaseError ? 'disabled' : '' ?>>
            <i class="fas fa-list" aria-hidden="true"></i> Guardar lista
          </button>
        </form>

        <?php if ($songs !== []): ?>
        <div class="event-admin-likes">
          <h3>Likes del público</h3>
          <ol>
            <?php foreach ($songs as $song): ?>
            <li>
              <span><?= escapeEventHtml((string)$song['title']) ?><?= (string)$song['artist'] !== '' ? ' — ' . escapeEventHtml((string)$song['artist']) : '' ?></span>
              <strong><i class="fas fa-heart" aria-hidden="true"></i> <?= (int)$song['likes'] ?></strong>
            </li>
            <?php endforeach; ?>
          </ol>
        </div>
        <?php endif; ?>
      </section>

      <div class="request-actions">
        <a class="btn btn-outline" href="estadisticas.php">Volver a estadísticas</a>
        <a class="contact-email" href="<?= escapeEventHtml(deafboyLogoutUrl()) ?>">Salir del panel</a>
      </div>
    </div>
  </main>
</body>
</html>
