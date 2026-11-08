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


class PhaseFailure(Exception):
    def __init__(self, reason):
        self.reason = reason
        super().__init__('Worker phase stopped.')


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
    """Read numeric progress from a private log; never return mailbox content."""
    def __init__(self, path, phase):
        self.path = path
        self.phase = phase
        self.offset = 0
        self.pending = b''
        self.total = None
        self.copied = 0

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
        observe()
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
    if name != 'arcane-imap-test-' + run.name.split('.')[-1] or phase not in ('login', 'preview', 'copy', 'rerun') or not command:
        return 2
    root = pathlib.Path(__file__).resolve().parents[1]
    parent = os.getppid()
    prefix = ['bash', str(root / 'bin/console'), 'migrator:imap-test', request_id]

    hard_deadline = float("inf")

    def artisan(action, *options):
        remaining = hard_deadline - time.time()
        if remaining <= 0:
            raise PhaseFailure("time_limit")
        return subprocess.run(prefix + [action, '--attempt=' + attempt_id, *options],
                              cwd=root, stdin=subprocess.DEVNULL, capture_output=True, timeout=max(.01, min(40, remaining)))

    def stop_signal(signum, frame):
        raise PhaseFailure('interrupted')

    signal.signal(signal.SIGTERM, stop_signal)
    signal.signal(signal.SIGINT, stop_signal)
    try:
        limits = json.loads((run / 'attempt.json').read_text())
        if limits.get('kind') == 'preflight' and phase not in ('login', 'preview'):
            raise PhaseFailure('interrupted')
        hard_deadline = limits['hard_deadline']
        remaining = hard_deadline - time.time()
        if remaining <= 0:
            raise PhaseFailure('time_limit')
        timeout = min(180, remaining) if phase == 'login' else remaining

        def maintain():
            heartbeat = pathlib.Path(os.environ.get('LARAVEL_STORAGE_PATH', str(root / 'storage'))) / 'framework/runtime/queue.heartbeat'
            heartbeat.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            heartbeat.touch()
            if artisan('heartbeat', '--phase=' + phase).returncode != 0:
                raise PhaseFailure('interrupted')
            if limits['renewable']:
                for retry in range(3):
                    renewed = artisan('renew-token')
                    if renewed.returncode == 0:
                        lines = renewed.stdout.splitlines()
                        if len(lines) != 2 or not lines[1].isdigit():
                            raise PhaseFailure('authorization_failed')
                        rotate_access_token(run / 'source-credentials', lines[0], int(lines[1]))
                        break
                    if retry == 2:
                        raise PhaseFailure('authorization_failed')
                    time.sleep(2)

        reader = ProgressReader(run / (phase + '.log'), phase)
        last_reported = None
        next_report = 0
        next_control = 0

        def report_progress(force=False):
            nonlocal next_report, last_reported, next_control
            if force or time.monotonic() >= next_control:
                next_control = time.monotonic() + 5
                if artisan('check').returncode != 0:
                    raise PhaseFailure('interrupted')
            if not force and time.monotonic() < next_report:
                return
            next_report = time.monotonic() + 5
            progress = reader.read()
            if progress is not None and progress != last_reported:
                if artisan('progress', progress[0] + str(progress[1])).returncode != 0:
                    raise PhaseFailure('interrupted')
                last_reported = progress

        result = supervise(command, maintain, timeout, parent_alive=lambda: os.getppid() == parent,
                           timeout_reason='login_failed' if phase == 'login' and remaining > 180 else 'time_limit',
                           observe=report_progress)
        report_progress(force=True)
        return result if result >= 0 else 1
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
