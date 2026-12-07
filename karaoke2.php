<?php
require_once __DIR__ . '/app/bootstrap.php';

$songsDir = __DIR__ . DIRECTORY_SEPARATOR . 'cancioneskaraoke';
$allowedExtensions = ['mp3', 'wav', 'ogg', 'm4a', 'flac'];
$songs = [];

if (is_dir($songsDir)) {
    $items = scandir($songsDir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $fullPath = $songsDir . DIRECTORY_SEPARATOR . $item;
        if (!is_file($fullPath)) {
            continue;
        }

        $extension = strtolower(pathinfo($item, PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions, true)) {
            continue;
        }

        $songs[] = [
            'file' => $item,
            'name' => pathinfo($item, PATHINFO_FILENAME),
            'url' => 'cancioneskaraoke/' . rawurlencode($item),
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>DEAFBOY — KARAOKE2</title>
  <link rel="icon" type="image/svg+xml" href="favicon.svg" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Orbitron:wght@400;700;900&family=Inter:wght@300;400;500&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" />
  <link rel="stylesheet" href="style.css" />
  <style>
    body { background: var(--bg); }

    .karaoke-wrapper {
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      padding: 80px 20px 60px;
    }

    .karaoke-header {
      text-align: center;
      margin-bottom: 52px;
    }
    .karaoke-header h1 {
      font-family: var(--font-title);
      font-size: clamp(1.6rem, 5vw, 4.5rem);
      font-weight: 900;
      letter-spacing: 0.08em;
      color: var(--white);
      text-transform: uppercase;
      line-height: 1;
      white-space: nowrap;
    }
    .karaoke-header h1 span { color: var(--cyan); }
    .karaoke-header p {
      margin-top: 14px;
      color: var(--gray);
      font-size: 0.95rem;
      max-width: 560px;
      margin-inline: auto;
    }

    .game-card,
    .library-card {
      width: 100%;
      max-width: 680px;
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 36px 32px;
      box-shadow: 0 0 50px rgba(0, 229, 255, 0.07);
      margin-bottom: 40px;
    }

    .game-title {
      font-family: var(--font-title);
      font-size: 0.75rem;
      letter-spacing: 0.2em;
      text-transform: uppercase;
      color: var(--cyan);
      margin-bottom: 24px;
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .game-title::after {
      content: '';
      flex: 1;
      height: 1px;
      background: var(--border);
    }

    .player-shell {
      width: 100%;
      margin-bottom: 28px;
      border-radius: 12px;
      border: 1px solid var(--border);
      background: linear-gradient(135deg, rgba(0, 229, 255, 0.12), rgba(255, 255, 255, 0.02));
      padding: 20px;
      opacity: 0.75;
      transition: opacity 0.3s ease, border-color 0.3s ease;
    }
    .player-shell.active {
      opacity: 1;
      border-color: rgba(0, 229, 255, 0.45);
    }

    .player-track {
      font-family: var(--font-title);
      font-size: 1rem;
      color: var(--white);
      margin-bottom: 6px;
      word-break: break-word;
    }
    .player-meta {
      color: var(--gray);
      font-size: 0.85rem;
    }

    .start-visualizer {
      margin-top: 16px;
      display: grid;
      gap: 10px;
    }

    .start-visualizer-head {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
      font-size: 0.72rem;
      letter-spacing: 0.08em;
      text-transform: uppercase;
      color: var(--gray);
    }

    .start-badge {
      font-family: var(--font-title);
      color: var(--cyan);
      font-size: 0.8rem;
      letter-spacing: 0.12em;
    }

    .timeline {
      position: relative;
      height: 10px;
      border-radius: 999px;
      overflow: hidden;
      background: rgba(255, 255, 255, 0.08);
      border: 1px solid rgba(255, 255, 255, 0.08);
    }

    .timeline-start,
    .timeline-clip {
      position: absolute;
      top: 0;
      height: 100%;
      border-radius: 999px;
      transition: left 0.25s ease, width 0.25s ease;
    }

    .timeline-start {
      width: 3px;
      background: var(--white);
      box-shadow: 0 0 0 4px rgba(255, 255, 255, 0.12);
      transform: translateX(-50%);
      z-index: 2;
    }

    .timeline-clip {
      background: linear-gradient(90deg, rgba(0, 229, 255, 0.2), rgba(0, 229, 255, 0.7));
      z-index: 1;
    }

    .timeline-scale {
      display: flex;
      justify-content: space-between;
      font-size: 0.75rem;
      color: var(--gray);
    }

    .countdown-ring {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 6px;
      margin-bottom: 28px;
    }
    .ring-svg { transform: rotate(-90deg); }
    .ring-bg  { fill: none; stroke: rgba(255,255,255,0.07); stroke-width: 5; }
    .ring-progress {
      fill: none;
      stroke: var(--cyan);
      stroke-width: 5;
      stroke-linecap: round;
      stroke-dasharray: 213.6;
      stroke-dashoffset: 213.6;
      transition: stroke-dashoffset 0.4s linear, stroke 0.3s;
    }
    .ring-progress.ending { stroke: #ff4d6d; }
    .ring-container {
      position: relative;
      width: 80px;
      height: 80px;
    }
    .ring-number {
      font-family: var(--font-title);
      font-size: 1.8rem;
      font-weight: 900;
      color: var(--white);
      position: absolute;
      top: 50%;
      left: 50%;
      transform: translate(-50%, -50%);
    }
    .countdown-label {
      font-size: 0.72rem;
      letter-spacing: 0.12em;
      color: var(--gray);
      text-transform: uppercase;
    }

    .duration-selector,
    .game-controls {
      display: flex;
      gap: 12px;
      flex-wrap: wrap;
      justify-content: center;
    }
    .duration-selector { margin-bottom: 24px; }

    .btn-dur,
    .btn-outline,
    .btn-play {
      font-family: var(--font-title);
      font-size: 0.75rem;
      letter-spacing: 0.15em;
      text-transform: uppercase;
      padding: 13px 26px;
      border-radius: var(--radius);
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      transition: var(--transition);
    }

    .btn-dur {
      background: transparent;
      color: var(--gray);
      border: 1px solid rgba(255,255,255,0.1);
      padding: 8px 20px;
    }
    .btn-dur:hover { color: var(--cyan); border-color: var(--border); }
    .btn-dur.active {
      background: var(--cyan-glow);
      color: var(--cyan);
      border-color: var(--cyan);
    }

    .btn-play {
      background: var(--cyan);
      color: var(--bg);
      border: none;
      font-weight: 700;
    }
    .btn-play:hover { background: var(--cyan-dim); }
    .btn-play:disabled,
    .btn-outline:disabled {
      opacity: 0.4;
      cursor: not-allowed;
    }

    .btn-outline {
      background: transparent;
      color: var(--cyan);
      border: 1px solid var(--border);
    }
    .btn-outline:hover { background: var(--cyan-glow); border-color: var(--cyan); }

    .status-msg {
      text-align: center;
      margin-top: 20px;
      font-size: 0.85rem;
      color: var(--gray);
      min-height: 22px;
      transition: color 0.3s;
    }
    .status-msg.ok { color: var(--cyan); }
    .status-msg.error { color: #ff4d6d; }

    .library-list {
      display: grid;
      gap: 10px;
      max-height: 320px;
      overflow: auto;
      padding-right: 6px;
    }
    .library-item {
      border: 1px solid rgba(255,255,255,0.07);
      border-radius: 12px;
      padding: 12px 14px;
      color: var(--gray);
      background: rgba(255,255,255,0.02);
    }
    .library-item strong {
      display: block;
      color: var(--white);
      font-size: 0.92rem;
      margin-bottom: 4px;
    }

    .karaoke-back {
      margin-top: 8px;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-family: var(--font-title);
      font-size: 0.7rem;
      letter-spacing: 0.15em;
      text-transform: uppercase;
      color: var(--gray);
      border: 1px solid rgba(255,255,255,0.08);
      padding: 10px 24px;
      border-radius: var(--radius);
      transition: var(--transition);
    }
    .karaoke-back:hover { color: var(--cyan); border-color: var(--border); }

    audio {
      width: 100%;
      margin-top: 14px;
      filter: hue-rotate(145deg) saturate(0.9);
    }
  </style>
</head>
<body>

  <div class="karaoke-wrapper">
    <div class="karaoke-header">
      <h1><span>!!!!</span>Adivina la canción<span>!!!!</span></h1>
    </div>

    <div class="game-card">
      <div class="game-title"><i class="fa-solid fa-compact-disc"></i> Adivina la canción</div>

      <div class="player-shell" id="playerShell">
        <div class="player-track" id="trackName">Sin canción cargada</div>
        <div class="player-meta" id="trackMeta">Añade archivos dentro de cancioneskaraoke para empezar</div>
        <div class="start-visualizer" id="startVisualizer">
          <div class="start-visualizer-head">
            <span>Punto de inicio</span>
            <span class="start-badge" id="startBadge">--:--</span>
          </div>
          <div class="timeline" aria-hidden="true">
            <div class="timeline-clip" id="timelineClip"></div>
            <div class="timeline-start" id="timelineStart"></div>
          </div>
          <div class="timeline-scale">
            <span id="timelineMin">0:00</span>
            <span id="timelineMax">--:--</span>
          </div>
        </div>
        <audio id="audioPlayer" preload="metadata"></audio>
      </div>

      <div class="countdown-ring">
        <div class="ring-container">
          <svg class="ring-svg" width="80" height="80" viewBox="0 0 80 80">
            <circle class="ring-bg" cx="40" cy="40" r="34"/>
            <circle class="ring-progress" id="ringProgress" cx="40" cy="40" r="34"/>
          </svg>
          <span class="ring-number" id="ringNumber">10</span>
        </div>
        <span class="countdown-label">segundos</span>
      </div>

      <div class="duration-selector">
        <button class="btn-dur" id="dur1" onclick="setDuration(1)">1 seg</button>
        <button class="btn-dur" id="dur2" onclick="setDuration(2)">2 seg</button>
        <button class="btn-dur" id="dur3" onclick="setDuration(3)">3 seg</button>
        <button class="btn-dur" id="dur5" onclick="setDuration(5)">5 seg</button>
        <button class="btn-dur active" id="dur10" onclick="setDuration(10)">10 seg</button>
      </div>

      <div class="game-controls">
        <button class="btn-play" id="btnPlay" onclick="replayChallenge()">
          <i class="fa-solid fa-rotate-right"></i> Volver a reproducir
        </button>
        <button class="btn-outline" id="btnNewPoint" onclick="playFromAnotherPoint()">
          <i class="fa-solid fa-shuffle"></i> Empezar desde otro punto
        </button>
        <button class="btn-outline" id="btnSkip" onclick="skipSong()">
          <i class="fa-solid fa-forward-step"></i> Siguiente canción
        </button>
      </div>
      <p class="status-msg" id="statusMsg">Pulsa un botón cuando tengas canciones en la carpeta</p>
    </div>

    <div class="library-card">
      <div class="game-title"><i class="fa-solid fa-folder-music"></i> Canciones detectadas</div>
      <div class="library-list" id="libraryList">
<?php if (count($songs) > 0): ?>
<?php foreach ($songs as $song): ?>
        <div class="library-item">
          <strong><?php echo htmlspecialchars($song['name'], ENT_QUOTES, 'UTF-8'); ?></strong>
          <?php echo htmlspecialchars($song['file'], ENT_QUOTES, 'UTF-8'); ?>
        </div>
<?php endforeach; ?>
<?php else: ?>
        <div class="library-item">
          <strong>No hay canciones todavía</strong>
          Crea la carpeta cancioneskaraoke y mete archivos .mp3, .wav, .ogg, .m4a o .flac.
        </div>
<?php endif; ?>
      </div>
    </div>

    <a href="index.html" class="karaoke-back">
      <i class="fa-solid fa-arrow-left"></i> Volver al inicio
    </a>
  </div>

  <script>
    const SONGS = <?php echo json_encode($songs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    let CLIP_SECONDS = 10;
    const CIRCUMFERENCE = 2 * Math.PI * 34;

    let currentSong = null;
    let currentStart = 0;
    let lastSongFile = null;
    let phase = 'idle';
    let stopTimeout = null;
    let countdownInterval = null;

    const ringProgress = document.getElementById('ringProgress');
    const ringNumber = document.getElementById('ringNumber');
    const btnPlay = document.getElementById('btnPlay');
    const btnNewPoint = document.getElementById('btnNewPoint');
    const btnSkip = document.getElementById('btnSkip');
    const statusMsg = document.getElementById('statusMsg');
    const audioPlayer = document.getElementById('audioPlayer');
    const playerShell = document.getElementById('playerShell');
    const trackName = document.getElementById('trackName');
    const trackMeta = document.getElementById('trackMeta');
    const startBadge = document.getElementById('startBadge');
    const timelineStart = document.getElementById('timelineStart');
    const timelineClip = document.getElementById('timelineClip');
    const timelineMax = document.getElementById('timelineMax');

    ringProgress.style.strokeDasharray = CIRCUMFERENCE;
    ringProgress.style.strokeDashoffset = CIRCUMFERENCE;
    ringNumber.textContent = CLIP_SECONDS;

    function formatTime(totalSeconds) {
      const safeSeconds = Math.max(0, Math.floor(totalSeconds || 0));
      const minutes = Math.floor(safeSeconds / 60);
      const seconds = safeSeconds % 60;
      return minutes + ':' + String(seconds).padStart(2, '0');
    }

    function setControlsDisabled(isDisabled) {
      btnPlay.disabled = isDisabled;
      btnNewPoint.disabled = isDisabled;
      btnSkip.disabled = isDisabled;
    }

    if (SONGS.length === 0) {
      setControlsDisabled(true);
      setStatus('No hay canciones en cancioneskaraoke.', 'error');
    }

    function setDuration(secs) {
      if (phase === 'loading' || phase === 'playing') return;
      CLIP_SECONDS = secs;
      [1, 2, 3, 5, 10].forEach(s => {
        document.getElementById('dur' + s).classList.toggle('active', s === secs);
      });
      resetRing();
      updateStartVisualization(currentStart, audioPlayer.duration || 0);
    }

    function setStatus(msg, type) {
      statusMsg.textContent = msg;
      statusMsg.className = 'status-msg' + (type ? ' ' + type : '');
    }

    function resetRing() {
      ringNumber.textContent = CLIP_SECONDS;
      ringProgress.style.strokeDashoffset = CIRCUMFERENCE;
      ringProgress.classList.remove('ending');
    }

    function setRing(remaining, isEnding) {
      const fraction = remaining / CLIP_SECONDS;
      ringProgress.style.strokeDashoffset = CIRCUMFERENCE * (1 - fraction);
      if (isEnding) {
        ringProgress.classList.add('ending');
      } else {
        ringProgress.classList.remove('ending');
      }
    }

    function clearAll() {
      if (stopTimeout) {
        clearTimeout(stopTimeout);
        stopTimeout = null;
      }
      if (countdownInterval) {
        clearInterval(countdownInterval);
        countdownInterval = null;
      }
      resetRing();
    }

    function updateStartVisualization(start, duration) {
      const safeDuration = Number.isFinite(duration) && duration > 0 ? duration : 0;
      const safeStart = Math.max(0, Math.floor(start || 0));
      const startPercent = safeDuration > 0 ? (safeStart / safeDuration) * 100 : 0;
      const clipPercent = safeDuration > 0 ? (Math.min(CLIP_SECONDS, Math.max(0, safeDuration - safeStart)) / safeDuration) * 100 : 0;

      startBadge.textContent = formatTime(safeStart);
      timelineMax.textContent = safeDuration > 0 ? formatTime(safeDuration) : '--:--';
      timelineStart.style.left = startPercent + '%';
      timelineClip.style.left = startPercent + '%';
      timelineClip.style.width = clipPercent + '%';
    }

    function startCountdown() {
      let remaining = CLIP_SECONDS;
      ringNumber.textContent = remaining;
      setRing(remaining, false);

      countdownInterval = setInterval(() => {
        remaining = Math.max(0, remaining - 1);
        ringNumber.textContent = remaining;
        setRing(remaining, remaining <= 5);
        if (remaining === 0) {
          clearInterval(countdownInterval);
          countdownInterval = null;
        }
      }, 1000);
    }

    function getRandomSong() {
      const pool = SONGS.filter(song => song.file !== lastSongFile);
      const source = pool.length > 0 ? pool : SONGS;
      const song = source[Math.floor(Math.random() * source.length)];
      lastSongFile = song.file;
      return song;
    }

    function chooseRandomStart() {
      const duration = Number.isFinite(audioPlayer.duration) ? audioPlayer.duration : 0;
      if (duration <= CLIP_SECONDS + 2) {
        return 0;
      }
      const maxStart = Math.max(0, Math.floor(duration - CLIP_SECONDS - 1));
      return Math.floor(Math.random() * (maxStart + 1));
    }

    function updateTrackInfo(song, start) {
      trackName.textContent = song ? song.name : 'Sin canción cargada';
      trackMeta.textContent = song
        ? 'Fragmento desde ' + start + 's · ' + song.file
        : 'Añade archivos dentro de cancioneskaraoke para empezar';
      updateStartVisualization(start, audioPlayer.duration || 0);
    }

    function beginPlayback() {
      if (!currentSong) return;
      phase = 'playing';
      playerShell.classList.add('active');
      audioPlayer.currentTime = currentStart;
      audioPlayer.play().catch(() => {
        setStatus('No se pudo reproducir el audio.', 'error');
        phase = 'idle';
        setControlsDisabled(false);
      });
      startCountdown();
      setStatus('Escuchando… ¿reconoces la canción?', 'ok');
      stopTimeout = setTimeout(finishClip, CLIP_SECONDS * 1000);
    }

    function loadSong(song, preserveStart = false) {
      clearAll();
      phase = 'loading';
      setControlsDisabled(true);
      currentSong = song;
      audioPlayer.src = song.url;
      audioPlayer.load();
      playerShell.classList.remove('active');

      audioPlayer.onloadedmetadata = () => {
        currentStart = preserveStart ? currentStart : chooseRandomStart();
        updateTrackInfo(song, currentStart);
        beginPlayback();
      };

      audioPlayer.onerror = () => {
        phase = 'idle';
        setControlsDisabled(false);
        setStatus('No se pudo cargar ' + song.file + '.', 'error');
      };
    }

    function replayChallenge() {
      if (SONGS.length === 0) return;
      if (phase === 'loading' || phase === 'playing') return;

      if (currentSong) {
        setStatus('Volviendo a reproducir…', '');
        loadSong(currentSong, true);
      } else {
        setStatus('Cargando canción aleatoria…', '');
        loadSong(getRandomSong());
      }
    }

    function skipSong() {
      if (SONGS.length === 0) return;
      if (phase === 'loading') return;
      setStatus('Cargando otra canción…', '');
      loadSong(getRandomSong());
    }

    function playFromAnotherPoint() {
      if (SONGS.length === 0) return;
      if (phase === 'loading' || phase === 'playing') return;

      if (currentSong) {
        setStatus('Buscando otro punto aleatorio…', '');
        loadSong(currentSong, false);
      } else {
        setStatus('Cargando canción aleatoria…', '');
        loadSong(getRandomSong(), false);
      }
    }

    function finishClip() {
      if (phase !== 'playing') return;
      phase = 'done';
      audioPlayer.pause();
      clearAll();
      setRing(0, false);
      ringNumber.textContent = '✓';
      playerShell.classList.remove('active');
      setControlsDisabled(false);
      setStatus('¡Se acabó el tiempo! ¿La has adivinado?', 'ok');
    }
  </script>
</body>
</html>