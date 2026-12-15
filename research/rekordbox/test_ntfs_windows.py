"""Real Win32 tests; no Rekordbox, no network, synthetic files only."""
import ctypes as C
from ctypes import wintypes as W
import hashlib
import json
import os
from pathlib import Path
import struct
import tempfile
import time
import unittest
from unittest.mock import patch
import ntfs_poc as p

OUT = Path(os.environ.get("NTFS_RESULTS", "ntfs-results")).resolve()
OUT.mkdir(parents=True, exist_ok=True)
log = p.jsonl_logger(OUT / "diagnostics.jsonl")


class WindowsTests(unittest.TestCase):
    def setUp(self):
        self.assertEqual(os.name, "nt")
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name).resolve()
        self.assertEqual(p.volume(self.root).upper(), "NTFS")
        self.source = self.root / "source.mp3"
        self.data = b"synthetic audio fixture" * 100
        self.source.write_bytes(self.data)
        self.folder = self.root / "requests"
        self.folder.mkdir()

    def check_method(self, method):
        target = self.folder / "track.mp3"
        try:
            p.create(method, self.source, target)
        except OSError as e:
            if method == "symlink" and getattr(e, "winerror", None) in (5, 1314):
                log("permission_blocked", method=method, winerror=e.winerror)
                self.skipTest("BLOCKED: symlink privilege denied by Windows")
            raise
        expected = hashlib.sha256(self.data).hexdigest()
        self.assertEqual(p.digest(target), expected)
        self.assertEqual(p.digest(self.source), expected)
        self.assertEqual(os.path.samefile(self.source, target), method != "copy")
        self.assertEqual(target.is_symlink(), method == "symlink")
        log("method_verified", method=method, sha256=expected)
        target.unlink()
        self.assertEqual(self.source.read_bytes(), self.data)

    def test_hardlink(self):
        self.check_method("hardlink")

    def test_symlink(self):
        self.check_method("symlink")

    def test_copy(self):
        self.check_method("copy")

    def test_existing_destination(self):
        for method in p.METHODS:
            with self.subTest(method=method):
                target = self.folder / "occupied.mp3"
                target.write_bytes(b"do not replace")
                with self.assertRaises(OSError):
                    p.create(method, self.source, target)
                self.assertEqual(target.read_bytes(), b"do not replace")
                target.unlink()
        self.assertFalse(list(self.root.glob(".stage-*")))

    def test_invalid_method_and_missing_source(self):
        with self.assertRaises(ValueError):
            p.create("invalid", self.source, self.folder / "x")
        with self.assertRaises(OSError):
            p.create("copy", self.root / "missing", self.folder / "x")
        self.assertFalse(list(self.root.glob(".stage-*")))

    def watch(self):
        w = p.Watch(self.folder, log)
        self.addCleanup(w.close)
        return w

    def wait_name(self, w, name):
        deadline = time.monotonic() + 8
        seen = []
        while time.monotonic() < deadline:
            for action, filename in w.poll(200):
                seen.append((action, filename))
                log("real_win32_event", action=action, name=filename)
                if filename == name and action in (1, 5):
                    return
        self.fail(f"No create/rename event for {name}; seen={seen}")

    def test_read_directory_changes_and_rearm(self):
        w = self.watch()
        w.arm()
        for method in ("hardlink", "copy"):
            name = method + ".mp3"
            p.create(method, self.source, self.folder / name)
            self.wait_name(w, name)

    def test_async_timeout_and_cancel_handles(self):
        w = self.watch()
        with self.assertRaises(RuntimeError):
            w.poll(0)
        w.arm()
        with self.assertRaises(RuntimeError):
            w.arm()
        with self.assertRaises(ValueError):
            w.poll(-1)
        with self.assertRaises(ValueError):
            w.poll(1001)
        start = time.monotonic()
        self.assertEqual(w.poll(100), [])
        elapsed = time.monotonic() - start
        self.assertGreaterEqual(elapsed, .05)
        self.assertLess(elapsed, 5)
        handles = (w.handle, w.event)
        start = time.monotonic()
        w.close()
        self.assertLess(time.monotonic() - start, 5)
        w.close()
        self.assertFalse(w.pending)
        self.assertTrue(w.closed)
        fn = C.WinDLL("kernel32", use_last_error=True).GetHandleInformation
        fn.argtypes = [W.HANDLE, C.POINTER(W.DWORD)]
        fn.restype = W.BOOL
        for handle in handles:
            flags = W.DWORD()
            self.assertFalse(fn(handle, C.byref(flags)))
            self.assertEqual(C.get_last_error(), 6)
        with self.assertRaises(RuntimeError):
            w.arm()
        log("timeout_and_handles_verified", elapsed=elapsed)

    def test_watch_missing_directory(self):
        with self.assertRaises(OSError):
            p.Watch(self.root / "missing", log)

    def test_shell_notify_native_call(self):
        target = self.folder / "notify.mp3"
        p.create("copy", self.source, target)
        p.notify(target, 0x2)
        p.notify(self.folder, 0x1000)
        log("shell_notify_returned", evidence="native void calls returned; subscriber reception NOT tested")

    def test_jsonl(self):
        path = self.root / "test.jsonl"
        logger = p.jsonl_logger(path)
        logger("first", name="canción")
        logger("second", code=1314)
        rows = [json.loads(x) for x in path.read_text(encoding="utf-8").splitlines()]
        self.assertEqual([x["event"] for x in rows], ["first", "second"])
        self.assertEqual(rows[0]["name"], "canción")
        self.assertTrue(all(x["utc"].endswith("+00:00") for x in rows))

    def test_parser(self):
        a = "a".encode("utf-16-le")
        b = "b".encode("utf-16-le")
        buf = struct.pack("<III", 16, 1, len(a)) + a + b"\0\0"
        buf += struct.pack("<III", 0, 5, len(b)) + b
        self.assertEqual(list(p.events(buf)), [(1, "a"), (5, "b")])
        for bad in (b"x", struct.pack("<III", 0, 1, 10), struct.pack("<III", 8, 1, 0)):
            with self.assertRaises(ValueError):
                list(p.events(bad))


class RecordingResult(unittest.TextTestResult):
    def addSuccess(self, test):
        super().addSuccess(test)
        log("test_result", test=test.id(), status="PASS")

    def addFailure(self, test, err):
        super().addFailure(test, err)
        log("test_result", test=test.id(), status="FAIL", detail=str(err[1]))

    def addError(self, test, err):
        super().addError(test, err)
        log("test_result", test=test.id(), status="FAIL", detail=str(err[1]))

    def addSkip(self, test, reason):
        super().addSkip(test, reason)
        log("test_result", test=test.id(), status="BLOCKED", detail=reason)


if __name__ == "__main__":
    log("environment", platform=os.name, python=os.sys.version)
    suite = unittest.defaultTestLoader.loadTestsFromTestCase(WindowsTests)
    result = unittest.TextTestRunner(verbosity=2, resultclass=RecordingResult).run(suite)
    log("summary", tests=result.testsRun, failures=len(result.failures), errors=len(result.errors),
        blocked=len(result.skipped), rekordbox="PENDING")
    raise SystemExit(0 if result.wasSuccessful() else 1)
