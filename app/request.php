<?php
declare(strict_types=1);

/**
 * Devuelve un parámetro de petición como texto (los arrays se ignoran).
 */
function deafboyInputString(array $source, string $key): string
{
    $value = $source[$key] ?? '';

    return is_string($value) ? $value : '';
}

function deafboyIpInRange(string $ip, string $range): bool
{
    $range = trim($range);
    if ($range === '') {
        return false;
    }
    [$subnet, $bits] = array_pad(explode('/', $range, 2), 2, null);
    $ipBinary = @inet_pton($ip);
    $subnetBinary = @inet_pton((string)$subnet);
    if ($ipBinary === false || $subnetBinary === false || strlen($ipBinary) !== strlen($subnetBinary)) {
        return false;
    }

    $maxBits = strlen($ipBinary) * 8;
    $bits = $bits === null ? $maxBits : (int)$bits;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }

    $bytes = intdiv($bits, 8);
    if (substr($ipBinary, 0, $bytes) !== substr($subnetBinary, 0, $bytes)) {
        return false;
    }
    $remainder = $bits % 8;
    if ($remainder === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $remainder)) & 0xFF;

    return (ord($ipBinary[$bytes]) & $mask) === (ord($subnetBinary[$bytes]) & $mask);
}

/**
 * Proxies de confianza (IPs o CIDR separados por comas) en DEAFBOY_TRUSTED_PROXIES.
 */
function deafboyIsTrustedProxy(string $ip): bool
{
    $ranges = deafboyEnv('DEAFBOY_TRUSTED_PROXIES');
    if ($ranges === null) {
        return false;
    }
    foreach (explode(',', $ranges) as $range) {
        if (deafboyIpInRange($ip, $range)) {
            return true;
        }
    }

    return false;
}

/**
 * IP del cliente. Solo se tienen en cuenta X-Forwarded-For / X-Real-IP si la petición
 * llega desde un proxy de confianza; en caso contrario serían falsificables.
 */
function deafboyClientIp(): string
{
    $remote = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP);
    if ($remote === false) {
        return '0.0.0.0';
    }
    if (!deafboyIsTrustedProxy($remote)) {
        return $remote;
    }

    $forwarded = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($forwarded !== '') {
        foreach (array_reverse(array_map('trim', explode(',', $forwarded))) as $candidate) {
            $ip = filter_var($candidate, FILTER_VALIDATE_IP);
            if ($ip === false) {
                break;
            }
            if (!deafboyIsTrustedProxy($ip)) {
                return $ip;
            }
        }
    }

    $realIp = filter_var((string)($_SERVER['HTTP_X_REAL_IP'] ?? ''), FILTER_VALIDATE_IP);

    return $realIp !== false ? $realIp : $remote;
}

function deafboyIsHttps(): bool
{
    if (deafboyEnv('DEAFBOY_FORCE_HTTPS') === '1') {
        return true;
    }
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off') {
        return true;
    }
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');

    return deafboyIsTrustedProxy($remote)
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * Anonimiza una IP para las estadísticas: IPv4 /24 (último octeto a 0) e IPv6 /48.
 */
function deafboyAnonymizeIp(string $ip): string
{
    $binary = @inet_pton($ip);
    if ($binary === false) {
        return '0.0.0.0';
    }
    $keep = strlen($binary) === 4 ? 3 : 6;
    $anonymous = substr($binary, 0, $keep) . str_repeat("\0", strlen($binary) - $keep);

    return (string)inet_ntop($anonymous);
}

/**
 * Identificador seudónimo de visitante (HMAC con el secreto de la instalación) para contar únicos
 * sin almacenar la IP completa.
 */
function deafboyVisitorHash(string $ip): string
{
    return substr(hash_hmac('sha256', 'visitor|' . $ip, deafboyAppSecret()), 0, 32);
}
