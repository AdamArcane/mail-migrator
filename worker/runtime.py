#!/usr/bin/env python3
"""Transfer execution without host services: local namespaces or a packaged sidecar."""
import json
import os
import pathlib
import re
import resource
import signal
import subprocess
import sys
import time

ROOT = pathlib.Path(__file__).resolve().parents[1]
NAME = re.compile(r'arcane-imap-test-[A-Za-z0-9]{8}')
BATCH_COPY = '--arcane-batch-copy'


def secret_root():
    return pathlib.Path(os.environ.get('ARCANE_WORKER_ROOT', str(ROOT / 'storage/framework/worker'))).resolve()


def backend():
    value = os.environ.get('ARCANE_WORKER_RUNTIME', 'native')
    if value not in ('native', 'sidecar'):
        raise ValueError('Worker runtime must be native or sidecar.')
    return value


def valid_name(name):
    if not NAME.fullmatch(name):
        raise ValueError('Invalid isolated worker name.')
    return name


def run_directory(name):
    valid_name(name)
    return secret_root() / ('relay.' + name.removeprefix('arcane-imap-test-'))


def atomic_json(path, value):
    temporary = path.with_suffix('.tmp-' + str(os.getpid()))
    temporary.write_text(json.dumps(value))
    temporary.chmod(0o600)
    os.replace(temporary, path)


def process_identity(pid):
    try:
        proc = pathlib.Path('/proc') / str(pid)
        if proc.stat().st_uid != os.getuid():
            return None
        stat = (proc / 'stat').read_text()
        fields = stat[stat.rfind(')') + 2:].split()
        if fields[0] == 'Z':
            return None
        return {'pid': pid, 'start': fields[19], 'group': int(fields[2])}
    except (OSError, ValueError):
        return None


def group_alive(group):
    for proc in pathlib.Path('/proc').iterdir():
        if proc.name.isdigit():
            identity = process_identity(int(proc.name))
            if identity and identity['group'] == group:
                return True
    return False


def terminate(process):
    try:
        os.killpg(process.pid, signal.SIGTERM)
    except ProcessLookupError:
        pass
    try:
        process.wait(timeout=3)
    except subprocess.TimeoutExpired:
        pass
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except ProcessLookupError:
        pass
    process.wait()
    deadline = time.monotonic() + 3
    while group_alive(process.pid) and time.monotonic() < deadline:
        time.sleep(.02)
    return not group_alive(process.pid)


def stop(name):
    run = run_directory(name)
    if not run.exists():
        return True
    if run.is_symlink() or run.stat().st_uid != os.getuid():
        return False
    if backend() == 'sidecar':
        request = run / 'request.json'
        if not request.exists():
            return True
        (run / 'stop').touch(mode=0o600)
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline:
            if (run / 'result.json').exists():
                return True
            time.sleep(.1)
        return False
    path = run / 'process.json'
    if not path.exists():
        return True
    record = json.loads(path.read_text())
    identity = process_identity(record['pid'])
    if identity is not None and identity != record:
        return False  # PID reuse must never signal another process.
    if identity:
        for sig in (signal.SIGTERM, signal.SIGKILL):
            try:
                os.killpg(record['pid'], sig)
            except ProcessLookupError:
                pass
            deadline = time.monotonic() + 3
            while group_alive(record['pid']) and time.monotonic() < deadline:
                time.sleep(.05)
    return not group_alive(record['pid'])


def cleanup_orphans():
    for run in secret_root().glob('relay.*'):
        if not re.fullmatch(r'relay\.[A-Za-z0-9]{8}', run.name) or run.is_symlink():
            continue
        if run.stat().st_uid != os.getuid() or run.stat().st_mode & 0o777 != 0o700:
            continue
        if not stop('arcane-imap-test-' + run.name.split('.')[-1]):
            raise RuntimeError('Transfer cleanup could not be confirmed.')


def validate_run(name, run, destination, hosts):
    valid_name(name)
    if run.parent != secret_root() or not re.fullmatch(r'relay\.[A-Za-z0-9]{8}', run.name):
        raise ValueError('Invalid private run directory.')
    if name != 'arcane-imap-test-' + run.name.split('.')[-1]:
        raise ValueError('Worker name does not match run directory.')
    if run.is_symlink() or run.stat().st_uid != os.getuid() or run.stat().st_mode & 0o777 != 0o700:
        raise ValueError('Unsafe private run directory.')
    if not destination.resolve().is_relative_to(run.parent) or destination.is_symlink():
        raise ValueError('Invalid destination credential path.')
    if destination.stat().st_uid != os.getuid() or destination.stat().st_mode & 0o777 != 0o600:
        raise ValueError('Unsafe destination credential file.')
    if destination.name == 'access-token':
        credential_dir = run / 'destination-credentials'
        if destination.parent != credential_dir or credential_dir.is_symlink() or not credential_dir.is_dir():
            raise ValueError('Invalid destination token directory.')
        credentials = credential_dir.stat()
        if credentials.st_uid != os.getuid() or credentials.st_mode & 0o777 != 0o700:
            raise ValueError('Invalid destination token directory.')
    if len(hosts) != 2 or any(not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9.-]+[A-Za-z0-9]', host) for host in hosts):
        raise ValueError('Invalid IMAP hostname.')


RELAY_COMMAND = '''
socat TCP4-LISTEN:1993,bind=127.0.0.1,reuseaddr,fork UNIX-CONNECT:/relay0.sock &
socat TCP4-LISTEN:2993,bind=127.0.0.1,reuseaddr,fork UNIX-CONNECT:/relay1.sock &
sleep .3
exec imapsync "$@"
'''


def native_command(name, run, destination, hosts, arguments):
    hosts_file = run / 'hosts'
    hosts_file.write_text('127.0.0.1 localhost ' + ' '.join(hosts) + '\n')
    bundled = ROOT / 'third_party/imapsync'
    tools = ['--ro-bind', str(bundled), '/opt/arcane-tools'] if (bundled / 'imapsync').is_file() else []
    launcher = RELAY_COMMAND
    if arguments[:1] == [BATCH_COPY]:
        arguments = arguments[1:]
        batched = run / 'imapsync-batch'
        subprocess.run([sys.executable, str(ROOT / 'worker/build-batched-imapsync.py'),
                        str(bundled / 'imapsync'), str(ROOT / 'worker/imap-batch.pl'), str(batched)],
                       stdin=subprocess.DEVNULL, check=True, timeout=10)
        tools += ['--ro-bind', str(batched), '/opt/arcane-imapsync-batch']
        launcher = launcher.replace('exec imapsync', 'exec /usr/bin/perl /opt/arcane-imapsync-batch')
    destination_mount = ['--ro-bind', str(destination.parent), '/destination-credentials'] if destination.name == 'access-token' else [
        '--ro-bind', str(destination), '/destination-password']
    return ['/usr/bin/bwrap', '--unshare-all', '--die-with-parent', '--new-session',
            '--ro-bind', '/usr', '/usr', '--symlink', 'usr/bin', '/bin',
            '--symlink', 'usr/sbin', '/sbin', '--symlink', 'usr/lib', '/lib',
            '--symlink', 'usr/lib64', '/lib64', '--proc', '/proc', '--dev', '/dev',
            '--tmpfs', '/tmp', '--tmpfs', '/var/tmp',
            '--ro-bind', '/etc/ssl', '/etc/ssl', '--ro-bind', str(hosts_file), '/etc/hosts',
            '--ro-bind', '/etc/nsswitch.conf', '/etc/nsswitch.conf',
            '--ro-bind', str(run / 'imap0.sock'), '/relay0.sock',
            '--ro-bind', str(run / 'imap1.sock'), '/relay1.sock',
            '--ro-bind', str(run / 'source-credentials'), '/source-credentials',
            *destination_mount,
            *tools,
            '--uid', str(os.getuid()), '--gid', str(os.getgid()), '--cap-drop', 'ALL',
            '--clearenv', '--setenv', 'PATH', '/opt/arcane-tools:/usr/local/bin:/usr/bin:/bin',
            '--setenv', 'HOME', '/tmp', '--setenv', 'TMPDIR', '/var/tmp',
            '--setenv', 'LANG', 'C.UTF-8', '--chdir', '/tmp',
            '/bin/sh', '-ec', launcher, 'imapsync', *arguments]


def limits():
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    resource.setrlimit(resource.RLIMIT_AS, (384 * 1024 * 1024,) * 2)
    resource.setrlimit(resource.RLIMIT_CPU, (25200, 25200))


def run_local(name, run, command):
    parent = os.getppid()
    process = subprocess.Popen(command, stdin=subprocess.DEVNULL, start_new_session=True, preexec_fn=limits)
    record = process_identity(process.pid)
    if record is None:
        return process.wait()
    atomic_json(run / 'process.json', record)
    stopping = False

    def interrupt(signum, frame):
        nonlocal stopping
        stopping = True

    signal.signal(signal.SIGTERM, interrupt)
    signal.signal(signal.SIGINT, interrupt)
    deadline = time.monotonic() + 25200
    try:
        while process.poll() is None:
            if stopping or os.getppid() != parent or time.monotonic() >= deadline:
                return 1
            time.sleep(.1)
        return process.returncode
    finally:
        if not terminate(process):
            raise RuntimeError('Transfer process cleanup is incomplete.')
        if not group_alive(process.pid):
            (run / 'process.json').unlink(missing_ok=True)


def run_sidecar(name, run, destination, hosts, arguments):
    # Never reuse a request from another phase or retry an already claimed copy.
    for filename in ('request.json', 'claimed', 'result.json', 'stop'):
        (run / filename).unlink(missing_ok=True)
    heartbeat = run / 'client-heartbeat'
    heartbeat.touch(mode=0o600)
    atomic_json(run / 'request.json', {'name': name, 'destination': str(destination), 'hosts': hosts, 'arguments': arguments})
    parent = os.getppid()
    deadline = time.monotonic() + 25200
    offset = 0

    def forward_log():
        nonlocal offset
        log = run / 'transfer.log'
        if log.exists():
            with log.open('rb') as source:
                source.seek(offset)
                while chunk := source.read(65536):
                    offset += len(chunk)
                    sys.stdout.buffer.write(chunk)
                    sys.stdout.buffer.flush()

    try:
        while not (run / 'result.json').exists():
            forward_log()
            if os.getppid() != parent or time.monotonic() >= deadline:
                return 1
            heartbeat.touch()
            time.sleep(.2)
        result = json.loads((run / 'result.json').read_text())
        forward_log()
        return result['exit']
    finally:
        if not stop(name):
            raise RuntimeError('Transfer cleanup could not be confirmed.')


def main():
    action = sys.argv[1]
    if action == 'stop' and len(sys.argv) == 3:
        return 0 if stop(sys.argv[2]) else 1
    if action == 'cleanup-orphans' and len(sys.argv) == 2:
        cleanup_orphans()
        return 0
    if action == 'run' and len(sys.argv) >= 8:
        name, run_name, destination_name, *hosts = sys.argv[2:7]
        run, destination = pathlib.Path(run_name), pathlib.Path(destination_name)
        validate_run(name, run, destination, hosts)
        if backend() == 'native':
            return run_local(name, run, native_command(name, run, destination, hosts, sys.argv[7:]))
        return run_sidecar(name, run, destination, hosts, sys.argv[7:])
    return 2


if __name__ == '__main__':
    try:
        result = main()
        sys.exit(result if result >= 0 else 128 - result)
    except Exception:
        print('Isolated transfer runtime failed; no credential values were logged.', file=sys.stderr)
        sys.exit(1)
