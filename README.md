# DEAFBOY Live Experience

DEAFBOY Live Experience is a self-hosted web app for DJ sets. Guests can browse the event playlist, vote for tracks, and request a song. Organizers can open and close requests, import playlists, and print a QR poster for the request page. Karaoke supports local audio and an optional Spotify playlist. The interface is currently in Spanish.

## Run the demo

Install Git and Docker with the Compose v2 plugin. Clone the repository and start the demo:

```sh
git clone https://github.com/piruuu/deafboy-live.git
cd deafboy-live
docker compose -f compose.yaml -f compose.demo.yaml up --build -d
docker compose -f compose.yaml -f compose.demo.yaml exec --user www-data web php /opt/deafboy/tools/seed-demo.php
docker compose -f compose.yaml -f compose.demo.yaml exec --user www-data web php /opt/deafboy/tools/set-admin-password.php
```

Open [the song request page](http://localhost:8000/pedir-cancion.php) and try voting or submitting a fictional request. Demo mode discards submitted form fields and sends nothing to Telegram. Use [the admin sign-in](http://localhost:8000/estadisticas.php) with the password you just set (at least 12 bytes), then open [event management](http://localhost:8000/gestionar-evento.php) to edit the playlist or print a QR poster.

The demo binds to loopback. Its default QR code points to localhost and works on the machine running Docker. If port 8000 is in use, prefix the start command with `DEAFBOY_PORT=8082` and use that port in your browser. The demo QR uses the same port automatically. Keep the port override on subsequent start commands if you want to use that port.

Use the same two Compose files to manage the demo. This command stops it and preserves the volume. Repeating the start command with both files restores demo mode and reuses the event, playlist and admin password.

```sh
docker compose -f compose.yaml -f compose.demo.yaml down
```

### Demo screenshots

Song requests and voting with fictional tracks.

![Guest song list showing three fictional tracks and vote controls](docs/screenshots/demo-song-requests.png)

Event management for the same fictional session.

![Admin panel showing the active demo event and playlist editor](docs/screenshots/demo-event-management.png)

## Run a live event

Start the live event with the base Compose file and a separate project name. Run `docker compose -p deafboy-event -f compose.yaml up --build -d` to provision its own volume. Stop the demo first if it uses the same port. Use `-p deafboy-event` for subsequent commands targeting the live project. Set a new admin password, sign in, and open the event from the administration page. The default listener is loopback-only.

| Setting | Purpose |
| --- | --- |
| `DEAFBOY_PUBLIC_URL` | Base URL guests can reach. The QR poster appends `/pedir-cancion.php`. |
| `DEAFBOY_PORT`, `DEAFBOY_BIND` | Host port and bind address. Defaults are 8000 and 127.0.0.1. |
| `DEAFBOY_TRUSTED_PROXIES`, `DEAFBOY_FORCE_HTTPS` | For an HTTPS deployment, enter only the addresses or CIDRs of your own reverse proxies and set `DEAFBOY_FORCE_HTTPS=1` for secure session cookies. |
| `DEAFBOY_YOUTUBE_CHANNEL_ID` | Optional YouTube channel ID for the video feed. |
| `DEAFBOY_SPOTIFY_PLAYLIST_ID` | Optional public Spotify playlist ID for karaoke. Playback depends on Spotify availability. |
| `DEAFBOY_ANALYTICS_ENABLED` | Set to `1` to enable first-party analytics. Update the privacy notice for your deployment before enabling it. |

For Telegram delivery, copy the structure of `data/telegram-config.example.php` into a local file outside the repository. Provide your own bot token and chat ID. Mount the file read-only at `/var/lib/deafboy/telegram-config.php` in a local Compose override and make it readable by the container's `www-data` user (UID 33). Telegram receives the submitted nickname, title, optional artist and optional dedication. Requests require Telegram outside demo mode.

For local karaoke, mount your own audio directory read-only at `/var/www/html/cancioneskaraoke`. Those files are served to browsers that can reach the site. Supply media you have permission to share.

## Checks and contributions

With curl and ripgrep installed, run `bash tests/smoke.sh` from the repository root. Set `DEAFBOY_TEST_PORT` to override the test port. The script starts an isolated Docker Compose project, loads demo data, exercises the public and admin flows, and removes its own containers and volume on exit.

See [Contributing](CONTRIBUTING.md) and [Security](SECURITY.md). Project source is available under the [MIT License](LICENSE).
