<?php
declare(strict_types=1);

/**
 * Genera el hash de la contraseña del panel y lo guarda en {configDir}/admin-config.php.
 *
 * Uso:
 *   php tools/set-admin-password.php              Pide la contraseña y guarda el hash.
 *   php tools/set-admin-password.php --print-hash Muestra solo el hash (para DEAFBOY_ADMIN_PASSWORD_HASH).
 *
 * En una terminal la contraseña nunca se muestra (Windows: PowerShell ReadKey; Linux: stty -echo).
 * Si no se puede ocultar, la herramienta se detiene. También acepta la contraseña por STDIN
 * (una línea) para uso no interactivo.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

const MIN_PASSWORD_LENGTH = 12;

$printHash = in_array('--print-hash', $argv, true);
$interactive = function_exists('stream_isatty') && stream_isatty(STDIN);

/**
 * Lee la contraseña en la consola de Windows sin eco: PowerShell captura las teclas con
 * [Console]::ReadKey($true) y devuelve el resultado en Base64 por una tubería (nunca en pantalla).
 */
function readHiddenWindows(): ?string
{
    $script = <<<'PS'
$ErrorActionPreference = 'Stop'
$chars = New-Object System.Text.StringBuilder
while ($true) {
    $key = [Console]::ReadKey($true)
    if ($key.Key -eq [ConsoleKey]::Enter) { break }
    if ($key.Key -eq [ConsoleKey]::Backspace) {
        if ($chars.Length -gt 0) { [void]$chars.Remove($chars.Length - 1, 1) }
        continue
    }
    if ([int]$key.KeyChar -ge 32) { [void]$chars.Append($key.KeyChar) }
}
[Console]::Out.Write([Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($chars.ToString())))
PS;
    $root = getenv('SystemRoot') ?: 'C:\\Windows';
    $executable = $root . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($executable)) {
        return null;
    }

    $encoded = base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
    $process = @proc_open(
        [$executable, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', $encoded],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['file', 'NUL', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        return null;
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !is_string($output)) {
        return null;
    }
    $decoded = base64_decode(trim($output), true);

    return $decoded === false ? null : $decoded;
}

function readHiddenUnix(): ?string
{
    if (trim((string)@shell_exec('command -v stty 2>/dev/null')) === '') {
        return null;
    }
    @shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    @shell_exec('stty echo 2>/dev/null');

    return $line === false ? null : rtrim($line, "\r\n");
}

function readSecretLine(string $prompt, bool $interactive): string
{
    if (!$interactive) {
        $line = fgets(STDIN);
        return rtrim($line === false ? '' : $line, "\r\n");
    }

    fwrite(STDERR, $prompt);
    $secret = DIRECTORY_SEPARATOR === '\\' ? readHiddenWindows() : readHiddenUnix();
    fwrite(STDERR, PHP_EOL);
    if ($secret === null) {
        // Nunca se cae a una lectura con eco: la contraseña no debe verse en pantalla.
        fwrite(STDERR, "No se pudo ocultar la escritura en esta consola. Ejecuta la herramienta desde"
            . " una terminal interactiva (PowerShell, CMD o una sesión SSH/TTY).\n");
        exit(1);
    }

    return $secret;
}

$password = readSecretLine('Nueva contraseña del panel: ', $interactive);
if ($interactive && readSecretLine('Repite la contraseña: ', $interactive) !== $password) {
    fwrite(STDERR, "Las contraseñas no coinciden.\n");
    exit(1);
}
if (strlen($password) < MIN_PASSWORD_LENGTH || strlen($password) > 1024) {
    fwrite(STDERR, 'La contraseña debe tener entre ' . MIN_PASSWORD_LENGTH . " y 1024 caracteres.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
unset($password);

if ($printHash) {
    fwrite(STDOUT, $hash . PHP_EOL);
    exit(0);
}

$directory = deafboyConfigDir();
if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
    fwrite(STDERR, "No se pudo crear el directorio de configuración.\n");
    exit(1);
}
if ($directory === deafboyDataDir()) {
    deafboyEnsureDataDir();
}

$path = $directory . DIRECTORY_SEPARATOR . 'admin-config.php';
$content = "<?php\n// Generado por tools/set-admin-password.php. Privado: no subir a Git.\nreturn "
    . var_export(['password_hash' => $hash], true) . ";\n";
$temporary = $path . '.tmp';
if (file_put_contents($temporary, $content, LOCK_EX) === false || !rename($temporary, $path)) {
    @unlink($temporary);
    fwrite(STDERR, "No se pudo guardar la configuración.\n");
    exit(1);
}
@chmod($path, 0640);

fwrite(STDOUT, 'Contraseña actualizada en ' . $path . PHP_EOL);
