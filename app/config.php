<?php
declare(strict_types=1);

const DEAFBOY_HTACCESS_DENY = "# Acceso web denegado: datos privados (Apache 2.4 y compatibilidad 2.2)\n"
    . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
    . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

/**
 * Lee una variable de entorno desde getenv(), Apache SetEnv o fastcgi_param.
 */
function deafboyEnv(string $name): ?string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? null;
    }

    return is_string($value) && $value !== '' ? $value : null;
}

/**
 * Carpeta de datos dinámicos (bases de datos, cachés). Por defecto ./data;
 * en servidores se recomienda DEAFBOY_DATA_DIR fuera de la raíz web.
 */
function deafboyDataDir(): string
{
    static $directory = null;
    if ($directory === null) {
        $directory = rtrim(deafboyEnv('DEAFBOY_DATA_DIR') ?? DEAFBOY_ROOT . DIRECTORY_SEPARATOR . 'data', '/\\');
    }

    return $directory;
}

/**
 * Carpeta de configuración privada (contraseña admin, Telegram). Por defecto, la de datos.
 */
function deafboyConfigDir(): string
{
    $directory = deafboyEnv('DEAFBOY_CONFIG_DIR');

    return $directory !== null ? rtrim($directory, '/\\') : deafboyDataDir();
}

function deafboyDataPath(string $file): string
{
    return deafboyDataDir() . DIRECTORY_SEPARATOR . $file;
}

function deafboyEnsureDataDir(): string
{
    $directory = deafboyDataDir();
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new RuntimeException('No se pudo crear el directorio de datos.');
    }

    $htaccess = $directory . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, DEAFBOY_HTACCESS_DENY, LOCK_EX);
    }

    return $directory;
}

/**
 * Carga {configDir}/{name}-config.php, que debe devolver un array. Si no existe devuelve [].
 */
function deafboyPrivateConfig(string $name): array
{
    static $cache = [];
    if (!preg_match('/^[a-z0-9-]+$/', $name)) {
        throw new InvalidArgumentException('Nombre de configuración no válido.');
    }
    if (!array_key_exists($name, $cache)) {
        $path = deafboyConfigDir() . DIRECTORY_SEPARATOR . $name . '-config.php';
        $settings = is_file($path) ? require $path : [];
        if (!is_array($settings)) {
            throw new RuntimeException('La configuración privada "' . $name . '" no es válida.');
        }
        $cache[$name] = $settings;
    }

    return $cache[$name];
}

/**
 * Secreto propio de cada instalación para seudonimizar IPs y claves de límites.
 * Se genera automáticamente en la carpeta de datos (ignorada por Git) si no se define DEAFBOY_APP_SECRET.
 */
function deafboyAppSecret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }

    $fromEnv = deafboyEnv('DEAFBOY_APP_SECRET');
    if ($fromEnv !== null && strlen($fromEnv) >= 32) {
        return $secret = $fromEnv;
    }

    $path = deafboyEnsureDataDir() . DIRECTORY_SEPARATOR . 'app-secret.php';
    if (!is_file($path)) {
        $handle = @fopen($path, 'x');
        if ($handle !== false) {
            fwrite($handle, "<?php\nreturn '" . bin2hex(random_bytes(32)) . "';\n");
            fclose($handle);
            @chmod($path, 0600);
        }
    }

    $stored = is_file($path) ? require $path : null;
    if (!is_string($stored) || strlen($stored) < 32) {
        throw new RuntimeException('No se pudo leer el secreto de la aplicación.');
    }

    return $secret = $stored;
}

/**
 * Credenciales de Telegram: primero variables de entorno, después {configDir}/telegram-config.php.
 */
function deafboyTelegramSettings(): array
{
    $settings = deafboyPrivateConfig('telegram');

    return [
        'bot_token' => deafboyEnv('DEAFBOY_TELEGRAM_BOT_TOKEN') ?? (string)($settings['bot_token'] ?? ''),
        'chat_id' => deafboyEnv('DEAFBOY_TELEGRAM_CHAT_ID') ?? (string)($settings['chat_id'] ?? ''),
    ];
}

/**
 * Opciones cURL comunes: solo HTTPS y verificación TLS obligatoria.
 */
function deafboyCurlSecureOptions(): array
{
    $options = [
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
    ];
    $caBundle = deafboyEnv('DEAFBOY_CA_BUNDLE');
    if ($caBundle !== null && is_file($caBundle)) {
        $options[CURLOPT_CAINFO] = $caBundle;
    }

    return $options;
}
