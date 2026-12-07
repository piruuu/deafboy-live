<?php
declare(strict_types=1);

/**
 * Anonimiza las IPs históricas de analytics.db (registros anteriores a la anonimización automática).
 * Mantiene el recuento de visitantes únicos mediante visitor_hash.
 *
 * Uso:
 *   php tools/anonymize-analytics.php          Solo informa de los registros pendientes.
 *   php tools/anonymize-analytics.php --apply  Crea una copia de seguridad y anonimiza.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/geo.php';

$apply = in_array('--apply', $argv, true);
$dbPath = deafboyDataPath('analytics.db');
if (!is_file($dbPath)) {
    fwrite(STDOUT, "No hay base de datos de analíticas.\n");
    exit(0);
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$hasVisits = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='visits'")->fetchColumn();
if (!$hasVisits) {
    fwrite(STDOUT, "La base de datos no contiene visitas.\n");
    exit(0);
}

$pending = [];
foreach ($pdo->query("SELECT id, ip FROM visits WHERE COALESCE(visitor_hash, '') = ''") as $row) {
    $ip = (string)$row['ip'];
    if (filter_var($ip, FILTER_VALIDATE_IP) && deafboyAnonymizeIp($ip) !== $ip) {
        $pending[] = ['id' => (int)$row['id'], 'ip' => $ip];
    }
}
$hasGeoCache = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='geo_cache'")->fetchColumn();
$geoPending = [];
if ($hasGeoCache) {
    foreach ($pdo->query('SELECT ip FROM geo_cache')->fetchAll(PDO::FETCH_COLUMN) as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) && deafboyAnonymizeIp($ip) !== $ip) {
            $geoPending[] = $ip;
        }
    }
}

fwrite(STDOUT, 'Visitas con IP completa: ' . count($pending) . PHP_EOL);
fwrite(STDOUT, 'Entradas de geo_cache con IP completa: ' . count($geoPending) . PHP_EOL);
if (!$apply) {
    fwrite(STDOUT, "Modo informativo. Ejecuta con --apply para anonimizar (se crea copia de seguridad).\n");
    exit(0);
}
if (!$pending && !$geoPending) {
    fwrite(STDOUT, "Nada que anonimizar.\n");
    exit(0);
}

$backup = $dbPath . '.backup-' . date('Ymd-His');
if (!copy($dbPath, $backup)) {
    fwrite(STDERR, "No se pudo crear la copia de seguridad; no se ha modificado nada.\n");
    exit(1);
}
@chmod($backup, 0600);

geoEnsureSchema($pdo);
$pdo->beginTransaction();
try {
    $update = $pdo->prepare('UPDATE visits SET ip = :anon, visitor_hash = :hash WHERE id = :id');
    foreach ($pending as $row) {
        $update->execute([
            ':anon' => deafboyAnonymizeIp($row['ip']),
            ':hash' => deafboyVisitorHash($row['ip']),
            ':id' => $row['id'],
        ]);
    }

    $copyGeo = $pdo->prepare('INSERT OR IGNORE INTO geo_cache (ip, city, region, country, checked_at)
        SELECT :anon, city, region, country, checked_at FROM geo_cache WHERE ip = :ip');
    $deleteGeo = $pdo->prepare('DELETE FROM geo_cache WHERE ip = :ip');
    foreach ($geoPending as $ip) {
        $copyGeo->execute([':anon' => deafboyAnonymizeIp($ip), ':ip' => $ip]);
        $deleteGeo->execute([':ip' => $ip]);
    }
    $pdo->commit();
} catch (Throwable $error) {
    $pdo->rollBack();
    fwrite(STDERR, 'Error; no se ha modificado nada: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
$pdo->exec('VACUUM');

fwrite(STDOUT, 'Anonimización completada. Copia de seguridad: ' . $backup . PHP_EOL);
fwrite(STDOUT, "Cuando compruebes las estadísticas, borra la copia: contiene las IPs completas.\n");
