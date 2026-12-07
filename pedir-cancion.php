<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
deafboyStartSession();
require_once __DIR__ . '/song-events.php';

// Límites anti-spam persistentes (no dependen de la cookie de sesión).
const SONG_REQUEST_IP_MAX = 6;
const SONG_REQUEST_IP_WINDOW = 600;
const SONG_REQUEST_GLOBAL_MAX = 20;
const SONG_REQUEST_GLOBAL_WINDOW = 60;
const SONG_LIKE_IP_MAX = 60;
const SONG_LIKE_IP_WINDOW = 600;
const SONG_PREVIEW_IP_MAX = 30;
const SONG_PREVIEW_IP_WINDOW = 600;
// Cada previa consulta la API de Deezer: límite global para no abusar del servicio externo.
const SONG_PREVIEW_GLOBAL_MAX = 120;
const SONG_PREVIEW_GLOBAL_WINDOW = 60;

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function textLength(string $value): int
{
    $length = preg_match_all('/./us', $value);
    return $length === false ? PHP_INT_MAX : $length;
}

function normalizeRequestText(string $value): string
{
    $value = str_replace(["\r", "\n", "\t"], ' ', trim($value));
    $normalized = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
    return trim(is_string($normalized) ? $normalized : '');
}

function sendTelegramNotification(
    string $eventName,
    string $requester,
    string $song,
    string $artist,
    string $dedication
): void
{
    $settings = deafboyTelegramSettings();
    $token = $settings['bot_token'];
    $chatId = $settings['chat_id'];
    if (!preg_match('/^\d+:[A-Za-z0-9_-]+$/', $token) || $chatId === '') {
        throw new RuntimeException('Telegram todavía no está configurado.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('La extensión cURL de PHP no está disponible.');
    }

    $message = "🎵 Nueva petición de canción\nEvento: {$eventName}\nLa pide: {$requester}\nCanción: {$song}";
    if ($artist !== '') {
        $message .= "\nArtista: {$artist}";
    }
    if ($dedication !== '') {
        $message .= "\nDedicatoria: {$dedication}";
    }

    $curl = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'chat_id' => $chatId,
            'text' => $message,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ] + deafboyCurlSecureOptions());
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if (!is_string($response)) {
        throw new RuntimeException('No se pudo conectar con la API de Telegram.');
    }

    $result = json_decode($response, true);
    if (!is_array($result)) {
        throw new RuntimeException('Telegram devolvió una respuesta no válida (HTTP ' . $status . ').');
    }
    if ($status !== 200 || empty($result['ok'])) {
        $description = isset($result['description']) && is_string($result['description'])
            ? substr($result['description'], 0, 200)
            : '';
        if ($status === 401 || $status === 404) {
            throw new RuntimeException('Telegram rechazó el token; comprueba que sea el actual de BotFather.');
        }
        if ($status === 400 && stripos($description, 'chat not found') !== false) {
            throw new RuntimeException('Telegram no encuentra el chat; comprueba el chat_id y que hayas enviado /start al bot.');
        }
        if ($status === 403) {
            throw new RuntimeException('Telegram denegó el envío; comprueba que no hayas bloqueado el bot y que hayas enviado /start.');
        }
        throw new RuntimeException(
            'Telegram rechazó el envío (HTTP ' . $status . ')' . ($description !== '' ? ': ' . $description : '.')
        );
    }
}

/**
 * Devuelve un mensaje si se supera algún límite anti-spam; si no, registra el intento.
 * Si la base de datos de seguridad falla, no bloquea las peticiones (queda el límite de sesión).
 */
function songRequestRateLimitError(): ?string
{
    try {
        $ipSubject = deafboyRateLimitSubject(deafboyClientIp());
        if (deafboyRateLimitRetryAfter('song_request_ip', $ipSubject, SONG_REQUEST_IP_MAX, SONG_REQUEST_IP_WINDOW) > 0) {
            return 'Has enviado muchas peticiones seguidas. Espera unos minutos antes de pedir otra.';
        }
        if (deafboyRateLimitRetryAfter('song_request_all', 'all', SONG_REQUEST_GLOBAL_MAX, SONG_REQUEST_GLOBAL_WINDOW) > 0) {
            return 'Están llegando muchas peticiones a la vez. Prueba de nuevo en un minuto.';
        }
        deafboyRateLimitHit('song_request_ip', $ipSubject);
        deafboyRateLimitHit('song_request_all', 'all');
    } catch (Throwable $error) {
        error_log('No se pudo aplicar el límite de peticiones de canciones: ' . $error->getMessage());
    }

    return null;
}

function songJsonResponse(int $status, array $payload, int $retryAfter = 0): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($retryAfter > 0) {
        header('Retry-After: ' . $retryAfter);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function songIdFromInput(string $value): int
{
    return $value !== '' && strlen($value) <= 9 && ctype_digit($value) ? (int)$value : 0;
}

/**
 * Aplica los límites por IP (y opcionalmente global) de los endpoints JSON.
 * Devuelve los segundos de espera o 0 si se permite (y entonces registra el intento).
 */
function songEndpointRetryAfter(
    string $bucket,
    int $ipMax,
    int $ipWindow,
    int $globalMax = 0,
    int $globalWindow = 0,
    bool $failOpen = true
): int {
    try {
        $ipSubject = deafboyRateLimitSubject(deafboyClientIp());
        $retryAfter = deafboyRateLimitRetryAfter($bucket . '_ip', $ipSubject, $ipMax, $ipWindow);
        if ($retryAfter === 0 && $globalMax > 0) {
            $retryAfter = deafboyRateLimitRetryAfter($bucket . '_all', 'all', $globalMax, $globalWindow);
        }
        if ($retryAfter > 0) {
            return $retryAfter;
        }
        deafboyRateLimitHit($bucket . '_ip', $ipSubject);
        if ($globalMax > 0) {
            deafboyRateLimitHit($bucket . '_all', 'all');
        }
    } catch (Throwable $error) {
        error_log('No se pudo aplicar el límite de ' . $bucket . ': ' . $error->getMessage());
        return $failOpen ? 0 : 60;
    }

    return 0;
}

$demo = deafboyEnv('DEAFBOY_DEMO_MODE') === '1';
$event = ['name' => '', 'active' => 0];
$eventLoadError = false;
try {
    $event = currentSongEvent(songEventDatabase());
} catch (Throwable $error) {
    error_log('No se pudo comprobar el evento de peticiones: ' . $error->getMessage());
    $eventLoadError = true;
}

$notice = $_SESSION['song_request_notice'] ?? null;
unset($_SESSION['song_request_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['preview_song_id'])) {
    if ($eventLoadError || (int)$event['active'] !== 1) {
        songJsonResponse(409, ['error' => 'El evento no está activo.']);
    }
    $songId = songIdFromInput(deafboyInputString($_GET, 'preview_song_id'));
    if ($songId === 0) {
        songJsonResponse(400, ['error' => 'Canción no válida.']);
    }
    $retryAfter = songEndpointRetryAfter(
        'song_preview',
        SONG_PREVIEW_IP_MAX,
        SONG_PREVIEW_IP_WINDOW,
        SONG_PREVIEW_GLOBAL_MAX,
        SONG_PREVIEW_GLOBAL_WINDOW,
        false
    );
    if ($retryAfter > 0) {
        songJsonResponse(429, ['error' => 'Demasiadas previas seguidas. Espera un poco.'], $retryAfter);
    }
    $result = ['exists' => true, 'url' => null];
    try {
        $result = eventSongPreviewUrl(songEventDatabase(), $songId);
    } catch (Throwable $error) {
        error_log('No se pudo obtener la previa de una canción: ' . $error->getMessage());
    }
    if (!$result['exists']) {
        songJsonResponse(404, ['error' => 'La canción ya no está en la lista.']);
    }
    songJsonResponse(200, ['preview' => $result['url']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('like_song_id', $_POST)) {
    if ($eventLoadError || (int)$event['active'] !== 1) {
        songJsonResponse(409, ['error' => 'El evento no está activo.']);
    }
    $songId = songIdFromInput(deafboyInputString($_POST, 'like_song_id'));
    if ($songId === 0) {
        songJsonResponse(400, ['error' => 'Canción no válida.']);
    }
    if (!deafboyCsrfValid(deafboyInputString($_POST, 'csrf_token'))) {
        songJsonResponse(403, ['error' => 'La página ha caducado. Recárgala e inténtalo de nuevo.']);
    }
    $retryAfter = songEndpointRetryAfter('song_like', SONG_LIKE_IP_MAX, SONG_LIKE_IP_WINDOW);
    if ($retryAfter > 0) {
        songJsonResponse(429, ['error' => 'Demasiados likes seguidos. Espera un poco.'], $retryAfter);
    }

    $likedSongs = isset($_SESSION['liked_songs']) && is_array($_SESSION['liked_songs']) ? $_SESSION['liked_songs'] : [];
    $wantLike = empty($likedSongs[$songId]);
    try {
        $likes = toggleEventSongLike(songEventDatabase(), $songId, $wantLike);
    } catch (Throwable $error) {
        error_log('No se pudo registrar el like de una canción: ' . $error->getMessage());
        songJsonResponse(503, ['error' => 'No se pudo registrar el like. Inténtalo de nuevo.']);
    }
    if ($likes === null) {
        songJsonResponse(404, ['error' => 'La canción ya no está en la lista.']);
    }

    if ($wantLike) {
        $likedSongs[$songId] = true;
    } else {
        unset($likedSongs[$songId]);
    }
    $_SESSION['liked_songs'] = $likedSongs;

    songJsonResponse(200, ['likes' => $likes, 'liked' => $wantLike]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $requester = normalizeRequestText(deafboyInputString($_POST, 'requester'));
    $song = normalizeRequestText(deafboyInputString($_POST, 'song'));
    $artist = normalizeRequestText(deafboyInputString($_POST, 'artist'));
    $dedication = normalizeRequestText(deafboyInputString($_POST, 'dedication'));
    $honeypot = trim(deafboyInputString($_POST, 'website'));
    $lastRequest = (int)($_SESSION['song_request_last_sent'] ?? 0);
    $now = time();
    $message = '';
    $type = 'error';

    if ($eventLoadError) {
        $message = 'No se pudo comprobar si las solicitudes están abiertas. Prueba más tarde.';
    } elseif ((int)$event['active'] !== 1) {
        $message = 'Este evento ya ha terminado y no acepta más peticiones.';
    } elseif ($honeypot !== '') {
        $message = 'No se pudo enviar la solicitud.';
    } elseif (!deafboyCsrfValid(deafboyInputString($_POST, 'csrf_token'))) {
        $message = 'La página ha caducado. Vuelve a escribir tu petición y envíala de nuevo.';
    } elseif (
        $requester === ''
        || $song === ''
        || textLength($requester) > 60
        || textLength($song) > 120
        || textLength($artist) > 80
        || textLength($dedication) > 180
    ) {
        $message = 'Indica quién pide la canción y revisa los límites de longitud de los campos.';
    } elseif ($lastRequest > 0 && $now - $lastRequest < 30) {
        $message = 'Espera unos segundos antes de enviar otra petición.';
    } elseif (($rateLimitError = songRequestRateLimitError()) !== null) {
        $message = $rateLimitError;
    } else {
        try {
            if (!$demo) {
                sendTelegramNotification((string)$event['name'], $requester, $song, $artist, $dedication);
            }
            $_SESSION['song_request_last_sent'] = $now;
            $type = 'success';
            $message = $demo
                ? 'Petición de demostración recibida. No se ha guardado ni enviado a Telegram.'
                : '¡Petición enviada! El equipo del evento la recibirá por Telegram.';
        } catch (Throwable $error) {
            error_log('Error al enviar una petición de canción a Telegram: ' . $error->getMessage());
            $message = 'No se ha podido enviar la petición. Prueba de nuevo más tarde o avísame en cabina.';
            if (deafboyIsAdmin()) {
                $detail = $error instanceof RuntimeException
                    ? $error->getMessage()
                    : 'Error inesperado; revisa el registro de errores de PHP.';
                $message .= ' Detalle para administración: ' . $detail;
            }
        }
    }

    $_SESSION['song_request_notice'] = ['type' => $type, 'message' => $message];
    header('Location: pedir-cancion.php', true, 303);
    exit;
}

$songs = [];
if (!$eventLoadError && (int)$event['active'] === 1) {
    try {
        $songs = listEventSongs(songEventDatabase());
    } catch (Throwable $error) {
        error_log('No se pudo cargar la lista de canciones del evento: ' . $error->getMessage());
    }
}
$likedSongs = isset($_SESSION['liked_songs']) && is_array($_SESSION['liked_songs']) ? $_SESSION['liked_songs'] : [];

?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Pide una canción a DEAFBOY durante una sesión con solicitudes activas.">
  <title>Pide una canción — DEAFBOY</title>
  <link rel="icon" type="image/svg+xml" href="favicon.svg">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Orbitron:wght@400;700;900&family=Inter:wght@300;400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
  <link rel="stylesheet" href="style.css?v=20261201-1500">
</head>
<body class="request-page">
  <main class="section">
    <div class="container">
      <header class="request-heading">
        <?php if (!$eventLoadError && (int)$event['active'] === 1): ?>
        <p class="section-label"><?= escapeHtml((string)$event['name']) ?> · EN DIRECTO</p>
        <h1 class="section-title">Pide tu <span>canción</span></h1>
        <?php else: ?>
        <p class="section-label">DEAFBOY · SOLICITUDES</p>
        <h1 class="section-title">Peticiones <span>cerradas</span></h1>
        <?php endif; ?>
      </header>

      <?php if ($demo): ?>
      <p class="request-status request-status--success">Modo demostración. Usa datos ficticios. El formulario no guarda los datos enviados ni los envía a Telegram.</p>
      <?php endif; ?>

      <?php if ($eventLoadError): ?>
      <section class="request-card request-closed">
        <p class="request-status request-status--error" role="alert">No se pudo comprobar el estado del evento. Vuelve a intentarlo más tarde.</p>
      </section>
      <?php elseif ((int)$event['active'] === 1): ?>
      <div class="request-grid">
        <div class="btn song-request-live request-live-banner" role="status">
          <span class="song-request-live-details">
            <span class="song-request-live-event">Evento <?= escapeHtml((string)$event['name']) ?> - LIVE</span>
            <span class="song-request-rec"><span class="song-request-rec-dot" aria-hidden="true"></span> REC</span>
          </span>
        </div>
        <?php if (is_array($notice)): ?>
        <p class="request-status request-status--<?= escapeHtml($notice['type'] === 'success' ? 'success' : 'error') ?>" role="status">
          <?= escapeHtml((string)$notice['message']) ?>
        </p>
        <?php endif; ?>

        <?php if ($songs !== []): ?>
        <section class="request-card songlist-card">
          <h2>¿Qué quieres escuchar?</h2>
          <p>Dale like a tus favoritas o pídelas directamente. Las más votadas suben arriba.</p>
          <ul class="songlist" id="songList" data-csrf-token="<?= escapeHtml(deafboyCsrfToken()) ?>">
            <?php foreach ($songs as $song): ?>
            <?php $isLiked = !empty($likedSongs[(int)$song['id']]); ?>
            <li class="songlist-item">
              <div class="songlist-info">
                <strong><?= escapeHtml((string)$song['title']) ?></strong>
                <?php if ((string)$song['artist'] !== ''): ?>
                <span><?= escapeHtml((string)$song['artist']) ?></span>
                <?php endif; ?>
              </div>
              <div class="songlist-actions">
                <?php if (!$demo): ?>
                <button type="button" class="songlist-preview" data-song-id="<?= (int)$song['id'] ?>"
                  aria-label="Escuchar 20 segundos de <?= escapeHtml((string)$song['title']) ?>" title="Escuchar 20 segundos">
                  <i class="fas fa-play" aria-hidden="true"></i>
                </button>
                <?php endif; ?>
                <button type="button" class="songlist-like<?= $isLiked ? ' is-liked' : '' ?>"
                  data-song-id="<?= (int)$song['id'] ?>" aria-pressed="<?= $isLiked ? 'true' : 'false' ?>"
                  aria-label="Me gusta <?= escapeHtml((string)$song['title']) ?>">
                  <i class="fas fa-heart" aria-hidden="true"></i>
                  <span class="songlist-like-count"><?= (int)$song['likes'] ?></span>
                </button>
                <button type="button" class="btn btn-outline songlist-request"
                  data-song="<?= escapeHtml((string)$song['title']) ?>" data-artist="<?= escapeHtml((string)$song['artist']) ?>">
                  Pedir
                </button>
              </div>
            </li>
            <?php endforeach; ?>
          </ul>
        </section>
        <?php endif; ?>

        <section class="request-card request-form-card">
          <h2>¿No está la que estabas buscando?</h2>
          <p>¡Puedes solicitar la canción que quieras! Indica quién la pide y escribe el título. El artista y la dedicatoria son opcionales.</p>
          <form class="request-form" method="post" action="pedir-cancion.php">
            <?= deafboyCsrfField() ?>
            <div>
              <label for="requester">¿Quién la pide? *</label>
              <input id="requester" name="requester" type="text" maxlength="60" autocomplete="nickname" required placeholder="Tu nombre o apodo">
            </div>
            <div>
              <label for="song">Canción *</label>
              <input id="song" name="song" type="text" maxlength="120" autocomplete="off" required placeholder="Título de la canción">
            </div>
            <div>
              <label for="artist">Artista (opcional)</label>
              <input id="artist" name="artist" type="text" maxlength="80" autocomplete="off" placeholder="Nombre del artista">
            </div>
            <div>
              <label for="dedication">Dedicatoria (opcional)</label>
              <textarea id="dedication" name="dedication" rows="3" maxlength="180" placeholder="¿A quién se la dedicas?"></textarea>
            </div>
            <div class="request-honeypot" aria-hidden="true">
              <label for="website">Deja este campo vacío</label>
              <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
            </div>
            <button type="submit" class="btn btn-primary btn-full">
              Enviar petición <i class="fas fa-paper-plane" aria-hidden="true"></i>
            </button>
          </form>
        </section>
      </div>
      <?php else: ?>
      <section class="request-card request-closed">
        <?php if ((string)$event['name'] !== ''): ?>
        <p>El evento <strong><?= escapeHtml((string)$event['name']) ?></strong> ha terminado.</p>
        <?php else: ?>
        <p>Ahora mismo no hay ningún evento con peticiones de canciones abierto.</p>
        <?php endif; ?>
      </section>
      <?php endif; ?>


      <div class="request-actions">
        <a class="btn btn-outline" href="index.html">Volver al inicio</a>
        <a class="contact-email" href="privacidad.html">Privacidad</a>
      </div>
    </div>
  </main>

  <script>
    if (navigator.sendBeacon) {
      const visit = JSON.stringify({
        event: 'pageview',
        page: location.pathname,
        referrer: document.referrer,
        screen: screen.width + 'x' + screen.height,
        language: navigator.language || '',
        geoConsent: 0
      });
      navigator.sendBeacon('registro.php', new Blob([visit], { type: 'application/json' }));
    }

    const songList = document.getElementById('songList');
    if (songList) {
      const PREVIEW_MS = 20000;
      let previewAudio = null;
      let previewButton = null;
      let previewTimer = null;

      function stopPreview() {
        if (previewAudio) { previewAudio.pause(); previewAudio = null; }
        if (previewTimer) { clearTimeout(previewTimer); previewTimer = null; }
        if (previewButton) {
          previewButton.classList.remove('is-playing');
          previewButton.querySelector('i').className = 'fas fa-play';
          previewButton = null;
        }
      }

      songList.addEventListener('click', function (eventObject) {
        const playButton = eventObject.target.closest('.songlist-preview');
        if (playButton) {
          if (playButton.classList.contains('no-preview')) return;
          if (playButton === previewButton) { stopPreview(); return; }
          stopPreview();
          playButton.disabled = true;
          const audio = new Audio();
          audio.play().catch(function () {}); // desbloquea el audio en iOS durante el gesto del usuario
          fetch('pedir-cancion.php?preview_song_id=' + encodeURIComponent(playButton.dataset.songId), { credentials: 'same-origin' })
            .then(function (response) {
              if (!response.ok) throw new Error('preview failed');
              return response.json();
            })
            .then(function (data) {
              if (!data.preview) {
                playButton.classList.add('no-preview');
                playButton.title = 'Previa no disponible';
                return;
              }
              audio.src = data.preview;
              audio.addEventListener('ended', stopPreview);
              audio.addEventListener('error', stopPreview);
              return audio.play().then(function () {
                previewAudio = audio;
                previewButton = playButton;
                playButton.classList.add('is-playing');
                playButton.querySelector('i').className = 'fas fa-stop';
                previewTimer = setTimeout(stopPreview, PREVIEW_MS);
              });
            })
            .catch(function () {})
            .finally(function () { playButton.disabled = false; });
          return;
        }

        const likeButton = eventObject.target.closest('.songlist-like');
        if (likeButton) {
          likeButton.disabled = true;
          fetch('pedir-cancion.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'like_song_id=' + encodeURIComponent(likeButton.dataset.songId)
              + '&csrf_token=' + encodeURIComponent(songList.dataset.csrfToken || '')
          })
            .then(function (response) {
              if (!response.ok) throw new Error('like failed');
              return response.json();
            })
            .then(function (data) {
              likeButton.querySelector('.songlist-like-count').textContent = data.likes;
              likeButton.classList.toggle('is-liked', data.liked);
              likeButton.setAttribute('aria-pressed', data.liked ? 'true' : 'false');
            })
            .catch(function () {})
            .finally(function () { likeButton.disabled = false; });
          return;
        }

        const requestButton = eventObject.target.closest('.songlist-request');
        if (requestButton) {
          const songInput = document.getElementById('song');
          const artistInput = document.getElementById('artist');
          if (songInput) songInput.value = requestButton.dataset.song || '';
          if (artistInput) artistInput.value = requestButton.dataset.artist || '';
          const requesterInput = document.getElementById('requester');
          const form = document.querySelector('.request-form');
          if (form) form.scrollIntoView({ behavior: 'smooth', block: 'start' });
          if (requesterInput && requesterInput.value === '') requesterInput.focus({ preventScroll: true });
        }
      });
    }

  </script>
</body>
</html>
