#!/usr/bin/env python3
"""Isolated imapsync execution; native by default, Docker optional."""
import os
import pathlib
import re
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[1]
NAME = re.compile(r'arcane-imap-test-[A-Za-z0-9]{8}')


def backend():
    value = os.environ.get('ARCANE_WORKER_RUNTIME', os.environ.get('ARCANE_RUNTIME', 'native'))
    if value not in ('native', 'docker'):
        raise ValueError('Worker runtime must be native or docker.')
    return value


def valid_name(name):
    if not NAME.fullmatch(name):
        raise ValueError('Invalid isolated worker name.')
    return name


def stop(name):
    valid_name(name)
    if backend() == 'docker':
        removed = subprocess.run(['sudo', '-n', 'docker', 'rm', '-f', name], capture_output=True)
        if removed.returncode == 0:
            return True
        remaining = subprocess.run(['sudo', '-n', 'docker', 'ps', '-aq', '--filter', 'name=^/' + name + '$'], capture_output=True)
        return remaining.returncode == 0 and not remaining.stdout.strip()
    unit = name + '.service'
    properties = ['-p', 'LoadState', '-p', 'ActiveState', '-p', 'ControlGroup']
    state = subprocess.run(['systemctl', 'show', unit, *properties], capture_output=True, text=True)
    if 'LoadState=not-found' in state.stdout:
        return True
    if state.returncode != 0:
        return False
    subprocess.run(['sudo', '-n', 'systemctl', 'stop', unit], capture_output=True)
    state = subprocess.run(['systemctl', 'show', unit, *properties], capture_output=True, text=True)
    if 'LoadState=not-found' in state.stdout:
        return True
    values = dict(line.split('=', 1) for line in state.stdout.splitlines() if '=' in line)
    if state.returncode != 0 or values.get('ActiveState') not in ('inactive', 'failed'):
        return False
    group = values.get('ControlGroup', '')
    if group:
        path = pathlib.Path('/sys/fs/cgroup') / group.lstrip('/') / 'cgroup.procs'
        try:
            # A failed stop must not acknowledge cancellation with surviving tasks.
            return not path.read_text().strip()
        except FileNotFoundError:
            return True
        except OSError:
            return False
    return True


def cleanup_orphans():
    if backend() == 'docker':
        response = subprocess.run(['sudo', '-n', 'docker', 'ps', '-aq', '--filter',
                                   'label=arcane.mail-migrator.worker=true'], capture_output=True, text=True, check=True)
        for container in response.stdout.splitlines():
            subprocess.run(['sudo', '-n', 'docker', 'rm', '-f', container], check=True, stdout=subprocess.DEVNULL)
    else:
        response = subprocess.run(['systemctl', 'list-units', '--all', '--plain', '--no-legend',
                                   'arcane-imap-test-*.service'], capture_output=True, text=True, check=True)
        for line in response.stdout.splitlines():
            name = line.split()[0].removesuffix('.service')
            if not stop(name):
                raise RuntimeError('Isolated worker cleanup failed.')


def validate_run(name, run, destination, hosts):
    valid_name(name)
    if run.parent != pathlib.Path('/run/arcane-imap-secrets') or not re.fullmatch(r'relay\.[A-Za-z0-9]{8}', run.name):
        raise ValueError('Invalid private run directory.')
    if name != 'arcane-imap-test-' + run.name.split('.')[-1]:
        raise ValueError('Worker name does not match run directory.')
    if run.is_symlink() or run.stat().st_uid != os.getuid() or run.stat().st_mode & 0o777 != 0o700:
        raise ValueError('Unsafe private run directory.')
    # Normal and legacy staged credentials must both remain under the private root.
    if not destination.resolve().is_relative_to(run.parent) or destination.is_symlink():
        raise ValueError('Invalid destination credential path.')
    if destination.stat().st_uid != os.getuid() or destination.stat().st_mode & 0o777 != 0o600:
        raise ValueError('Unsafe destination credential file.')
    if any(not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9.-]+[A-Za-z0-9]', host) for host in hosts):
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
    command = ['sudo', '-n', 'systemd-run', '--quiet', '--wait', '--pipe', '--collect',
               '--service-type=exec', '--unit=' + name,
               '--property=User=' + str(os.getuid()), '--property=Group=' + str(os.getgid()),
               '--property=NoNewPrivileges=yes',
               '--property=KillMode=control-group', '--property=TimeoutStopSec=5',
               '--property=RuntimeMaxSec=25200', '--property=TasksMax=48',
               '--property=MemoryMax=384M', '--property=MemorySwapMax=0',
               '--property=CPUQuota=100%',
               '/usr/bin/bwrap', '--unshare-all', '--die-with-parent', '--new-session',
               '--ro-bind', '/usr', '/usr', '--symlink', 'usr/bin', '/bin',
               '--symlink', 'usr/sbin', '/sbin', '--symlink', 'usr/lib', '/lib',
               '--symlink', 'usr/lib64', '/lib64',
               '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp', '--tmpfs', '/var/tmp',
               '--ro-bind', '/etc/ssl', '/etc/ssl', '--ro-bind', str(hosts_file), '/etc/hosts',
               '--ro-bind', '/etc/nsswitch.conf', '/etc/nsswitch.conf',
               '--ro-bind', str(run / 'imap0.sock'), '/relay0.sock',
               '--ro-bind', str(run / 'imap1.sock'), '/relay1.sock',
               '--ro-bind', str(run / 'source-credentials'), '/source-credentials',
               '--ro-bind', str(destination), '/destination-password',
               '--uid', str(os.getuid()), '--gid', str(os.getgid()), '--cap-drop', 'ALL',
               '--clearenv', '--setenv', 'PATH', '/usr/local/bin:/usr/bin:/bin',
               '--setenv', 'HOME', '/tmp', '--setenv', 'TMPDIR', '/var/tmp',
               '--setenv', 'LANG', 'C.UTF-8', '--chdir', '/tmp',
               '/bin/sh', '-ec', RELAY_COMMAND, 'imapsync', *arguments]
    return command


def docker_command(name, run, destination, hosts, arguments):
    image = subprocess.check_output(['sudo', '-n', 'docker', 'image', 'inspect', '--format', '{{.Id}}',
                                     'arcane-imap-worker:2.326'], text=True).strip()
    return ['sudo', '-n', 'docker', 'run', '--rm', '--name', name,
            '--label', 'arcane.mail-migrator.worker=true', '--init', '--network', 'none',
            '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--user', f'{os.getuid()}:{os.getgid()}', '--pids-limit', '48', '--memory', '384m',
            '--cpus', '1', '--log-driver', 'none',
            '--add-host', hosts[0] + ':127.0.0.1', '--add-host', hosts[1] + ':127.0.0.1',
            '--tmpfs', f'/var/tmp:rw,noexec,nosuid,nodev,uid={os.getuid()},gid={os.getgid()},mode=0700,size=64m',
            '--mount', f'type=bind,src={run}/imap0.sock,dst=/relay0.sock,readonly',
            '--mount', f'type=bind,src={run}/imap1.sock,dst=/relay1.sock,readonly',
            '--mount', f'type=bind,src={run}/source-credentials,dst=/source-credentials,readonly',
            '--mount', f'type=bind,src={destination},dst=/destination-password,readonly',
            '--entrypoint', '/bin/sh', image, '-ec', RELAY_COMMAND, 'imapsync', *arguments]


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
        builder = native_command if backend() == 'native' else docker_command
        command = builder(name, run, destination, hosts, sys.argv[7:])
        os.execvp(command[0], command)
    return 2


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception:
        print('Isolated worker runtime failed; no credential values were logged.', file=sys.stderr)
        sys.exit(1)
