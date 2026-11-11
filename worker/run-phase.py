#!/usr/bin/env python3
"""Supervise one IMAP phase, renewing its lease and short-lived token only."""
import json
import os
import pathlib
import re
import signal
import subprocess
import sys
import tempfile
import time


# Matches the worker command's temporary SQLite contention status.
TEMPORARY_DATABASE_FAILURE = 75


class PhaseFailure(Exception):
    def __init__(self, reason):
        self.reason = reason
        super().__init__('Worker phase stopped.')


def require_active_attempt(artisan, action, *options):
    for retry in range(3):
        result = artisan(action, *options)
        if result.returncode == 0:
            return
        if result.returncode != TEMPORARY_DATABASE_FAILURE:
            raise PhaseFailure('interrupted')
        if retry < 2:
            time.sleep(.25 * (retry + 1))
    raise PhaseFailure('worker_database_busy')


def rotate_access_token(directory, token, expires):
    if not re.fullmatch(rb'[\x21-\x7e]{1,8192}', token) or expires <= time.time() + 30:
        raise PhaseFailure('authorization_failed')
    descriptor, temporary = tempfile.mkstemp(prefix='.access-', dir=directory)
    try:
        with os.fdopen(descriptor, 'wb') as output:
            output.write(token + b'\n')
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, directory / 'access-token')
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


class ProgressReader:
    """Read counts and match log entries against the selected source folders."""
    def __init__(self, path, phase, folders=()):
        self.path = path
        self.phase = phase
        self.offset = 0
        self.pending = b''
        self.total = None
        self.copied = 0
        self.folders = [b'[' + folder.encode('utf-8') + b']' for folder in folders]
        self.folder = None

    def read_folder(self, line):
        match = re.match(rb'^Folder +([0-9]{1,3})/([0-9]{1,3}) (\[.*)', line)
        if not match:
            return
        index, total = int(match[1]), int(match[2])
        if not 1 <= index <= total or total != len(self.folders):
            return
        row = match[3]
        slots = [slot for slot, name in enumerate(self.folders) if row.startswith(name)
                 and re.match(rb'^(?: +-> | = \[)', row[len(name):])]
        if len(slots) == 1 and (self.folder is None or index > self.folder[0]):
            self.folder = (index, slots[0])

    def read(self):
        if not self.path.exists():
            return None
        with self.path.open('rb') as stream:
            stream.seek(self.offset)
            while chunk := stream.read(65536):
                self.offset += len(chunk)
                lines = (self.pending + chunk).split(b'\n')
                self.pending = lines.pop()[-16384:]
                for line in lines:
                    if self.folders:
                        self.read_folder(line)
                    if self.phase == 'preview':
                        match = re.fullmatch(rb'Messages transferred +: 0[ \t]+\(could be ([0-9]{1,9}) without --dry mode\)\s*', line)
                        if match:
                            self.total = int(match[1])
                    elif self.phase == 'copy':
                        if re.match(rb'^msg .+ copied to .+ [0-9]+\.[0-9]+ msgs/s  ', line):
                            self.copied += 1
                        match = re.fullmatch(rb'Messages transferred +: ([0-9]{1,9})\s*', line)
                        if match:
                            self.copied = max(self.copied, int(match[1]))
        if self.phase == 'preview' and self.total is not None:
            return ('--total=', self.total)
        if self.phase == 'copy':
            return ('--copied=', self.copied)
        return None


def supervise(command, maintain, timeout, interval=30, parent_alive=lambda: True, timeout_reason='time_limit', observe=lambda: None):
    deadline = time.monotonic() + timeout
    maintain()
    if not parent_alive() or time.monotonic() >= deadline:
        raise PhaseFailure('interrupted')
    process = subprocess.Popen(command, stdin=subprocess.DEVNULL, start_new_session=True)
    next_pulse = time.monotonic() + interval
    try:
        while process.poll() is None:
            observe()
            if not parent_alive():
                raise PhaseFailure('interrupted')
            if time.monotonic() >= deadline:
                raise PhaseFailure(timeout_reason)
            if time.monotonic() >= next_pulse:
                maintain()
                next_pulse = time.monotonic() + interval
            try:
                process.wait(timeout=min(1, max(.01, deadline - time.monotonic()), max(.01, next_pulse - time.monotonic())))
            except subprocess.TimeoutExpired:
                pass
        return process.returncode
    finally:
        if process.poll() is None:
            try:
                os.killpg(process.pid, signal.SIGTERM)
                process.wait(timeout=3)
            except (ProcessLookupError, subprocess.TimeoutExpired):
                try:
                    os.killpg(process.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                process.wait()


def main():
    request_id, attempt_id, name, run_name, phase = sys.argv[1:6]
    command = sys.argv[6:]
    run = pathlib.Path(run_name)
    if not re.fullmatch(r'[a-f0-9-]{36}', request_id) or not re.fullmatch(r'[a-f0-9-]{36}', attempt_id):
        return 2
    if run.parent != pathlib.Path(os.environ.get('ARCANE_WORKER_ROOT', str(pathlib.Path(__file__).resolve().parents[1] / 'storage/framework/worker'))).resolve() or not re.fullmatch(r'relay\.[a-zA-Z0-9]{8}', run.name):
        return 2
    if name != 'arcane-imap-test-' + run.name.split('.')[-1] or phase not in ('login', 'preview', 'copy', 'rerun', 'verify') or not command:
        return 2
    root = pathlib.Path(__file__).resolve().parents[1]
    parent = os.getppid()
    prefix = ['bash', str(root / 'bin/console'), 'migrator:imap-test', request_id]

    hard_deadline = float("inf")

    def artisan(action, *options, timeout=40):
        remaining = hard_deadline - time.time()
        if remaining <= 0:
            raise PhaseFailure("time_limit")
        return subprocess.run(prefix + [action, '--attempt=' + attempt_id, *options],
                              cwd=root, stdin=subprocess.DEVNULL, capture_output=True, timeout=max(.01, min(timeout, remaining)))

    def stop_signal(signum, frame):
        raise PhaseFailure('interrupted')

    signal.signal(signal.SIGTERM, stop_signal)
    signal.signal(signal.SIGINT, stop_signal)
    try:
        limits = json.loads((run / 'attempt.json').read_text())
        if limits.get('kind') == 'preflight' and phase not in ('login', 'preview'):
            raise PhaseFailure('interrupted')
        if (limits.get('kind') == 'verify') != (phase == 'verify') or (phase == 'verify' and command[-1] != '--dry'):
            raise PhaseFailure('verification_check_failed')
        hard_deadline = limits['hard_deadline']
        remaining = hard_deadline - time.time()
        if remaining <= 0:
            raise PhaseFailure('time_limit')
        timeout = min(180, remaining) if phase == 'login' else remaining

        def maintain():
            heartbeat = pathlib.Path(os.environ.get('LARAVEL_STORAGE_PATH', str(root / 'storage'))) / 'framework/runtime/queue.heartbeat'
            heartbeat.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            heartbeat.touch()
            require_active_attempt(artisan, 'heartbeat', '--phase=' + phase)
            for enabled, action, directory in (
                (limits['renewable'], 'renew-token', 'source-credentials'),
                (limits.get('destination_renewable', False), 'renew-destination', 'destination-credentials'),
            ):
                if not enabled:
                    continue
                for retry in range(3):
                    renewed = artisan(action)
                    if renewed.returncode == 0:
                        lines = renewed.stdout.splitlines()
                        if len(lines) != 2 or not lines[1].isdigit():
                            raise PhaseFailure('authorization_failed')
                        rotate_access_token(run / directory, lines[0], int(lines[1]))
                        break
                    if retry == 2:
                        raise PhaseFailure('authorization_failed')
                    time.sleep(2)

        track_folders = (phase == 'preview' and limits.get('kind') == 'preflight') or phase in ('copy', 'rerun', 'verify')
        reader = ProgressReader(run / (phase + '.log'), phase, limits.get('folders', []) if track_folders else [])
        last_reported = None
        last_folder = None
        next_report = 0
        next_control = 0

        def publish_progress(action, *options):
            try:
                return artisan(action, *options, timeout=8).returncode == 0
            except subprocess.TimeoutExpired:
                return False

        def report_progress(force=False):
            nonlocal next_report, last_reported, next_control, last_folder
            if force or time.monotonic() >= next_control:
                next_control = time.monotonic() + 5
                require_active_attempt(artisan, 'check')
            if not force and time.monotonic() < next_report:
                return
            next_report = time.monotonic() + 5
            progress = reader.read()
            if reader.folder is not None and reader.folder != last_folder:
                index, slot = reader.folder
                if publish_progress('folder-progress', f'--phase={phase}', f'--folder-index={index}', f'--folder-slot={slot}'):
                    last_folder = reader.folder
            if progress is not None and progress != last_reported:
                if publish_progress('progress', progress[0] + str(progress[1])):
                    last_reported = progress

        result = supervise(command, maintain, timeout, parent_alive=lambda: os.getppid() == parent,
                           timeout_reason='login_failed' if phase == 'login' and remaining > 180 else 'time_limit',
                           observe=report_progress)
        if result == 0:
            report_progress(force=True)
        return result if result >= 0 else 128 - result
    except Exception as error:
        reason = error.reason if isinstance(error, PhaseFailure) else 'interrupted'
        try:
            (run / 'failure-reason').write_text(reason)
        except OSError:
            pass
        # Stop the entire isolated worker, including detached descendants.
        try:
            subprocess.run([sys.executable, str(root / 'worker/runtime.py'), 'stop', name], stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, timeout=15)
        except Exception:
            pass
        if os.getppid() != parent:
            try:
                artisan('failed', '--reason=interrupted')
            except Exception:
                pass
        print('Worker phase stopped; no credential values were logged.', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
