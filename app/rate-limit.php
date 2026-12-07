<?php
declare(strict_types=1);

/**
 * Limitador de intentos persistente (SQLite en la carpeta de datos). Las IPs se guardan
 * como HMAC, nunca en claro.
 */
function deafboySecurityDb(): PDO
{
    static $database = null;
    if ($database instanceof PDO) {
        return $database;
    }

    $database = new PDO('sqlite:' . deafboyEnsureDataDir() . DIRECTORY_SEPARATOR . 'security.db');
    $database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $database->setAttribute(PDO::ATTR_TIMEOUT, 5);
    $database->exec('CREATE TABLE IF NOT EXISTS rate_limit_hits (
        bucket TEXT NOT NULL,
        subject TEXT NOT NULL,
        hit_at INTEGER NOT NULL
    )');
    $database->exec('CREATE INDEX IF NOT EXISTS idx_rate_limit ON rate_limit_hits(bucket, subject, hit_at)');

    return $database;
}

function deafboyRateLimitSubject(string $value): string
{
    return substr(hash_hmac('sha256', 'rate|' . $value, deafboyAppSecret()), 0, 40);
}

/**
 * Segundos que faltan para permitir otro intento (0 si está permitido).
 */
function deafboyRateLimitRetryAfter(string $bucket, string $subject, int $max, int $window): int
{
    $now = time();
    $statement = deafboySecurityDb()->prepare('SELECT hit_at FROM rate_limit_hits
        WHERE bucket = :bucket AND subject = :subject AND hit_at > :since
        ORDER BY hit_at DESC LIMIT 1 OFFSET :offset');
    $statement->bindValue(':bucket', $bucket);
    $statement->bindValue(':subject', $subject);
    $statement->bindValue(':since', $now - $window, PDO::PARAM_INT);
    $statement->bindValue(':offset', max(0, $max - 1), PDO::PARAM_INT);
    $statement->execute();
    $hitAt = $statement->fetchColumn();

    return $hitAt === false ? 0 : max(1, (int)$hitAt + $window - $now);
}

function deafboyRateLimitHit(string $bucket, string $subject): void
{
    $database = deafboySecurityDb();
    $statement = $database->prepare('INSERT INTO rate_limit_hits (bucket, subject, hit_at) VALUES (:bucket, :subject, :hit_at)');
    $statement->execute([':bucket' => $bucket, ':subject' => $subject, ':hit_at' => time()]);

    if (random_int(1, 50) === 1) {
        $database->prepare('DELETE FROM rate_limit_hits WHERE hit_at < :limit')
            ->execute([':limit' => time() - 2 * 86400]);
    }
}

function deafboyRateLimitClear(string $bucket, string $subject): void
{
    deafboySecurityDb()
        ->prepare('DELETE FROM rate_limit_hits WHERE bucket = :bucket AND subject = :subject')
        ->execute([':bucket' => $bucket, ':subject' => $subject]);
}
