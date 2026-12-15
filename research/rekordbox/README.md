# Deafboy / Rekordbox research (Windows)

Experimental only. No app, production, master.db, authentication bypass, UI automation or automatic deck loading. Derived from ECC pilot 72ea58d. These are diagnostics, not a proven integration. Run on a separate Windows user/test Rekordbox collection, never during a real gig. Use only disposable test audio and test accounts. Python 3.10+; no pip packages needed.

## POC 1 — NTFS

In PowerShell (from repository root):
```powershell
$lab = Join-Path $env:LOCALAPPDATA 'DeafboyResearch\lab'
New-Item -ItemType Directory -Force $lab
New-Item -ItemType File -Force (Join-Path $lab 'DEAFBOY_TEST_ONLY.txt')
# Copy one authorized test MP3 into $lab, named test.mp3.
# Import that copy in a disposable Rekordbox profile and set distinctive cues/grid.
py -3 research/rekordbox/poc.py ntfs --lab "$lab" --track "$lab\test.mp3" --method hardlink
```
Follow the terminal prompts. Open the generated empty folder in Rekordbox Explorer before starting the countdown; keep it visible. Use a different disposable track for continuous playback. Do not interact with Rekordbox during either observation interval. Repeat with --method copy for a control. Native directory notification proves only that Windows saw the change, not that Rekordbox subscribed. Loading the candidate on the unused test deck is a separate manual verification of cues and beatgrid. Never edit tags on a hardlink: it points to the same test file. Delete only the generated request folder once Rekordbox is closed.

## POC 2 — OneLibrary

Use a dedicated empty removable USB with no valuable data. Create a test profile and two disposable tracks with known cues and beatgrids. Export both tracks and create a playlist DEAFBOY TEST containing only A. Close Rekordbox, save a complete offline backup of the USB (snapshot A). Reopen Rekordbox and add the already-exported B to DEAFBOY TEST using official UI, export, close and save a separate complete snapshot B. Verify all files other than exportLibrary.db are identical (if legacy export.pdb also changed, note that this test only isolates the OneLibrary DB, not the legacy library; results can be inconclusive). Restore complete A while Rekordbox is closed. Put DEAFBOY_TEST_ONLY.txt at the USB root. Never use your performance USB. The script does not read or decrypt the database and never writes master.db.

```powershell
py -3 research/rekordbox/poc.py onelibrary --usb E:\ --baseline "C:\RB-Lab\A\PIONEER\rekordbox\exportLibrary.db" --candidate "C:\RB-Lab\B\PIONEER\rekordbox\exportLibrary.db"
```
First run is read-only. Only when the disposable setup is confirmed, repeat with --apply. It backs up the baseline, stages B and attempts one file replacement during the passive test. Windows may deny replacement if Rekordbox holds a handle: stop, do not force or unlock it. If sidecars exist or the baseline has changed, it refuses. Do not try this on a live session. Watch for B in the open list without interaction. If possible, check cues/grid on the unused deck only after the observation phase. Close Rekordbox before restoring complete A offline. If A/B differed in additional files, a negative result does not prove that OneLibrary cannot refresh. If USB is not exposed in Performance mode, stop and record that prerequisite failure.

## POC 3 — SoundCloud

Requires an official registered API application, authorized user OAuth access token (authorization-code flow), a disposable SoundCloud account and the required Rekordbox streaming subscription. No scraping, token extraction, or private APIs. If API access is unavailable, the test is blocked. Use an eligible track not already liked. Obtain its official track URN. The script checks /me and the single-track user_favorite field; it refuses mutation if that field is absent or not false. Enter the token at the hidden terminal prompt, not in command line, logs or chat.

```powershell
py -3 research/rekordbox/poc.py soundcloud --urn "soundcloud:tracks:123456789"
```
Replace the example URN with the real one. Preflight is read-only. Repeat with --apply only for your authorized disposable account. Keep Likes visible in Rekordbox; no refresh or navigation. The script uses documented POST /likes/tracks/{track_urn}, polls single-track favorite status, and attempts DELETE cleanup only after confirmed POST. It logs HTTP statuses and respects errors (including 429; no automatic retry). Check cleanup manually if interrupted or the API outcome was uncertain. A successful API response is not proof of Rekordbox refresh or playable streaming. Verify playability and existing cues separately in the test profile.

## Logs and acceptance

JSONL logs: %LOCALAPPDATA%\DeafboyResearch\logs. May contain local paths, test filenames and track URNs; redact before sharing. No tokens or HTTP response bodies logged. Operator observations are labeled as such. Exit 0 means the procedure finished, not that the hypothesis passed. A result is accepted only if the requested track appears without refresh/restart/reconnect, remains loadable with known cues/grid, and the other deck continues uninterrupted. Unknown or contradictory results are inconclusive. Record version, FLX10 firmware, subscription and visible UI state alongside the log. No production changes. No tests have been executed against Rekordbox here.

## Source investigation

- [Microsoft SHChangeNotify](https://learn.microsoft.com/en-us/windows/win32/api/shlobj_core/nf-shlobj_core-shchangenotify) and [ReadDirectoryChangesW](https://learn.microsoft.com/en-us/windows/win32/api/winbase/nf-winbase-readdirectorychangesw): OS notification APIs, not Rekordbox APIs.
- [cratelib source](https://github.com/lewinfox/cratelib/blob/main/src/cratelib/__init__.py): public read/write interfaces for USB and desktop libraries. Desktop editing is out of scope.
- [onelibrary CLI source](https://github.com/v1vendi/onelibrary/blob/master/python/src/onelibrary/cli.py): cmd_apply edits existing track metadata; not evidence of live playlist refresh. Source uses encrypted export files; we do not extract keys or use its writer.
- [dj-usb-tkit playlist writer](https://github.com/haivala/dj-usb-tkit/blob/46986d633bd1ca4409f56cb9b6cb12473d0387e4/backend/src/edb/write.rs): upserts exported playlist rows, not a desktop live-refresh interface. [Playlist reader](https://github.com/haivala/dj-usb-tkit/blob/46986d633bd1ca4409f56cb9b6cb12473d0387e4/backend/src/bin/list_playlist_from_db.rs).
- [SoundCloud API schema](https://github.com/soundcloud/api/blob/master/openapi/api.yaml): OAuth authorization header, GET /me, GET single track, POST and DELETE likes. [Official API guide](https://developers.soundcloud.com/docs/api/guide).

No third-party source is bundled or installed. No claim of independent subagents or native ECC execution from this chat. The design follows the pilot's isolation, review and verification principles.
