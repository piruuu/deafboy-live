#!/usr/bin/env python3
"""Isolated Windows Rekordbox diagnostics. Python 3.10+, standard library only."""
import argparse
import ctypes
from ctypes import wintypes as W
import datetime as dt
import getpass
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

STAMP = dt.datetime.now(dt.timezone.utc).strftime("%Y%m%dT%H%M%SZ")
LOGDIR = Path(os.environ.get("LOCALAPPDATA", str(Path.home()))) / "DeafboyResearch" / "logs"
MARK = "DEAFBOY_TEST_ONLY.txt"
EDB = Path("PIONEER") / "rekordbox" / "exportLibrary.db"
LOCK = threading.Lock()
LOG = None


def log(event, **details):
    row = {"utc": dt.datetime.now(dt.timezone.utc).isoformat(), "event": event, **details}
    line = json.dumps(row, ensure_ascii=True)
    with LOCK:
        print(line, flush=True)
        with LOG.open("a", encoding="utf-8") as f:
            f.write(line + "\n")


def digest(path):
    with path.open("rb") as f:
        h = hashlib.sha256()
        for block in iter(lambda: f.read(1024 * 1024), b""):
            h.update(block)
    return h.hexdigest()


def require_windows():
    if os.name != "nt":
        raise RuntimeError("Run on Windows, not Codex Cloud.")


def delay(seconds, event):
    log(event, seconds=seconds)
    time.sleep(seconds)


def observe(stage):
    # This is an operator observation, never evidence of automatic UI detection.
    answers = {"y": "yes", "n": "no", "u": "unknown"}
    value = input(stage + " [y/n/u]: ").strip().lower()
    log("operator_observation", stage=stage, value=answers.get(value, "unknown"))


def marked(root):
    root = Path(root).resolve(strict=True)
    if not (root / MARK).is_file():
        raise RuntimeError("Missing test-only marker: " + MARK)
    return root


def shell_notify(path, event):
    fn = ctypes.WinDLL("shell32").SHChangeNotify
    fn.argtypes = [ctypes.c_long, ctypes.c_uint, ctypes.c_wchar_p, ctypes.c_void_p]
    fn.restype = None
    fn(event, 0x0005 | 0x1000, str(path), None)  # PATHW | FLUSH
    log("shell_notify_sent", code=hex(event), path=str(path))


def watch_directory(folder, ready):
    # Native Windows notifications; the watcher proves OS delivery, NOT Rekordbox subscription.
    k = ctypes.WinDLL("kernel32", use_last_error=True)
    k.CreateFileW.argtypes = [W.LPCWSTR, W.DWORD, W.DWORD, ctypes.c_void_p,
                              W.DWORD, W.DWORD, W.HANDLE]
    k.CreateFileW.restype = W.HANDLE
    k.ReadDirectoryChangesW.argtypes = [W.HANDLE, ctypes.c_void_p, W.DWORD,
                                        W.BOOL, W.DWORD, ctypes.POINTER(W.DWORD),
                                        ctypes.c_void_p, ctypes.c_void_p]
    k.ReadDirectoryChangesW.restype = W.BOOL
    k.CloseHandle.argtypes = [W.HANDLE]
    handle = k.CreateFileW(str(folder), 1, 7, None, 3, 0x02000000, None)
    if handle == ctypes.c_void_p(-1).value:
        log("watch_error", winerror=ctypes.get_last_error())
        ready.set()
        return
    try:
        buf = ctypes.create_string_buffer(16384)
        count = W.DWORD()
        ready.set()
        for _ in range(10):
            ok = k.ReadDirectoryChangesW(handle, buf, len(buf), False, 0x1 | 0x8,
                                         ctypes.byref(count), None, None)
            if not ok:
                log("watch_error", winerror=ctypes.get_last_error())
                return
            raw = buf.raw[:count.value]
            if not raw:
                log("watch_overflow")
                continue
            offset = 0
            while offset + 12 <= len(raw):
                nxt = int.from_bytes(raw[offset:offset+4], "little")
                action = int.from_bytes(raw[offset+4:offset+8], "little")
                size = int.from_bytes(raw[offset+8:offset+12], "little")
                if offset + 12 + size > len(raw):
                    break
                name = raw[offset+12:offset+12+size].decode("utf-16-le", errors="replace")
                log("directory_event", action=action, name=name)
                if nxt == 0:
                    break
                offset += nxt
    finally:
        k.CloseHandle(handle)


def ntfs(a):
    require_windows()
    root = marked(a.lab)
    src = Path(a.track).resolve(strict=True)
    # Only use a disposable audio copy stored within this lab; do not link real music.
    if not src.is_file() or root not in src.parents or src.suffix.lower() not in {
        ".mp3", ".wav", ".aiff", ".aif", ".flac", ".m4a"
    }:
        raise RuntimeError("Track must be an audio file INSIDE the marked lab.")
    folder = root / ("requests-" + uuid.uuid4().hex[:8])
    folder.mkdir()
    target = folder / src.name
    fs = ctypes.create_unicode_buffer(32)
    k = ctypes.WinDLL("kernel32", use_last_error=True)
    k.GetVolumeInformationW.argtypes = [
        W.LPCWSTR, W.LPWSTR, W.DWORD, ctypes.POINTER(W.DWORD),
        ctypes.POINTER(W.DWORD), ctypes.POINTER(W.DWORD), W.LPWSTR, W.DWORD
    ]
    k.GetVolumeInformationW.restype = W.BOOL
    if not k.GetVolumeInformationW(root.anchor, None, 0, None, None, None, fs, len(fs)):
        raise ctypes.WinError(ctypes.get_last_error())
    if fs.value.upper() != "NTFS":
        raise RuntimeError("This POC requires NTFS.")
    original_hash = digest(src)
    log("ntfs_setup", folder=str(folder), method=a.method, sha256=original_hash)
    input("In TEST Rekordbox profile open Explorer at that EMPTY folder. Play a different test track. Press Enter here, then return to Rekordbox within countdown: ")
    ready = threading.Event()
    threading.Thread(target=watch_directory, args=(folder, ready), daemon=True).start()
    if not ready.wait(5):
        raise RuntimeError("Watcher did not initialize.")
    delay(a.delay, "baseline_countdown")
    if a.method == "hardlink":
        os.link(src, target)
    else:
        shutil.copy2(src, target)
    log("file_created", same_bytes=digest(target) == original_hash,
        same_file=os.path.samefile(src, target), path=str(target))
    delay(a.window, "passive_window_before_shell_notify")
    shell_notify(target, 0x2)  # SHCNE_CREATE
    shell_notify(folder, 0x1000)  # SHCNE_UPDATEDIR
    delay(a.window, "passive_window_after_shell_notify")
    observe("Appeared BEFORE shell notification without clicking Rekordbox?")
    observe("Appeared AFTER shell notification without clicking Rekordbox?")
    input("Passive phase ended. Now load ONLY on the unused test deck. Press Enter after inspection: ")
    observe("Track loadable with original test Hot Cues AND BeatGrid?")
    observe("Other deck played continuously with no interruption?")
    log("ntfs_final", source_unchanged=digest(src) == original_hash,
        cleanup="Close test Rekordbox then delete generated requests folder manually.")
    return 0


def sidecars(path):
    return [str(path) + s for s in ("-wal", "-shm", "-journal") if Path(str(path) + s).exists()]


def onelibrary(a):
    require_windows()
    usb = marked(a.usb)
    if usb != Path(usb.anchor):
        raise RuntimeError("USB must be a drive root, not a subdirectory.")
    k = ctypes.WinDLL("kernel32", use_last_error=True)
    k.GetDriveTypeW.argtypes = [W.LPCWSTR]
    k.GetDriveTypeW.restype = W.UINT
    if k.GetDriveTypeW(usb.anchor) != 2:
        raise RuntimeError("Only a dedicated removable USB drive is accepted.")
    target = usb / EDB
    if target.resolve() != target or not target.is_file():
        raise RuntimeError("Expected plain OneLibrary export on test USB.")
    baseline = Path(a.baseline).resolve(strict=True)
    candidate = Path(a.candidate).resolve(strict=True)
    if baseline == candidate or usb in baseline.parents or usb in candidate.parents:
        raise RuntimeError("A/B snapshots must be separate, off the test USB.")
    for p in (baseline, candidate):
        if p.name.lower() != "exportlibrary.db" or not p.is_file():
            raise RuntimeError("Snapshots must be official exportLibrary.db files.")
        if sidecars(p):
            raise RuntimeError("Snapshot has SQLite sidecars; export again offline.")
    before, after = digest(baseline), digest(candidate)
    log("onelibrary_preflight", target=str(target), baseline_hash=before,
        candidate_hash=after, current_hash=digest(target),
        legacy_present=(usb / "PIONEER" / "rekordbox" / "export.pdb").exists(),
        sidecars=sidecars(target))
    if before == after or digest(target) != before or sidecars(target):
        raise RuntimeError("Different A/B snapshots and exact baseline USB without sidecars required.")
    if not a.apply:
        log("preflight_only", result="No writes; use --apply only on sacrificial USB.")
        return 0
    if input("Type TEST-USB to confirm sacrificial USB, all media already present, test profile, no real session: ") != "TEST-USB":
        raise RuntimeError("No confirmation; no changes.")
    backup = LOG.parent / (LOG.stem + "-baseline-exportLibrary.db")
    shutil.copyfile(target, backup)
    if digest(backup) != before:
        raise RuntimeError("Backup mismatch.")
    log("backup_created", path=str(backup))
    staged = target.with_name("deafboy-staged-" + uuid.uuid4().hex + ".tmp")
    try:
        shutil.copyfile(candidate, staged)
        if digest(staged) != after:
            raise RuntimeError("Staged copy mismatch.")
        log("staged", sha256=after)
        input("In test Rekordbox show the USB playlist from A, play another test track. Enter here, then return to Rekordbox before countdown ends: ")
        delay(a.delay, "baseline_countdown")
        if sidecars(target) or digest(target) != before:
            raise RuntimeError("Target changed or has active sidecars. Do not retry while mounted.")
        # Replace only the expendable USB export; never force open handles or edit SQLite.
        # Windows may reject replacement while the app holds the file. That is a valid result.
        os.replace(staged, target)
        log("snapshot_replaced", sha256=digest(target), expected=after)
        delay(a.window, "passive_window")
        observe("Did USB playlist gain the candidate track without refresh/reconnect?")
        observe("Did the other deck keep playing?")
        input("Passive phase ended. If visible, load new track on unused TEST deck only. Enter after inspection: ")
        observe("Candidate track loadable and original test Hot Cues/BeatGrid present?")
        log("final_usb", matches_candidate=digest(target) == after,
            sidecars=sidecars(target), restoration="Close Rekordbox and restore full A snapshot offline; do not restore while mounted.")
    finally:
        if staged.exists():
            staged.unlink()
    return 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def sc_request(opener, token, method, path):
    request = urllib.request.Request("https://api.soundcloud.com" + path,
                                     method=method,
                                     headers={"Authorization": "OAuth " + token,
                                              "Accept": "application/json"})
    try:
        with opener.open(request, timeout=15) as res:
            body = res.read(2_000_000)
            log("soundcloud_http", method=method, status=res.status,
                rate_remaining=res.headers.get("X-RateLimit-Remaining"))
            if not body:
                return {}
            try:
                return json.loads(body)
            except ValueError:
                if method == "GET":
                    raise RuntimeError("Expected JSON response.")
                return {}
    except urllib.error.HTTPError as e:
        log("soundcloud_http", method=method, status=e.code,
            retry_after=e.headers.get("Retry-After"))
        raise RuntimeError("SoundCloud API HTTP " + str(e.code)) from None
    except urllib.error.URLError:
        raise RuntimeError("SoundCloud network error; mutation outcome may be unknown.") from None


def soundcloud(a):
    if not re.fullmatch(r"soundcloud:tracks:\d+", a.urn):
        raise RuntimeError("Provide official track URN soundcloud:tracks:NUMBER.")
    if not sys.stdin.isatty():
        raise RuntimeError("Interactive terminal required for token entry.")
    token = getpass.getpass("Official user OAuth access token (not a password): ").strip()
    if not token:
        raise RuntimeError("No token supplied.")
    opener = urllib.request.build_opener(NoRedirect())
    me = sc_request(opener, token, "GET", "/me")
    if not isinstance(me, dict) or not me.get("urn"):
        raise RuntimeError("Cannot verify resource-owner identity.")
    track = urllib.parse.quote(a.urn, safe="")
    path = "/tracks/" + track
    initial = sc_request(opener, token, "GET", path)
    liked = initial.get("user_favorite") if isinstance(initial, dict) else None
    log("soundcloud_baseline", urn=a.urn, favorite=liked)
    if not a.apply:
        log("preflight_only", result="No account changes.")
        return 0
    if liked is not False:
        raise RuntimeError("Track already liked or favorite state unknown. No mutation.")
    if input("Use same disposable SoundCloud account in TEST Rekordbox. Type TEST-LIKE to authorize one temporary like: ") != "TEST-LIKE":
        raise RuntimeError("Not authorized.")
    input("Open SoundCloud Likes in Rekordbox and keep it visible. Press Enter here, then return to Rekordbox: ")
    delay(a.delay, "baseline_countdown")
    endpoint = "/likes/tracks/" + track
    changed = False
    try:
        sc_request(opener, token, "POST", endpoint)
        changed = True
        started = time.monotonic()
        while True:
            result = sc_request(opener, token, "GET", path)
            favorite = result.get("user_favorite") if isinstance(result, dict) else None
            elapsed = round(time.monotonic() - started, 1)
            log("soundcloud_poll", favorite=favorite, seconds=elapsed)
            if elapsed >= a.window:
                break
            time.sleep(min(10, max(0, a.window - elapsed)))
        observe("New favorite appeared in Rekordbox WITHOUT navigating or refreshing?")
        observe("Audio continued without interruption?")
    finally:
        if changed:
            try:
                sc_request(opener, token, "DELETE", endpoint)
                final = sc_request(opener, token, "GET", path)
                log("soundcloud_cleanup", favorite=final.get("user_favorite"))
            except Exception:
                log("cleanup_required", action="Remove ONLY the test like manually in the official SoundCloud app.")
        else:
            log("mutation_unconfirmed", action="If test like appeared, remove it manually; no automatic deletion.")
    return 0


def main():
    global LOG
    parser = argparse.ArgumentParser(description=__doc__)
    subs = parser.add_subparsers(dest="mode", required=True)
    n = subs.add_parser("ntfs")
    n.add_argument("--lab", required=True)
    n.add_argument("--track", required=True)
    n.add_argument("--method", choices=["hardlink", "copy"], default="hardlink")
    o = subs.add_parser("onelibrary")
    o.add_argument("--usb", required=True)
    o.add_argument("--baseline", required=True)
    o.add_argument("--candidate", required=True)
    o.add_argument("--apply", action="store_true")
    s = subs.add_parser("soundcloud")
    s.add_argument("--urn", required=True)
    s.add_argument("--apply", action="store_true")
    for p in (n, o, s):
        p.add_argument("--delay", type=int, default=15)
        p.add_argument("--window", type=int, default=60)
    a = parser.parse_args()
    if not 5 <= a.delay <= 120 or not 15 <= a.window <= 300:
        parser.error("delay 5-120 seconds; window 15-300 seconds")
    LOGDIR.mkdir(parents=True, exist_ok=True)
    LOG = LOGDIR / (STAMP + "-" + a.mode + "-" + uuid.uuid4().hex[:8] + ".jsonl")
    log("start", mode=a.mode, log_file=str(LOG), python=sys.version.split()[0])
    try:
        return {"ntfs": ntfs, "onelibrary": onelibrary, "soundcloud": soundcloud}[a.mode](a)
    except (Exception, KeyboardInterrupt) as e:
        log("blocked_or_failed", error=type(e).__name__,
            detail=str(e) if a.mode != "soundcloud" or isinstance(e, RuntimeError) else "See HTTP status / check local terminal.")
        return 1


if __name__ == "__main__":
    sys.exit(main())
