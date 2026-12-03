#!/usr/bin/env python3
"""Run the built Compose package with fixture secrets, temporary volumes and a free port."""
import json
import pathlib
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[1]


def main():
    config = json.loads(subprocess.check_output(['docker', 'compose', '-f', str(ROOT / 'compose.yaml'),
                                                'config', '--no-env-resolution', '--format', 'json'],
                                               cwd=ROOT, text=True))
    transfer_image = config['name'] + '-transfer'
    project = 'arcane-fixture-' + uuid.uuid4().hex[:8]
    config['name'] = project
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    fixture = {'APP_ENV': 'testing', 'APP_DEBUG': 'false',
               'APP_KEY': 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
               'APP_URL': 'http://localhost:' + str(port), 'DB_DATABASE': '/var/lib/migrator/database.sqlite',
               'SESSION_DRIVER': 'file', 'SESSION_SECURE_COOKIE': 'false', 'LOG_CHANNEL': 'stderr'}
    for name, service in config['services'].items():
        service.pop('build', None)
        service.pop('env_file', None)
        assert all(mount.get('type') == 'volume' for mount in service.get('volumes', [])), 'Fixture refuses host bind mounts.'
        if name != 'transfer':
            runtime = {key: value for key, value in service.get('environment', {}).items()
                       if key.startswith('ARCANE_') or key == 'HOME'}
            service['environment'] = fixture | runtime
        if name == 'app':
            service['ports'] = [{'target': 80, 'published': str(port), 'host_ip': '127.0.0.1', 'protocol': 'tcp'}]
        if name == 'transfer':
            service['image'] = transfer_image
    for kind in ('volumes', 'networks'):
        for entry in config.get(kind, {}).values():
            assert not entry.get('external'), 'Fixture refuses external resources.'
            entry.pop('name', None)
    with tempfile.TemporaryDirectory(prefix='arcane-compose-fixture-') as temporary:
        specification = pathlib.Path(temporary) / 'compose.json'
        specification.write_text(json.dumps(config))
        specification.chmod(0o600)
        prefix = ['docker', 'compose', '-f', str(specification)]

        def compose(*arguments, timeout=120):
            return subprocess.check_output([*prefix, *arguments], cwd=ROOT, text=True, timeout=timeout)

        try:
            compose('run', '--rm', '--no-deps', '--user', 'www-data', 'app', 'php', 'artisan', 'migrate', '--force')
            compose('up', '-d', '--no-build')
            origin = f'http://127.0.0.1:{port}'
            headers = {'Host': f'localhost:{port}'}
            readiness = urllib.request.Request(origin + '/ready', headers=headers)
            deadline = time.monotonic() + 75
            while time.monotonic() < deadline:
                try:
                    with urllib.request.urlopen(readiness, timeout=5) as response:
                        assert json.load(response) == {'status': 'ready'}
                        break
                except urllib.error.HTTPError as error:
                    if error.code != 503:
                        raise
                    error.close()
                except urllib.error.URLError:
                    pass
                time.sleep(1)
            else:
                raise AssertionError('Packaged Laravel runtime did not become healthy.')
            with urllib.request.urlopen(urllib.request.Request(origin + '/up', headers=headers), timeout=5) as response:
                assert response.status == 200
            print('Docker distribution: web, scheduler and Laravel queue passed.', flush=True)
            print(compose('exec', '-T', '-u', 'www-data', 'queue', 'python3', 'tests/native_worker_smoke.py',
                          '--runtime', 'sidecar'), end='', flush=True)
        finally:
            compose('down', '--volumes', '--remove-orphans')
        print('Docker distribution: graceful shutdown and disposable-volume cleanup passed.', flush=True)


if __name__ == '__main__':
    main()
