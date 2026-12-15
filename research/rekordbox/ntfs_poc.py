#!/usr/bin/env python3
"""Diagnostico NTFS aislado; Python 3.10+, sin dependencias externas."""
import argparse
import ctypes as C
from ctypes import wintypes as W
import datetime as dt
import hashlib
import json
import os
from pathlib import Path
import shutil
import struct
import sys
import tempfile
import time
import uuid

MARK = 'DEAFBOY_TEST_ONLY.txt'
EXT = {'.mp3', '.wav', '.aiff', '.aif', '.flac', '.m4a'}
METHODS = ('hardlink', 'symlink', 'copy')


def digest(path):
    with path.open('rb') as f:
        h = hashlib.sha256()
        for chunk in iter(lambda: f.read(1024 * 1024), b''):
            h.update(chunk)
    return h.hexdigest()


def events(raw):
    """Decode FILE_NOTIFY_INFORMATION; reject truncated or malformed buffers."""
    offset = 0
    while offset < len(raw):
        if len(raw) - offset < 12:
            raise ValueError('Cabecera incompleta')
        nxt, action, size = struct.unpack_from('<III', raw, offset)
        end = offset + 12 + size
        if size % 2 or end > len(raw):
            raise ValueError('Nombre incompleto')
        yield action, raw[offset + 12:end].decode('utf-16-le')
        if not nxt:
            return
        if nxt % 4 or nxt < 12 + size or offset + nxt >= len(raw):
            raise ValueError('Desplazamiento invalido')
        offset += nxt


class Overlapped(C.Structure):
    _fields_ = [('Internal', C.c_size_t), ('InternalHigh', C.c_size_t),
                ('Offset', W.DWORD), ('OffsetHigh', W.DWORD), ('hEvent', W.HANDLE)]


class Watch:
    def __init__(self, path, log):
        self.log, self.pending, self.closed = log, False, False
        self.k = k = C.WinDLL('kernel32', use_last_error=True)
        P = C.POINTER(Overlapped)
        D = C.POINTER(W.DWORD)
        specs = {'CreateFileW': ([W.LPCWSTR, W.DWORD, W.DWORD, C.c_void_p, W.DWORD, W.DWORD, W.HANDLE], W.HANDLE),
                 'CreateEventW': ([C.c_void_p, W.BOOL, W.BOOL, W.LPCWSTR], W.HANDLE),
                 'ResetEvent': ([W.HANDLE], W.BOOL), 'CloseHandle': ([W.HANDLE], W.BOOL),
                 'ReadDirectoryChangesW': ([W.HANDLE, C.c_void_p, W.DWORD, W.BOOL, W.DWORD, D, P, C.c_void_p], W.BOOL),
                 'GetOverlappedResult': ([W.HANDLE, P, D, W.BOOL], W.BOOL),
                 'CancelIoEx': ([W.HANDLE, P], W.BOOL),
                 'WaitForSingleObject': ([W.HANDLE, W.DWORD], W.DWORD)}
        for name, (args, ret) in specs.items():
            fn = getattr(k, name)
            fn.argtypes, fn.restype = args, ret
        self.handle = k.CreateFileW(str(path), 1, 7, None, 3, 0x42000000, None)
        if self.handle == C.c_void_p(-1).value:
            raise C.WinError(C.get_last_error())
        self.event = k.CreateEventW(None, True, False, None)
        if not self.event:
            error = C.get_last_error()
            k.CloseHandle(self.handle)
            raise C.WinError(error)
        self.buf = C.create_string_buffer(16384)
        self.ov = Overlapped()
        self.count = W.DWORD()

    def arm(self):
        if self.closed:
            raise RuntimeError('Monitor cerrado')
        if self.pending:
            raise RuntimeError('Lectura pendiente')
        if not self.k.ResetEvent(self.event):
            raise C.WinError(C.get_last_error())
        self.ov = Overlapped()
        self.ov.hEvent = self.event
        ok = self.k.ReadDirectoryChangesW(self.handle, self.buf, len(self.buf), False,
                                          0x01 | 0x08 | 0x10, None, C.byref(self.ov), None)
        if not ok and C.get_last_error() != 997:
            raise C.WinError(C.get_last_error())
        self.pending = True

    def poll(self, milliseconds):
        if self.closed or not self.pending:
            raise RuntimeError('Monitor no armado')
        if not isinstance(milliseconds, int) or not 0 <= milliseconds <= 1000:
            raise ValueError('Espera debe estar entre 0 y 1000 ms')
        status = self.k.WaitForSingleObject(self.event, milliseconds)
        if status == 258:
            return []
        if status != 0:
            raise C.WinError(C.get_last_error())
        ok = self.k.GetOverlappedResult(self.handle, C.byref(self.ov), C.byref(self.count), False)
        if not ok:
            error = C.get_last_error()
            if error == 996:
                return []
            self.pending = False
            raise C.WinError(error)
        self.pending = False
        raw = bytes(self.buf[:self.count.value])
        if not raw:
            self.log('watch_overflow')
        self.arm()
        return list(events(raw))

    def close(self):
        if self.closed:
            return
        if self.pending:
            self.k.CancelIoEx(self.handle, C.byref(self.ov))
            ok = self.k.GetOverlappedResult(self.handle, C.byref(self.ov), C.byref(self.count), True)
            if not ok and C.get_last_error() != 995:
                self.log('watch_close_error', winerror=C.get_last_error())
            self.pending = False
        for handle in (self.event, self.handle):
            if not self.k.CloseHandle(handle):
                self.log('watch_close_error', winerror=C.get_last_error())
        self.closed = True


def volume(path):
    fn = C.WinDLL('kernel32', use_last_error=True).GetVolumeInformationW
    fn.argtypes = [W.LPCWSTR, W.LPWSTR, W.DWORD, C.POINTER(W.DWORD), C.POINTER(W.DWORD), C.POINTER(W.DWORD), W.LPWSTR, W.DWORD]
    fn.restype = W.BOOL
    buf = C.create_unicode_buffer(32)
    if not fn(path.anchor, None, 0, None, None, None, buf, len(buf)):
        raise C.WinError(C.get_last_error())
    return buf.value


def notify(path, event):
    fn = C.WinDLL('shell32').SHChangeNotify
    fn.argtypes = [C.c_long, W.UINT, C.c_void_p, C.c_void_p]
    fn.restype = None
    buf = C.create_unicode_buffer(str(path))
    fn(event, 0x0005 | 0x2000, C.cast(buf, C.c_void_p), None)  # PATHW | FLUSHNOWAIT


def create(method, source, target):
    if method == 'hardlink':
        os.link(source, target)
    elif method == 'symlink':
        os.symlink(source, target, target_is_directory=False)
    elif method == 'copy':
        # Stage a complete copy outside the observed folder, then move it in.
        stage = target.parent.parent / ('.stage-' + uuid.uuid4().hex)
        try:
            shutil.copy2(source, stage)
            os.rename(stage, target)
        finally:
            if stage.exists():
                stage.unlink()
    else:
        raise ValueError('Metodo desconocido')


def verdict(visible, loadable, cues, grid, audio, unchanged):
    if not unchanged or 'no' in (visible, loadable, cues, grid, audio):
        return 'FAIL_OBSERVED'
    if all(x == 'yes' for x in (visible, loadable, cues, grid, audio)):
        return 'PASS_OPERATOR_OBSERVED'
    return 'INCONCLUSIVE'


def ask(question):
    while True:
        answer = input(question + ' [s/n/?]: ').strip().lower()
        if answer in ('s', 'n', '?'):
            return {'s': 'yes', 'n': 'no', '?': 'unknown'}[answer]


def trial(root, source, method, delay, window, log):
    folder = root / ('peticiones-' + method + '-' + uuid.uuid4().hex[:8])
    folder.mkdir()
    target = folder / source.name
    baseline = digest(source)
    log('trial_setup', method=method, folder=str(folder), sha256=baseline)
    print('\nAbre esta carpeta VACIA en Explorer de Rekordbox:', folder)
    input('Reproduce otra pista de prueba. Pulsa ENTER y vuelve a Rekordbox sin tocarlo durante las dos fases: ')
    watch = Watch(folder, log)
    try:
        watch.arm()
        log('watch_armed')
        time.sleep(delay)
        try:
            create(method, source, target)
        except OSError as e:
            log('method_blocked', method=method, winerror=getattr(e, 'winerror', None), error=str(e))
            print('Metodo bloqueado. No cambies permisos ni ejecutes como administrador.')
            return 'BLOCKED'
        log('file_created', method=method, same_file=os.path.samefile(source, target),
            same_bytes=digest(target) == baseline, symbolic=target.is_symlink())
        for phase in ('passive', 'after_shell_notify'):
            if phase == 'after_shell_notify':
                notify(target, 0x2)
                notify(folder, 0x1000)
                log('shell_notify_sent', note='No confirma recepcion por Rekordbox')
            log('phase_start', phase=phase, seconds=window)
            end = time.monotonic() + window
            while time.monotonic() < end:
                for action, name in watch.poll(200):
                    log('directory_event', phase=phase, action=action, name=name)
            log('phase_end', phase=phase)
    finally:
        watch.close()
    print('Fases pasivas terminadas. No confundas evento de Windows con refresco de Rekordbox.')
    before = ask('Aparecio ANTES de SHChangeNotify sin tocar Rekordbox?')
    after = ask('Al acabar la segunda fase estaba visible sin tocar Rekordbox?')
    audio = ask('La otra pista siguio sonando sin interrupciones?')
    if before == 'yes' or after == 'yes':
        input('Ahora puedes cargar la pista nueva SOLO en el deck de prueba libre. ENTER cuando termines: ')
        loadable = ask('Se pudo cargar la pista?')
        cues = ask('Conserva todos los Hot Cues de la pista de referencia?')
        grid = ask('Conserva el BeatGrid original?')
    else:
        loadable = cues = grid = 'unknown'
    visible = 'yes' if before == 'yes' or after == 'yes' else ('no' if before == after == 'no' else 'unknown')
    if before == 'yes' and after == 'no':
        visible = 'unknown'
    unchanged = digest(source) == baseline
    result = verdict(visible, loadable, cues, grid, audio, unchanged)
    log('trial_result', method=method, before=before, after=after, loadable=loadable,
        cues=cues, grid=grid, uninterrupted=audio, source_unchanged=unchanged, result=result,
        evidence='operator_observation; delayed appearance is not proof of causation')
    return result


def self_test():
    name = 'test.mp3'.encode('utf-16-le')
    assert list(events(struct.pack('<III', 0, 1, len(name)) + name)) == [(1, 'test.mp3')]
    try:
        list(events(b'\x00'))
    except ValueError:
        pass
    else:
        raise AssertionError('Malformed event accepted')
    with tempfile.TemporaryDirectory() as temp:
        root = Path(temp)
        source = root / 'source.mp3'
        source.write_bytes(b'disposable test')
        folder = root / 'requests'
        folder.mkdir()
        for method in METHODS:
            target = folder / method
            try:
                create(method, source, target)
            except OSError:
                if method == 'symlink' and os.name == 'nt' and getattr(sys.exc_info()[1], 'winerror', None) in (5, 1314):
                    print('BLOCKED symlink: Windows permission')
                    continue
                raise
            assert digest(source) == digest(target)
            assert os.path.samefile(source, target) == (method != 'copy')
            assert target.is_symlink() == (method == 'symlink')
    assert verdict('yes', 'yes', 'yes', 'yes', 'yes', True) == 'PASS_OPERATOR_OBSERVED'
    assert verdict('unknown', 'yes', 'yes', 'yes', 'yes', True) == 'INCONCLUSIVE'
    assert verdict('yes', 'yes', 'no', 'yes', 'yes', True) == 'FAIL_OBSERVED'
    print('PASS: parser, enlaces/copias y clasificacion. Win32/Rekordbox no probados.')
    return 0


def jsonl_logger(logfile):
    def log(event, **details):
        row = dict(utc=dt.datetime.now(dt.timezone.utc).isoformat(), event=event, **details)
        line = json.dumps(row, ensure_ascii=True)
        print(line, flush=True)
        with logfile.open('a', encoding='utf-8') as f:
            f.write(line + '\n')
    return log


def run(a):
    if os.name != 'nt':
        print('BLOQUEADO: esta prueba requiere Windows. Usa --self-test para pruebas portables.')
        return 2
    if not 5 <= a.delay <= 120 or not 15 <= a.window <= 300:
        raise ValueError('delay 5-120; window 15-300 segundos')
    print('SOLO para un usuario Windows y coleccion Rekordbox de prueba. Nunca durante un evento real.')
    if input('Escribe PRUEBA para confirmar el entorno aislado: ') != 'PRUEBA':
        return 2
    base = Path(os.environ.get('LOCALAPPDATA', str(Path.home()))) / 'DeafboyResearch'
    logs = base / 'logs'
    logs.mkdir(parents=True, exist_ok=True)
    logfile = logs / ('ntfs-' + uuid.uuid4().hex + '.jsonl')
    log = jsonl_logger(logfile)
    log('start', log_file=str(logfile))
    try:
        if a.lab and a.track:
            root = Path(a.lab).resolve(strict=True)
            source = Path(a.track).resolve(strict=True)
            if root not in source.parents or not (root / MARK).is_file():
                raise ValueError('La pista debe estar dentro de un laboratorio marcado')
            if not source.is_file() or source.suffix.lower() not in EXT:
                raise ValueError('Archivo de audio no valido')
        elif not a.lab and not a.track:
            selected = Path(input('Ruta de un audio de prueba autorizado (puedes arrastrarlo aqui): ').strip().strip('"')).resolve(strict=True)
            if not selected.is_file() or selected.suffix.lower() not in EXT:
                raise ValueError('Archivo de audio no valido')
            root = base / ('lab-' + uuid.uuid4().hex[:8])
            root.mkdir()
            (root / MARK).touch()
            source = root / ('referencia' + selected.suffix.lower())
            shutil.copy2(selected, source)
            print('Importa ESTA COPIA en la coleccion de prueba, crea Hot Cues y ajusta el BeatGrid:', source)
        else:
            raise ValueError('Indica --lab y --track juntos, o ninguno')
        if volume(root).upper() != 'NTFS':
            raise ValueError('El laboratorio no esta en NTFS')
        log('environment', lab=str(root), source=str(source), version=input('Version Rekordbox: '), controller=input('Controladora/firmware: '))
        input('Verifica Hot Cues y BeatGrid de la referencia y deja otra pista lista para reproducir. ENTER: ')
        results = {}
        for method in METHODS if a.method == 'all' else (a.method,):
            try:
                results[method] = trial(root, source, method, a.delay, a.window, log)
            except OSError as e:
                log('trial_error', method=method, error=str(e), winerror=getattr(e, 'winerror', None))
                results[method] = 'INCONCLUSIVE'
        log('summary', results=results, cleanup='Cierra Rekordbox antes de borrar las carpetas generadas; no se borra nada automaticamente.')
        print('Registro:', logfile)
        return 0 if all(x == 'PASS_OPERATOR_OBSERVED' for x in results.values()) else 1
    except (Exception, KeyboardInterrupt) as e:
        log('blocked_or_failed', error=type(e).__name__, detail=str(e))
        return 2


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('--lab')
    p.add_argument('--track')
    p.add_argument('--method', choices=(*METHODS, 'all'), default='all')
    p.add_argument('--delay', type=int, default=20)
    p.add_argument('--window', type=int, default=60)
    p.add_argument('--self-test', action='store_true')
    a = p.parse_args()
    return self_test() if a.self_test else run(a)


if __name__ == '__main__':
    raise SystemExit(main())
