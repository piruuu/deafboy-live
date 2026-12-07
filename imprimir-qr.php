<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
deafboyRequireAdmin();

require_once __DIR__ . '/song-events.php';

$event = ['name' => '', 'active' => 0];
$databaseError = false;
try {
    $event = currentSongEvent(songEventDatabase());
} catch (Throwable $error) {
    error_log('No se pudo cargar el QR del evento: ' . $error->getMessage());
    $databaseError = true;
}
$baseUrl = deafboyEnv('DEAFBOY_PUBLIC_URL');
$requestUrl = null;
$qr = null;
if ($baseUrl !== null && filter_var($baseUrl, FILTER_VALIDATE_URL)) {
    $parts = parse_url($baseUrl);
    if (in_array($parts['scheme'] ?? '', ['https', 'http'], true)
        && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
        $requestUrl = rtrim($baseUrl, '/') . '/pedir-cancion.php';
        $process = @proc_open(
            ['qrencode', '-t', 'PNG', '-o', '-', '--', $requestUrl],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (is_resource($process)) {
            $png = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($process) === 0 && is_string($png) && $png !== '') {
                $qr = base64_encode($png);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Imprimir QR — DEAFBOY</title>
  <link rel="stylesheet" href="style.css">
</head>
<body class="request-page qr-print-page">
  <main class="section">
    <div class="container">
      <section class="request-card qr-print-poster">
        <p class="section-label">DEAFBOY · EN DIRECTO</p>
        <h1 class="section-title">Pide tu <span>canción</span></h1>
        <?php if ($databaseError): ?>
        <p class="request-status request-status--error">No se pudo leer el estado del evento.</p>
        <?php elseif ((int)$event['active'] === 1): ?>
        <p class="qr-print-event"><?= htmlspecialchars((string)$event['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php else: ?>
        <p class="qr-print-event">Las solicitudes están desactivadas. Activa el evento antes de repartir el QR.</p>
        <?php endif; ?>
        <?php if ($qr !== null): ?>
        <img class="qr-print-image" src="data:image/png;base64,<?= $qr ?>" alt="Escanea este código QR para pedir una canción">
        <p class="qr-print-caption">Escanea el QR para abrir el formulario de peticiones.</p>
        <p class="qr-print-url"><?= htmlspecialchars($requestUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php else: ?>
        <p>Configura DEAFBOY_PUBLIC_URL y comprueba que qrencode esté instalado.</p>
        <?php endif; ?>
      </section>
      <div class="request-actions qr-print-controls">
        <button type="button" class="btn btn-primary" onclick="window.print()">Imprimir QR</button>
        <a class="btn btn-outline" href="gestionar-evento.php">Volver al evento</a>
      </div>
    </div>
  </main>
</body>
</html>
