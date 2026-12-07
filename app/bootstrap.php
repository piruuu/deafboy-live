<?php
declare(strict_types=1);

// Punto de entrada común: configuración privada, sesiones, CSRF, autenticación y límites.
if (defined('DEAFBOY_BOOTSTRAPPED')) {
    return;
}
define('DEAFBOY_BOOTSTRAPPED', true);
define('DEAFBOY_ROOT', dirname(__DIR__));

// Nunca mostrar errores al visitante; se registran en el log de PHP. DEAFBOY_DEBUG=1 solo en local.
if (PHP_SAPI !== 'cli' && getenv('DEAFBOY_DEBUG') !== '1') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}
ini_set('log_errors', '1');
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header_remove('X-Powered-By');
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/request.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/rate-limit.php';
require_once __DIR__ . '/auth.php';
