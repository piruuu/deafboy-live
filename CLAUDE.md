# Project guide

DEAFBOY Live Experience uses PHP, Apache, SQLite and plain JavaScript. Docker Compose is the supported local setup. Public event requests and voting start in `pedir-cancion.php`. Administration starts in `estadisticas.php` and `gestionar-evento.php`. Shared authentication, CSRF, request parsing and rate limiting are under `app/`.

Run `bash tests/smoke.sh` after changing endpoint or deployment behavior. Use demo mode and synthetic fixtures for testing. Keep instance configuration, visitor databases, and credentials outside the repository.
