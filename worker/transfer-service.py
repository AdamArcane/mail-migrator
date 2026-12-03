#!/usr/bin/env python3
"""Container-only transfer executor: no database, app keys, public ports or Docker API."""
import fcntl
import json
import os
import pathlib
import re
import signal
import subprocess
import time

import runtime

stopping = False


def interrupt(signum, frame):
    global stopping
    stopping = True


def command_for(run, destination, arguments):
    # Keep TLS's explicit hostname checks while connecting only to private relays.
    arguments = list(arguments)
    batched = arguments[:1] == [runtime.BATCH_COPY]
    if batched:
        arguments.pop(0)
    for side in (1, 2):
        option = '--host' + str(side)
        arguments[arguments.index(option) + 1] = '127.0.0.1'
    replacements = {
        '/source-credentials/': str(run / 'source-credentials') + '/',
        ('/destination-credentials/access-token' if destination.name == 'access-token' else '/destination-password'): str(destination),
    }
    for index, value in enumerate(arguments):
        for old, new in replacements.items():
            if value.startswith(old):
                arguments[index] = new + value[len(old):]
            elif value.startswith('SSL_ca_file=' + old):
                arguments[index] = 'SSL_ca_file=' + new + value[len('SSL_ca_file=' + old):]
    shell = '''
socat TCP4-LISTEN:1993,bind=127.0.0.1,reuseaddr,fork UNIX-CONNECT:"$1/imap0.sock" &
socat TCP4-LISTEN:2993,bind=127.0.0.1,reuseaddr,fork UNIX-CONNECT:"$1/imap1.sock" &
shift
sleep .3
exec imapsync "$@"
'''
    if batched:
        shell = shell.replace('exec imapsync', 'exec /usr/bin/perl /opt/arcane/imapsync-batch')
    return ['/bin/sh', '-ec', shell, 'imapsync', str(run), *arguments]


def execute(run, request):
    destination = pathlib.Path(request['destination'])
    runtime.validate_run(request['name'], run, destination, request['hosts'])
    arguments = request['arguments']
    if not isinstance(arguments, list) or len(arguments) > 2000 or any(not isinstance(a, str) or '\x00' in a for a in arguments):
        raise ValueError('Invalid transfer arguments.')
    # Reject executable hooks and all flags outside the application's transfer contract.
    valued = {'--host1', '--host2', '--port1', '--port2', '--user1', '--user2', '--passfile1', '--passfile2',
              '--oauthaccesstoken1', '--oauthaccesstoken2', '--sslargs1', '--sslargs2', '--exitwhenover', '--f1f2', '--search', '--sep2'}
    flags = {'--ssl1', '--ssl2', '--tls1', '--tls2', '--noautomap', '--noexpunge1', '--noexpunge2', '--noresyncflags',
             '--nolog', '--noreleasecheck', '--nosslcheck', '--justlogin', '--justfolderlists', '--dry', '--skipcrossduplicates', '--debuglist'}
    index = int(arguments[:1] == [runtime.BATCH_COPY])
    while index < len(arguments):
        value = arguments[index]
        if value in valued:
            if index + 1 >= len(arguments):
                raise ValueError('Missing transfer option value.')
            index += 2
        elif value in flags or value.startswith('--folder='):
            index += 1
        else:
            raise ValueError('Unsupported transfer option.')
    (run / 'claimed').touch(mode=0o600)
    heartbeat = run / 'client-heartbeat'
    with (run / 'transfer.log').open('wb') as output:
        process = subprocess.Popen(command_for(run, destination, arguments), cwd='/var/tmp',
                                   stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.STDOUT,
                                   start_new_session=True)
        exit_code = 1
        deadline = time.monotonic() + 25200
        try:
            while process.poll() is None:
                if stopping or (run / 'stop').exists() or time.time() - heartbeat.stat().st_mtime > 10 or time.monotonic() >= deadline:
                    break
                time.sleep(.1)
            else:
                exit_code = process.returncode
        finally:
            if not runtime.terminate(process):
                # Exit the container rather than acknowledge an uncertain stop.
                # A fresh container may mark the old claim interrupted afterward.
                raise SystemExit(1)
    # Publish completion only after the process group and relay children are gone.
    runtime.atomic_json(run / 'result.json', {'exit': exit_code})


def main():
    root = runtime.secret_root()
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    lock = (root / 'executor.lock').open('a')
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    signal.signal(signal.SIGTERM, interrupt)
    signal.signal(signal.SIGINT, interrupt)
    while not stopping:
        for run in root.glob('relay.*'):
            if not re.fullmatch(r'relay\.[A-Za-z0-9]{8}', run.name) or run.is_symlink():
                continue
            request_file = run / 'request.json'
            if not request_file.exists() or (run / 'result.json').exists():
                continue
            try:
                if (run / 'claimed').exists() or time.time() - (run / 'client-heartbeat').stat().st_mtime > 10:
                    # Container restarts never replay a previously claimed transfer.
                    runtime.atomic_json(run / 'result.json', {'exit': 1})
                    continue
                execute(run, json.loads(request_file.read_text()))
            except Exception:
                runtime.atomic_json(run / 'result.json', {'exit': 1})
        time.sleep(.1)


if __name__ == '__main__':
    main()
