<?php
// Plantilla. NO pongas aquí la contraseña en claro.
// Genera el archivo real (data/admin-config.php, ignorado por Git) con:
//   php tools/set-admin-password.php
// o define la variable de entorno DEAFBOY_ADMIN_PASSWORD_HASH con el resultado de:
//   php tools/set-admin-password.php --print-hash
return [
    'password_hash' => '',
];
