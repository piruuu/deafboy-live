<?php
// ============================================================
// estadisticas.php — Panel de estadísticas de visitantes DEAFBOY
// La contraseña no está en el código: se guarda como hash en la
// configuración privada (php tools/set-admin-password.php).
// ============================================================
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/geo.php';

deafboyStartSession();

// Logout (enlace con token CSRF para que otra web no pueda forzarlo)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) {
    if (deafboyCsrfValid(deafboyInputString($_POST, 'csrf_token'))) {
        deafboyAdminLogout();
    }
    header('Location: estadisticas.php', true, 303);
    exit;
}

// Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pwd'])) {
    if (!deafboyCsrfValid(deafboyInputString($_POST, 'csrf_token'))) {
        $loginErr = 'La sesión del formulario ha caducado. Inténtalo de nuevo.';
    } else {
        $loginErr = deafboyAttemptAdminLogin(trim(deafboyInputString($_POST, 'pwd')));
        if ($loginErr === null) {
            header('Location: estadisticas.php', true, 303);
            exit;
        }
    }
}

$authed = deafboyIsAdmin();
$stats  = [];
$dbErr  = '';
$period = 'all';

if ($authed) {
    $dbPath = deafboyDataPath('analytics.db');
    $period = in_array(isset($_GET['p']) ? $_GET['p'] : '', ['today', '7d', '30d', 'all'])
        ? $_GET['p']
        : '30d';

    switch ($period) {
        case 'today': $w = "AND date(created_at) = date('now')"; break;
        case '7d':    $w = "AND datetime(created_at) >= datetime('now','-7 days')"; break;
        case 'all':   $w = ''; break;
        default:      $w = "AND datetime(created_at) >= datetime('now','-30 days')";
    }

    if (file_exists($dbPath)) {
        try {
            $pdo = new PDO('sqlite:' . $dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            geoEnsureSchema($pdo);

            $r = function (string $sql) use ($pdo) {
                return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            };
            $rv = function (string $sql) use ($pdo) {
                return $pdo->query($sql)->fetchColumn();
            };

            $stats = [
                'total'     => (int)$rv("SELECT COUNT(*) FROM visits WHERE event='pageview' $w"),
                'unique'    => (int)$rv("SELECT COUNT(DISTINCT COALESCE(NULLIF(visitor_hash,''), ip)) FROM visits WHERE event='pageview' $w"),
                'new_v'     => (int)$rv("SELECT COUNT(*) FROM visits WHERE event='pageview' AND is_new=1 $w"),
                'avg_time'  => (float)($rv("SELECT AVG(time_on) FROM visits WHERE event='leave' AND time_on>0 $w") ?: 0),
                'today_v'   => (int)$rv("SELECT COUNT(*) FROM visits WHERE event='pageview' AND date(created_at)=date('now')"),
                'contact'   => (int)$rv("SELECT COUNT(*) FROM visits WHERE event='contact_submit' $w"),
                'daily'     => $r("SELECT substr(created_at,1,10) d, COUNT(*) c FROM visits WHERE event='pageview' $w GROUP BY d ORDER BY d ASC LIMIT 60"),
                'browsers'  => $r("SELECT browser, COUNT(*) c FROM visits WHERE event='pageview' $w GROUP BY browser ORDER BY c DESC"),
                'devices'   => $r("SELECT device, COUNT(*) c FROM visits WHERE event='pageview' $w GROUP BY device ORDER BY c DESC"),
                'os'        => $r("SELECT os, COUNT(*) c FROM visits WHERE event='pageview' $w GROUP BY os ORDER BY c DESC"),
                'cities'    => $r("SELECT COALESCE(NULLIF(g.city,''),'') city, COALESCE(NULLIF(g.region,''),'') region, COALESCE(NULLIF(g.country,''),'') country, COUNT(*) visits, COUNT(DISTINCT COALESCE(NULLIF(v.visitor_hash,''), v.ip)) visitors FROM visits v LEFT JOIN geo_cache g ON g.ip=v.ip WHERE v.event='pageview' AND v.geo_consent=1 $w GROUP BY g.city,g.region,g.country ORDER BY visitors DESC, visits DESC LIMIT 20"),
                'sections'  => $r("SELECT section, COUNT(*) c FROM visits WHERE event='section' AND section!='' $w GROUP BY section ORDER BY c DESC"),
                'music'     => $r("SELECT section name, COUNT(*) c FROM visits WHERE event='click_music' $w GROUP BY section ORDER BY c DESC LIMIT 10"),
                'social'    => $r("SELECT section name, COUNT(*) c FROM visits WHERE event='click_social' $w GROUP BY section ORDER BY c DESC LIMIT 10"),
                'referrers' => $r("SELECT referrer, COUNT(*) c FROM visits WHERE event='pageview' AND referrer!='' $w GROUP BY referrer ORDER BY c DESC LIMIT 10"),
                'langs'     => $r("SELECT language, COUNT(*) c FROM visits WHERE event='pageview' AND language!='' $w GROUP BY language ORDER BY c DESC LIMIT 10"),
                'screens'   => $r("SELECT screen, COUNT(*) c FROM visits WHERE event='pageview' AND screen!='' $w GROUP BY screen ORDER BY c DESC LIMIT 10"),
                'recent'    => $r("SELECT v.ip, v.browser, v.os, v.device, v.referrer, v.screen, v.language, v.is_new, v.created_at, COALESCE(g.city,'') city, COALESCE(g.country,'') country FROM visits v LEFT JOIN geo_cache g ON g.ip=v.ip AND v.geo_consent=1 WHERE v.event='pageview' ORDER BY v.id DESC LIMIT 100"),
            ];
        } catch (Throwable $e) {
            error_log('Error al cargar las estadísticas: ' . $e->getMessage());
            $dbErr = 'No se pudieron cargar las estadísticas. Revisa el registro de errores del servidor.';
        }
    } else {
        $dbErr = 'Todavía no hay datos. La base de datos se creará cuando alguien visite la web.';
    }
}

function fmtTime(float $s): string {
    $s = (int) round($s);
    if ($s <= 0) return '—';
    return $s < 60 ? "{$s}s" : floor($s / 60) . 'm ' . ($s % 60) . 's';
}

function shortUrl(string $url): string {
    $u = preg_replace('#^https?://(www\.)?#', '', $url);
    return mb_strlen($u) > 48 ? mb_substr($u, 0, 48) . '…' : $u;
}

function toJs(array $rows, string $key): string {
    return json_encode(array_column($rows, $key), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

$periodLabel = ['today' => 'Hoy', '7d' => 'Últimos 7 días', '30d' => 'Últimos 30 días', 'all' => 'Todo el tiempo'];
$pLabel = isset($periodLabel[$period]) ? $periodLabel[$period] : $periodLabel['30d'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Analytics — DEAFBOY</title>
  <?php if ($authed && !empty($stats)): ?>
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js" integrity="sha384-e6nUZLBkQ86NJ6TVVKAeSaK8jWa3NhkYWZFomE39AvDbQWeie9PlQqM3pmYW5d1g" crossorigin="anonymous"></script>
  <?php endif; ?>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg:      #0b0c10;
      --card:    #12151e;
      --border:  #1e2132;
      --purple:  #8b5cf6;
      --cyan:    #22d3ee;
      --green:   #10b981;
      --orange:  #f59e0b;
      --red:     #ef4444;
      --text:    #e2e8f0;
      --muted:   #64748b;
    }
    body { background: var(--bg); color: var(--text); font-family: 'Inter', system-ui, sans-serif; font-size: 14px; min-height: 100vh; }
    a { color: inherit; text-decoration: none; }

    /* ── Login ── */
    .login-wrap { display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 1rem; }
    .login-card { background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 2.5rem 2rem; width: 100%; max-width: 360px; text-align: center; }
    .login-logo { font-size: 2rem; font-weight: 900; letter-spacing: 4px; margin-bottom: 1.6rem; }
    .login-logo em { color: var(--purple); font-style: normal; }
    .login-err  { background: rgba(239,68,68,.15); border: 1px solid var(--red); color: var(--red); padding: .6rem 1rem; border-radius: 8px; margin-bottom: 1rem; font-size: 13px; }
    .login-card input[type=password] { width: 100%; padding: .75rem 1rem; border: 1px solid var(--border); border-radius: 8px; background: var(--bg); color: var(--text); font-size: 14px; outline: none; margin-bottom: .8rem; }
    .login-card input[type=password]:focus { border-color: var(--purple); }
    .login-card button { width: 100%; padding: .75rem; background: var(--purple); color: #fff; border: none; border-radius: 8px; font-size: 14px; font-weight: 600; cursor: pointer; }
    .login-card button:hover { background: #7c3aed; }

    /* ── Layout ── */
    .wrap { max-width: 1400px; margin: 0 auto; padding: 0 1rem 3rem; }

    /* ── Topnav ── */
    .topnav { display: flex; align-items: center; gap: 1rem; padding: 1rem 0; border-bottom: 1px solid var(--border); margin-bottom: 1.5rem; flex-wrap: wrap; }
    .topnav-logo { font-size: 1.2rem; font-weight: 900; letter-spacing: 3px; margin-right: auto; }
    .topnav-logo em { color: var(--purple); font-style: normal; }
    .tabs { display: flex; gap: .25rem; background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 3px; }
    .tabs a { padding: .4rem .9rem; border-radius: 6px; color: var(--muted); font-size: 13px; font-weight: 500; transition: .2s; }
    .tabs a.active, .tabs a:hover { background: var(--purple); color: #fff; }
    .logout-btn { padding: .4rem .9rem; border: 1px solid var(--border); border-radius: 8px; color: var(--muted); font-size: 13px; transition: .2s; }
    .logout-btn:hover { border-color: var(--red); color: var(--red); }

    /* ── Alert ── */
    .alert { background: rgba(139,92,246,.1); border: 1px solid var(--purple); border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; color: var(--muted); }

    /* ── Stat cards ── */
    .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: .75rem; margin-bottom: 1.5rem; }
    .card  { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1.25rem 1rem; display: flex; flex-direction: column; gap: .3rem; }
    .card .lbl { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: var(--muted); }
    .card .val { font-size: 2rem; font-weight: 700; line-height: 1; }
    .card .sub { font-size: 12px; color: var(--muted); }
    .card.cp .val { color: var(--purple); }
    .card.cc .val { color: var(--cyan); }
    .card.cg .val { color: var(--green); }
    .card.co .val { color: var(--orange); }

    /* ── Boxes / grid ── */
    .box { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 1.25rem; margin-bottom: .75rem; }
    .box h3 { font-size: 13px; text-transform: uppercase; letter-spacing: 1px; color: var(--muted); margin-bottom: 1rem; }
    .g2 { display: grid; grid-template-columns: 2fr 1fr; gap: .75rem; margin-bottom: .75rem; }
    .g3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: .75rem; margin-bottom: .75rem; }
    .g2c { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem; margin-bottom: .75rem; }
    @media (max-width: 900px) { .g2, .g3, .g2c { grid-template-columns: 1fr; } }

    /* ── Tables ── */
    .t { width: 100%; border-collapse: collapse; font-size: 13px; }
    .t thead th { color: var(--muted); font-weight: 500; text-align: left; padding: .4rem .5rem; border-bottom: 1px solid var(--border); font-size: 11px; text-transform: uppercase; letter-spacing: .5px; }
    .t tbody td { padding: .45rem .5rem; border-bottom: 1px solid rgba(255,255,255,.04); }
    .t tbody tr:last-child td { border-bottom: none; }
    .t tbody tr:hover td { background: rgba(255,255,255,.03); }
    .num { text-align: right !important; font-weight: 600; color: var(--purple); }
    .empty { color: var(--muted); font-size: 13px; padding: .5rem 0; }
    .scroll-x { overflow-x: auto; }
    .pct-bar { display: inline-block; height: 6px; background: var(--purple); border-radius: 3px; opacity: .6; margin-right: 6px; vertical-align: middle; }
    .badge-new { background: rgba(16,185,129,.15); color: var(--green); border-radius: 4px; padding: 1px 6px; font-size: 11px; }
    canvas { max-height: 240px; }
  </style>
</head>
<body>

<?php if (!$authed): ?>
<!-- ═══════════════ LOGIN ═══════════════ -->
<div class="login-wrap">
  <div class="login-card">
    <div class="login-logo">DEAF<em>BOY</em></div>
    <?php if (isset($loginErr)): ?>
      <div class="login-err"><?= htmlspecialchars($loginErr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
    <?php endif; ?>
    <form method="post" autocomplete="off">
      <?= deafboyCsrfField() ?>
      <input type="password" name="pwd" placeholder="Contraseña" required autofocus>
      <button type="submit">Acceder</button>
    </form>
  </div>
</div>

<?php else: ?>
<!-- ═══════════════ DASHBOARD ═══════════════ -->
<div class="wrap">

  <!-- Topnav -->
  <nav class="topnav">
    <span class="topnav-logo">DEAF<em>BOY</em> Analytics</span>
    <div class="tabs">
      <a href="?p=today" class="<?= $period === 'today' ? 'active' : '' ?>">Hoy</a>
      <a href="?p=7d"    class="<?= $period === '7d'    ? 'active' : '' ?>">7 días</a>
      <a href="?p=30d"   class="<?= $period === '30d'   ? 'active' : '' ?>">30 días</a>
      <a href="?p=all"   class="<?= $period === 'all'   ? 'active' : '' ?>">Todo</a>
      <a href="gestionar-evento.php">Peticiones</a>
    </div>
    <form method="post" action="estadisticas.php">
      <?= deafboyCsrfField() ?>
      <button type="submit" name="logout" value="1" class="logout-btn">Salir</button>
    </form>
  </nav>

  <?php if ($dbErr): ?>
    <div class="alert"><?= $dbErr ?></div>
  <?php elseif (empty($stats)): ?>
    <div class="alert">Cargando datos...</div>
  <?php else: ?>

  <!-- ── Stat cards ── -->
  <?php
    $total   = $stats['total'];
    $newPct  = $total ? round($stats['new_v'] / $total * 100) : 0;
    $retPct  = 100 - $newPct;
  ?>
  <div class="cards">
    <div class="card cp">
      <span class="lbl">Total visitas</span>
      <span class="val"><?= number_format($stats['total']) ?></span>
      <span class="sub"><?= $pLabel ?></span>
    </div>
    <div class="card">
      <span class="lbl">Hoy</span>
      <span class="val"><?= number_format($stats['today_v']) ?></span>
      <span class="sub">visitas</span>
    </div>
    <div class="card cc">
      <span class="lbl">Visitantes únicos</span>
      <span class="val"><?= number_format($stats['unique']) ?></span>
      <span class="sub">por IP</span>
    </div>
    <div class="card cg">
      <span class="lbl">Nuevos visitantes</span>
      <span class="val"><?= number_format($stats['new_v']) ?></span>
      <span class="sub"><?= $newPct ?>% del total</span>
    </div>
    <div class="card co">
      <span class="lbl">Tiempo medio</span>
      <span class="val" style="font-size:1.5rem"><?= fmtTime($stats['avg_time']) ?></span>
      <span class="sub">en página</span>
    </div>
    <div class="card">
      <span class="lbl">Contactos</span>
      <span class="val"><?= number_format($stats['contact']) ?></span>
      <span class="sub">formularios enviados</span>
    </div>
  </div>

  <!-- ── Gráfico visitas diarias + Dispositivos ── -->
  <div class="g2">
    <div class="box">
      <h3>Visitas diarias</h3>
      <canvas id="chartDaily"></canvas>
    </div>
    <div class="box">
      <h3>Dispositivos</h3>
      <canvas id="chartDevices"></canvas>
    </div>
  </div>

  <!-- ── Secciones + Navegadores + SO ── -->
  <div class="g3">
    <div class="box">
      <h3>Secciones más vistas</h3>
      <canvas id="chartSections"></canvas>
    </div>
    <div class="box">
      <h3>Navegadores</h3>
      <canvas id="chartBrowsers"></canvas>
    </div>
    <div class="box">
      <h3>Sistemas operativos</h3>
      <canvas id="chartOS"></canvas>
    </div>
  </div>

  <div class="box">
    <h3>Localidades aproximadas</h3>
    <p class="empty">Solo se incluyen visitas que aceptaron la consulta de ubicación. La estimación por IP puede señalar otra ciudad o no dar una localidad.</p>
    <?php if (!empty($stats['cities'])): ?>
    <div class="scroll-x">
      <table class="t">
        <thead><tr><th>Ciudad</th><th>Región</th><th>País</th><th>Visitantes únicos</th><th>Visitas</th></tr></thead>
        <tbody>
          <?php foreach ($stats['cities'] as $row): ?>
          <tr>
            <td><?= htmlspecialchars($row['city'] !== '' ? $row['city'] : 'Sin localizar') ?></td>
            <td><?= htmlspecialchars($row['region']) ?></td>
            <td><?= htmlspecialchars($row['country']) ?></td>
            <td class="num"><?= number_format((int)$row['visitors']) ?></td>
            <td class="num"><?= number_format((int)$row['visits']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?><p class="empty">Aún no hay visitas con autorización de ubicación.</p><?php endif; ?>
    <p class="empty">Las visitas anteriores a esta autorización no se consultan retroactivamente.</p>
  </div>

  <!-- ── Referrers + Idiomas + Resoluciones ── -->
  <div class="g3">
    <div class="box">
      <h3>Fuentes de tráfico</h3>
      <?php if ($stats['referrers']): $tot = array_sum(array_column($stats['referrers'], 'c')); ?>
      <table class="t">
        <thead><tr><th>Origen</th><th>Visitas</th></tr></thead>
        <tbody>
          <?php foreach ($stats['referrers'] as $row): $pct = $tot ? round($row['c']/$tot*100) : 0; ?>
          <tr>
            <td title="<?= htmlspecialchars($row['referrer']) ?>">
              <span class="pct-bar" style="width:<?= max(4,$pct*0.8) ?>px"></span>
              <?= htmlspecialchars(shortUrl($row['referrer'])) ?>
            </td>
            <td class="num"><?= $row['c'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?><p class="empty">Sin referrers registrados</p><?php endif; ?>
    </div>

    <div class="box">
      <h3>Idiomas</h3>
      <?php if ($stats['langs']): ?>
      <table class="t">
        <thead><tr><th>Idioma</th><th>Visitas</th></tr></thead>
        <tbody>
          <?php foreach ($stats['langs'] as $row): ?>
          <tr>
            <td><?= htmlspecialchars($row['language']) ?></td>
            <td class="num"><?= $row['c'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?><p class="empty">Sin datos</p><?php endif; ?>
    </div>

    <div class="box">
      <h3>Resoluciones de pantalla</h3>
      <?php if ($stats['screens']): ?>
      <table class="t">
        <thead><tr><th>Resolución</th><th>Visitas</th></tr></thead>
        <tbody>
          <?php foreach ($stats['screens'] as $row): ?>
          <tr>
            <td><?= htmlspecialchars($row['screen']) ?></td>
            <td class="num"><?= $row['c'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php else: ?><p class="empty">Sin datos</p><?php endif; ?>
    </div>
  </div>

  <!-- ── Plataformas musicales + Redes sociales ── -->
  <?php if (!empty($stats['music']) || !empty($stats['social'])): ?>
  <div class="g2c">
    <?php if (!empty($stats['music'])): ?>
    <div class="box">
      <h3>Plataformas musicales clickeadas</h3>
      <table class="t">
        <thead><tr><th>Plataforma</th><th>Clics</th></tr></thead>
        <tbody>
          <?php foreach ($stats['music'] as $row): ?>
          <tr>
            <td><?= htmlspecialchars($row['name']) ?></td>
            <td class="num"><?= $row['c'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
    <?php if (!empty($stats['social'])): ?>
    <div class="box">
      <h3>Redes sociales clickeadas</h3>
      <table class="t">
        <thead><tr><th>Red social</th><th>Clics</th></tr></thead>
        <tbody>
          <?php foreach ($stats['social'] as $row): ?>
          <tr>
            <td><?= htmlspecialchars($row['name']) ?></td>
            <td class="num"><?= $row['c'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- ── Últimas visitas ── -->
  <div class="box">
    <h3>Últimas 100 visitas</h3>
    <?php if (!empty($stats['recent'])): ?>
    <div class="scroll-x">
      <table class="t">
        <thead>
          <tr>
            <th>Fecha / Hora</th>
            <th>IP</th>
            <th>Ciudad aproximada</th>
            <th>Dispositivo</th>
            <th>Navegador</th>
            <th>SO</th>
            <th>Resolución</th>
            <th>Idioma</th>
            <th>Nuevo</th>
            <th>Procedencia</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($stats['recent'] as $v): ?>
          <tr>
            <td><?= htmlspecialchars(str_replace('T', ' ', $v['created_at'])) ?></td>
            <td><?= htmlspecialchars($v['ip']) ?></td>
            <td><?= htmlspecialchars($v['city'] ? $v['city'] . ($v['country'] ? ', ' . $v['country'] : '') : '—') ?></td>
            <td><?= htmlspecialchars($v['device']) ?></td>
            <td><?= htmlspecialchars($v['browser']) ?></td>
            <td><?= htmlspecialchars($v['os']) ?></td>
            <td><?= htmlspecialchars($v['screen']) ?></td>
            <td><?= htmlspecialchars($v['language']) ?></td>
            <td><?= $v['is_new'] ? '<span class="badge-new">Nuevo</span>' : '' ?></td>
            <td title="<?= htmlspecialchars($v['referrer']) ?>"><?= htmlspecialchars(shortUrl($v['referrer'])) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php else: ?><p class="empty">Sin visitas registradas todavía.</p><?php endif; ?>
  </div>

  <?php endif; // end $stats check ?>
</div><!-- /wrap -->

<?php if (!empty($stats)): ?>
<script>
const COLORS = ['#8b5cf6','#22d3ee','#10b981','#f59e0b','#ef4444','#3b82f6','#ec4899','#6366f1'];
Chart.defaults.color = '#64748b';

// ── Visitas diarias ──
new Chart(document.getElementById('chartDaily'), {
  type: 'line',
  data: {
    labels: <?= toJs($stats['daily'], 'd') ?>,
    datasets: [{
      label: 'Visitas',
      data: <?= toJs($stats['daily'], 'c') ?>,
      borderColor: '#8b5cf6',
      backgroundColor: 'rgba(139,92,246,0.12)',
      fill: true, tension: 0.4, pointRadius: 3, pointHoverRadius: 5
    }]
  },
  options: {
    responsive: true,
    plugins: { legend: { display: false } },
    scales: {
      x: { ticks: { maxTicksLimit: 10, color: '#64748b' }, grid: { color: '#1e2132' } },
      y: { beginAtZero: true, ticks: { color: '#64748b', precision: 0 }, grid: { color: '#1e2132' } }
    }
  }
});

// ── Dispositivos ──
new Chart(document.getElementById('chartDevices'), {
  type: 'doughnut',
  data: {
    labels: <?= toJs($stats['devices'], 'device') ?>,
    datasets: [{ data: <?= toJs($stats['devices'], 'c') ?>, backgroundColor: COLORS, borderWidth: 2, borderColor: '#12151e' }]
  },
  options: { responsive: true, plugins: { legend: { labels: { color: '#e2e8f0', boxWidth: 12 } } } }
});

// ── Secciones ──
const secNames = { home:'Inicio', about:'Sobre mí', music:'Música', events:'Eventos', contact:'Contacto' };
const secLabels = <?= toJs($stats['sections'], 'section') ?>.map(s => secNames[s] || s);
new Chart(document.getElementById('chartSections'), {
  type: 'bar',
  data: {
    labels: secLabels,
    datasets: [{
      label: 'Vistas',
      data: <?= toJs($stats['sections'], 'c') ?>,
      backgroundColor: 'rgba(139,92,246,0.7)',
      borderRadius: 6
    }]
  },
  options: {
    responsive: true,
    plugins: { legend: { display: false } },
    scales: {
      x: { ticks: { color: '#64748b' }, grid: { display: false } },
      y: { beginAtZero: true, ticks: { color: '#64748b', precision: 0 }, grid: { color: '#1e2132' } }
    }
  }
});

// ── Navegadores ──
new Chart(document.getElementById('chartBrowsers'), {
  type: 'doughnut',
  data: {
    labels: <?= toJs($stats['browsers'], 'browser') ?>,
    datasets: [{ data: <?= toJs($stats['browsers'], 'c') ?>, backgroundColor: COLORS, borderWidth: 2, borderColor: '#12151e' }]
  },
  options: { responsive: true, plugins: { legend: { labels: { color: '#e2e8f0', boxWidth: 12 } } } }
});

// ── Sistemas Operativos ──
new Chart(document.getElementById('chartOS'), {
  type: 'doughnut',
  data: {
    labels: <?= toJs($stats['os'], 'os') ?>,
    datasets: [{ data: <?= toJs($stats['os'], 'c') ?>, backgroundColor: COLORS.slice(2), borderWidth: 2, borderColor: '#12151e' }]
  },
  options: { responsive: true, plugins: { legend: { labels: { color: '#e2e8f0', boxWidth: 12 } } } }
});
</script>
<?php endif; ?>

<?php endif; // end $authed ?>
</body>
</html>
