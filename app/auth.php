<?php
declare(strict_types=1);

const DEAFBOY_LOGIN_MAX_FAILURES = 5;
const DEAFBOY_LOGIN_WINDOW = 900;
const DEAFBOY_ADMIN_IDLE_TIMEOUT = 7200;

/**
 * Hash de la contraseña de administración: DEAFBOY_ADMIN_PASSWORD_HASH o {configDir}/admin-config.php.
 * Se genera con tools/set-admin-password.php; la contraseña nunca se guarda en claro.
 */
function deafboyAdminPasswordHash(): ?string
{
    $hash = deafboyEnv('DEAFBOY_ADMIN_PASSWORD_HASH');
    if ($hash === null) {
        $settings = deafboyPrivateConfig('admin');
        $hash = isset($settings['password_hash']) && is_string($settings['password_hash'])
            ? $settings['password_hash']
            : null;
    }
    if ($hash === null || empty(password_get_info($hash)['algo'])) {
        return null;
    }

    return $hash;
}

function deafboyIsAdmin(): bool
{
    deafboyStartSession();
    if (empty($_SESSION['ana_ok'])) {
        return false;
    }

    $lastActivity = (int)($_SESSION['admin_last_activity'] ?? 0);
    if ($lastActivity < time() - DEAFBOY_ADMIN_IDLE_TIMEOUT) {
        unset($_SESSION['ana_ok'], $_SESSION['admin_last_activity']);
        return false;
    }
    $_SESSION['admin_last_activity'] = time();

    return true;
}

function deafboyRequireAdmin(): void
{
    if (!deafboyIsAdmin()) {
        header('Location: estadisticas.php', true, 303);
        exit;
    }
}

/**
 * Intenta iniciar sesión. Devuelve null si es correcto o un mensaje de error genérico.
 * Bloquea la IP tras DEAFBOY_LOGIN_MAX_FAILURES fallos en DEAFBOY_LOGIN_WINDOW segundos.
 */
function deafboyAttemptAdminLogin(string $password): ?string
{
    $hash = deafboyAdminPasswordHash();
    if ($hash === null) {
        return 'El panel no está configurado. Genera la contraseña con tools/set-admin-password.php.';
    }

    $subject = deafboyRateLimitSubject(deafboyClientIp());
    try {
        $retryAfter = deafboyRateLimitRetryAfter('admin_login', $subject, DEAFBOY_LOGIN_MAX_FAILURES, DEAFBOY_LOGIN_WINDOW);
    } catch (Throwable $error) {
        error_log('No se pudo comprobar el límite de acceso al panel: ' . $error->getMessage());
        return 'No se puede iniciar sesión ahora mismo. Inténtalo más tarde.';
    }
    if ($retryAfter > 0) {
        return 'Demasiados intentos fallidos. Espera ' . (int)ceil($retryAfter / 60) . ' min y vuelve a intentarlo.';
    }

    if (strlen($password) <= 1024 && password_verify($password, $hash)) {
        try {
            deafboyRateLimitClear('admin_login', $subject);
        } catch (Throwable $error) {
            error_log('No se pudo limpiar el límite de acceso al panel: ' . $error->getMessage());
        }
        session_regenerate_id(true);
        $_SESSION['ana_ok'] = true;
        $_SESSION['admin_last_activity'] = time();
        deafboyRotateCsrfToken();
        return null;
    }

    try {
        deafboyRateLimitHit('admin_login', $subject);
    } catch (Throwable $error) {
        error_log('No se pudo registrar un intento fallido de acceso al panel: ' . $error->getMessage());
    }
    usleep(random_int(250000, 600000));

    return 'Contraseña incorrecta';
}

function deafboyAdminLogout(): void
{
    deafboyDestroySession();
}
