# Prueba NTFS v2 — Deafboy Live

## Preparación
1. Descarga esta carpeta completa. Necesitas Python 3.10+ con el lanzador py de Windows. No requiere paquetes.
2. Usa un usuario de Windows separado y una colección Rekordbox de prueba, sin sincronización con tu biblioteca real. Nunca durante un evento.
3. Ejecuta PROBAR_NTFS.bat con doble clic, sin privilegios de administrador.
4. Selecciona un audio autorizado de prueba; el programa crea una copia independiente. Importa esa copia en la colección de prueba, asigna Hot Cues distintivos y ajusta manualmente el BeatGrid para poder distinguirlos de un análisis automático. Prepara otra pista de prueba para reproducir.
5. Sigue las instrucciones para abrir una carpeta vacía distinta por método en Explorer de Rekordbox. Durante la cuenta atrás vuelve a Rekordbox; no cambies de carpeta, refresques, ni toques sus controles durante ambas fases de observación. Puedes grabar la pantalla con un medio externo para identificar los tiempos. El programa registra la creación y el envío de notificaciones, no inspecciona la interfaz de Rekordbox.
6. Tras las fases pasivas, contesta si la pista apareció y si la reproducción continuó. Solo entonces comprueba manualmente la carga, cues y grid en el deck libre. No edites tags de los enlaces.

## Comparación
- hardlink: misma identidad de archivo a nivel NTFS, ruta diferente.
- symlink: referencia a otra ruta; si Windows deniega su creación, registra BLOCKED y no cambia permisos.
- copy: archivo independiente, copia completa publicada mediante renombrado.

Cada método tiene una fase de espera sin notificación explícita y otra con SHChangeNotify. ReadDirectoryChangesW se arma antes de crear el archivo, mediante E/S overlapped. Detectar eventos Win32 no demuestra que Rekordbox los consuma. Una aparición tardía tampoco demuestra causalidad de SHChangeNotify. Si se observa un resultado positivo, repetir en un laboratorio nuevo y con distintas ventanas de espera para controlar esa hipótesis.

## Ejecución avanzada
Desde esta carpeta:
    py -3 ntfs_poc.py --self-test
    py -3 ntfs_poc.py --method hardlink
    py -3 ntfs_poc.py --method symlink
    py -3 ntfs_poc.py --method copy
    py -3 ntfs_poc.py --method all --delay 20 --window 60

La opción --self-test no necesita Rekordbox. La prueba interactiva no accede a master.db, no automatiza la interfaz, no usa red ni instala dependencias. Rekordbox puede escribir sus propios datos normalmente: por eso la colección de prueba es obligatoria.

## Resultados
Registros JSONL en %LOCALAPPDATA%\DeafboyResearch\logs. Pueden contener rutas locales: redactar antes de compartir. Conserva los archivos hasta terminar, cierra Rekordbox antes de retirar el laboratorio. El script no elimina automáticamente el laboratorio ni la pista original.

PASS_OPERATOR_OBSERVED significa que el operador observó aparición sin intervención durante las fases pasivas, carga, cues, grid y audio continuo, y que el hash de la referencia no cambió. No equivale a una certificación ni a una integración con la colección real. FAIL_OBSERVED significa que falló un criterio; BLOCKED, que no se pudo crear el enlace; INCONCLUSIVE, que falta evidencia. Código 0: todos los métodos solicitados pasan; 1: alguno no pasa; 2: error de preparación o interrupción.

## Alcance
Esta versión es independiente de poc.py para no modificar OneLibrary ni SoundCloud. La validación portátil comprueba sintaxis, parser de eventos, operaciones de archivo y lógica de resultados. La prueba Win32, el refresco real y los metadatos de Rekordbox requieren Windows.

Referencias: https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-readdirectorychangesw y https://learn.microsoft.com/en-us/windows/win32/api/shlobj_core/nf-shlobj_core-shchangenotify .
