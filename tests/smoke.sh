#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
project="deafboy-smoke-$$"
scratch="$(mktemp -d)"
export DEAFBOY_PORT="${DEAFBOY_TEST_PORT:-18090}"
export DEAFBOY_BIND=127.0.0.1
export DEAFBOY_FORCE_HTTPS=0
export DEAFBOY_TRUSTED_PROXIES=
export DEAFBOY_YOUTUBE_CHANNEL_ID=
export DEAFBOY_SPOTIFY_PLAYLIST_ID=
export DEAFBOY_PUBLIC_URL=

compose() { docker compose -p "$project" -f compose.yaml -f compose.demo.yaml "$@"; }
cleanup() {
  result=$?
  if (( result != 0 )); then compose logs --tail=30 >&2; fi
  compose down -v --rmi local >/dev/null 2>&1 || true
  rm -r "$scratch"
}
trap cleanup EXIT

request() {
  curl --noproxy '*' --silent --show-error --max-time 10 "$@"
}
status() {
  request -o "$scratch/body" -D "$scratch/headers" -w '%{http_code}' "$@"
}
assert_status() {
  local expected="$1"
  shift
  local actual
  actual="$(status "$@")"
  if [[ "$actual" != "$expected" ]]; then
    printf 'Expected HTTP %s, got %s for %s\n' "$expected" "$actual" "${*: -1}" >&2
    exit 1
  fi
}
csrf() {
  sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$scratch/body" | sed -n '1p'
}
base="http://localhost:$DEAFBOY_PORT"
guest="$scratch/guest"
admin="$scratch/admin"
touch "$guest" "$admin"

compose up --build -d
for attempt in {1..30}; do
  if request "$base/estado-evento.php" >/dev/null 2>&1; then break; fi
  sleep 1
done
compose exec -T web find /var/www/html /opt/deafboy/tools -name '*.php' -exec php -l '{}' ';' >"$scratch/lint"
if rg -qv '^No syntax errors detected in ' "$scratch/lint"; then cat "$scratch/lint"; exit 1; fi
assert_status 200 "$base/"; rg -q 'DEAFBOY' "$scratch/body"
assert_status 200 "$base/estado-evento.php"; rg -q '"active":false' "$scratch/body"
compose exec -T --user www-data web php /opt/deafboy/tools/seed-demo.php
compose exec -T --user www-data web php /opt/deafboy/tools/seed-demo.php
assert_status 200 "$base/estado-evento.php"; rg -q '"active":true.*DEAFBOY Demo Session' "$scratch/body"
assert_status 200 -c "$guest" "$base/pedir-cancion.php"
rg -q 'Midnight Signals' "$scratch/body"
rg -q 'Modo demostración' "$scratch/body"
if rg -q '<button[^>]+class="songlist-preview"' "$scratch/body"; then
  printf '%s\n' 'Audio preview controls should be hidden in demo mode.' >&2
  exit 1
fi
rg -qi '^Set-Cookie: .*HttpOnly.*SameSite=Lax' "$scratch/headers"
rg -qi '^X-Content-Type-Options: nosniff' "$scratch/headers"
token="$(csrf)"
[[ -n "$token" ]]
assert_status 403 -b "$guest" -d 'like_song_id=1' "$base/pedir-cancion.php"
assert_status 200 -b "$guest" -d "like_song_id=1&csrf_token=$token" "$base/pedir-cancion.php"
rg -q '"likes":1,"liked":true' "$scratch/body"
assert_status 200 -b "$guest" -d "like_song_id=1&csrf_token=$token" "$base/pedir-cancion.php"
rg -q '"likes":0,"liked":false' "$scratch/body"
assert_status 200 "$base/pedir-cancion.php?preview_song_id=1"
rg -q '"preview":null' "$scratch/body"
assert_status 303 -b "$guest" -d "requester=Demo+Guest&song=Neon+Echoes&csrf_token=$token" "$base/pedir-cancion.php"
assert_status 200 -b "$guest" "$base/pedir-cancion.php"
rg -q 'Petición de demostración recibida' "$scratch/body"
for route in karaoke.html karaoke/ karaoke2.php youtube.php karaoke-tracks.php; do
  assert_status 200 "$base/$route"
done
assert_status 204 -d '{}' "$base/registro.php"
for path in .git/config .env data/analytics.db tools/set-admin-password.php app/bootstrap.php; do
  code="$(status "$base/$path")"
  [[ "$code" == 403 || "$code" == 404 ]]
done
for route in gestionar-evento.php imprimir-qr.php; do
  assert_status 303 "$base/$route"
done
password="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
printf '%s\n' "$password" | compose exec -T --user www-data web php /opt/deafboy/tools/set-admin-password.php
assert_status 200 -c "$admin" "$base/estadisticas.php"
session_before="$(awk '/DEAFBOY/{print $NF}' "$admin")"
assert_status 303 -b "$admin" -c "$admin" --data-urlencode "pwd=$password" \
  --data-urlencode "csrf_token=$(csrf)" "$base/estadisticas.php"
session_after="$(awk '/DEAFBOY/{print $NF}' "$admin")"
[[ -n "$session_before" && -n "$session_after" && "$session_before" != "$session_after" ]]
assert_status 200 -b "$admin" "$base/imprimir-qr.php"
rg -q 'data:image/png;base64,iVBORw0KGgo' "$scratch/body"
rg -qF "$base/pedir-cancion.php" "$scratch/body"
assert_status 200 -b "$admin" "$base/gestionar-evento.php"
token="$(csrf)"
assert_status 303 -b "$admin" -d 'action=finish' "$base/gestionar-evento.php"
assert_status 200 "$base/estado-evento.php"; rg -q '"active":true' "$scratch/body"
assert_status 303 -b "$admin" -F "csrf_token=$token" -F 'action=save_songs' \
  -F 'song_list=Fixture Artist - Fixture Track' "$base/gestionar-evento.php"
assert_status 200 "$base/pedir-cancion.php"; rg -q 'Fixture Track' "$scratch/body"
assert_status 303 -b "$admin" -d "action=finish&csrf_token=$token" "$base/gestionar-evento.php"
assert_status 200 "$base/estado-evento.php"; rg -q '"active":false' "$scratch/body"
assert_status 409 "$base/pedir-cancion.php?preview_song_id=1"
printf '%s\n' 'Functional and security smoke tests passed.'
