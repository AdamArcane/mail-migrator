#!/usr/bin/env python3
"""Explicit host integration check. Uses local fixtures only; requires sudo/systemd."""
import importlib.util
import argparse
import fcntl
import os
import pathlib
import shutil
import socket
import ssl
import subprocess
import threading

ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('runtime', ROOT / 'worker/runtime.py')
runtime = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--runtime', choices=('native', 'docker'), default='native')
    selected = parser.parse_args().runtime
    os.environ['ARCANE_WORKER_RUNTIME'] = selected
    lock = open('/run/arcane-imap-secrets/worker.lock', 'a')
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    run = pathlib.Path(subprocess.check_output(
        ['mktemp', '-d', '/run/arcane-imap-secrets/relay.XXXXXXXX'], text=True).strip())
    run.chmod(0o700)
    name = 'arcane-imap-test-' + run.name.split('.')[-1]
    done = threading.Event()
    servers, threads, logins = [], [], []
    try:
        credentials = run / 'source-credentials'
        credentials.mkdir(mode=0o700)
        destination = run / 'destination'
        for path in (credentials / 'password', destination):
            path.write_text('fixture-only-password\n')
            path.chmod(0o600)
        certificate, key = credentials / 'ca.pem', run / 'key.pem'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
                        '-keyout', str(key), '-out', str(certificate), '-days', '1',
                        '-subj', '/CN=source.example.test', '-addext',
                        'subjectAltName=DNS:source.example.test,DNS:destination.example.test'],
                       check=True, capture_output=True)
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(certificate, key)

        def serve(server, index):
            while not done.is_set():
                try:
                    connection, _ = server.accept()
                except socket.timeout:
                    continue
                except OSError:
                    return
                try:
                    with context.wrap_socket(connection, server_side=True) as connection:
                        connection.settimeout(5)
                        stream = connection.makefile('rwb', buffering=0)
                        stream.write(b'* OK Local IMAP fixture\r\n')
                        while line := stream.readline():
                            parts = line.split()
                            if len(parts) < 2:
                                break
                            tag, command = parts[0], parts[1].upper()
                            if command == b'CAPABILITY':
                                stream.write(b'* CAPABILITY IMAP4rev1\r\n')
                            elif command == b'LOGIN':
                                logins.append(index)
                            elif command == b'LOGOUT':
                                stream.write(b'* BYE fixture complete\r\n' + tag + b' OK logout\r\n')
                                break
                            stream.write(tag + b' OK fixture\r\n')
                except (OSError, ssl.SSLError):
                    connection.close()

        for index in (0, 1):
            server = socket.socket(socket.AF_UNIX)
            server.bind(str(run / f'imap{index}.sock'))
            server.listen(4)
            server.settimeout(.2)
            servers.append(server)
            thread = threading.Thread(target=serve, args=(server, index), daemon=True)
            thread.start()
            threads.append(thread)
        hosts = ['source.example.test', 'destination.example.test']
        arguments = ['--justlogin', '--nolog', '--noreleasecheck', '--nosslcheck']
        for side, host, port, password in ((1, hosts[0], 1993, '/source-credentials/password'),
                                           (2, hosts[1], 2993, '/destination-password')):
            arguments += [f'--host{side}', host, f'--port{side}', str(port), f'--user{side}', 'fixture',
                          f'--passfile{side}', password, f'--ssl{side}']
            for value in ('SSL_verify_mode=1', 'SSL_verifycn_scheme=imap',
                          'SSL_verifycn_name=' + host, 'SSL_hostname=' + host,
                          'SSL_ca_file=/source-credentials/ca.pem'):
                arguments += [f'--sslargs{side}', value]
        runtime.validate_run(name, run, destination, hosts)
        builder = runtime.native_command if selected == 'native' else runtime.docker_command
        command = builder(name, run, destination, hosts, arguments)
        response = subprocess.run(command, capture_output=True, text=True, timeout=30)
        if response.returncode != 0 or sorted(logins) != [0, 1]:
            raise AssertionError('Sandboxed IMAP login fixture failed: ' + response.stdout[-600:] + response.stderr[-600:])
        print(selected.capitalize() + ' sandbox: certificate-verified IMAP login through both private relays passed.')
        if selected == 'docker':
            return

        # Verify the worker cannot see app secrets or reach host network routes.
        command = runtime.native_command(name, run, destination, hosts, [])
        index = command.index('/bin/sh')
        probe = '''import os,pathlib,socket
assert os.getuid() != 0
assert not pathlib.Path('/home/deploy/arcane-mail-migrator/.env').exists()
assert not pathlib.Path('/var/lib/migrator/database.sqlite').exists()
assert len(pathlib.Path('/proc/net/route').read_text().splitlines()) == 1
assert pathlib.Path('/source-credentials/password').read_text().strip() == 'fixture-only-password'
try:
 pathlib.Path('/usr/native-write-probe').write_text('x')
except OSError:
 pass
else:
 raise AssertionError('System filesystem was writable')
print('Native sandbox: unprivileged, filesystem isolation and network isolation passed.')
'''
        response = subprocess.run(command[:index] + ['/usr/bin/python3', '-c', probe],
                                  capture_output=True, text=True, timeout=15)
        assert response.returncode == 0, response.stderr
        print(response.stdout.strip())

        # Verify stopping a worker kills its entire cgroup, not just the launcher.
        response = subprocess.Popen(command[:index] + ['/bin/sh', '-c', 'sleep 60 & wait'],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            import time
            for _ in range(50):
                state = subprocess.run(['systemctl', 'is-active', name + '.service'], capture_output=True)
                if state.returncode == 0:
                    break
                if response.poll() is not None:
                    raise AssertionError('Worker exited before cancellation test.')
                time.sleep(.1)
            assert runtime.stop(name)
            response.wait(timeout=10)
            assert runtime.stop(name), 'Stopping an already removed unit must be idempotent.'
        finally:
            runtime.stop(name)
            if response.poll() is None:
                response.kill()
                response.wait()
        print('Native sandbox: worker and descendant cancellation passed.')
    finally:
        runtime.stop(name)
        done.set()
        for server in servers:
            server.close()
        for thread in threads:
            thread.join(timeout=2)
        shutil.rmtree(run)
        lock.close()


if __name__ == '__main__':
    main()
