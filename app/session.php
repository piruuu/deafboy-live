<?php
declare(strict_types=1);

const DEAFBOY_SESSION_NAME = 'DEAFBOYSESSID';

/**
 * Inicia la sesión con cookies endurecidas (HttpOnly, SameSite=Lax y Secure en HTTPS).
 */
function deafboyStartSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', '14400');

    session_name(DEAFBOY_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => deafboyIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function deafboyCsrfToken(): string
{
    deafboyStartSession();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function deafboyCsrfValid(string $token): bool
{
    deafboyStartSession();
    $expected = $_SESSION['csrf_token'] ?? null;

    return is_string($expected) && $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

function deafboyCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(deafboyCsrfToken(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
}

function deafboyRotateCsrfToken(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function deafboyDestroySession(): void
{
    deafboyStartSession();
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
    session_destroy();
}
