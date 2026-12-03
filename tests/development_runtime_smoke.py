#!/usr/bin/env python3
"""Exercise the one-command runtime against a disposable database and storage tree."""
import http.client
import json
import os
import pathlib
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[1]


def main():
    with tempfile.TemporaryDirectory(prefix='arcane-dev-smoke-') as temporary:
        directory = pathlib.Path(temporary)
        for part in ('framework/views', 'framework/sessions', 'framework/cache/data', 'logs'):
            (directory / part).mkdir(parents=True, exist_ok=True)
        database = directory / 'database.sqlite'
        database.touch()
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        environment = dict(os.environ, LARAVEL_STORAGE_PATH=temporary, DB_DATABASE=str(database),
                           ARCANE_WORKER_ROOT=str(directory / 'worker'), APP_ENV='testing',
                           APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                           APP_URL=f'http://127.0.0.1:{port}')

        def artisan(*arguments, check=True):
            result = subprocess.run(['php', 'artisan', *arguments], cwd=ROOT, env=environment,
                                    capture_output=True, text=True, timeout=20)
            if check and result.returncode:
                log = directory / 'logs/dev.log'
                raise AssertionError('Fixture command failed: ' + result.stdout + result.stderr +
                                     (log.read_text()[-1500:] if log.exists() else ''))
            return result

        artisan('migrate', '--force')
        try:
            artisan('migrator:dev', '--background', '--port=' + str(port))
            assert artisan('migrator:dev', 'status').returncode == 0
            duplicate = artisan('migrator:dev', '--port=' + str(port), check=False)
            assert duplicate.returncode != 0, 'Duplicate runtime was allowed.'
            assert urllib.request.urlopen(f'http://127.0.0.1:{port}/up').status == 200
            print('Development runtime: web startup and duplicate-start protection passed.', flush=True)
            connection = http.client.HTTPConnection('127.0.0.1', port, timeout=5)
            try:
                for path, allows_stripe in (('/operator/settings/billing?checkout=returned', True), ('/operator/login', False)):
                    connection.request('GET', path)
                    response = connection.getresponse()
                    policy = response.getheader('Content-Security-Policy', '')
                    assert ('https://checkout.stripe.com' in policy) == allows_stripe, policy
                    response.read()
            finally:
                connection.close()
            initial = (directory / 'framework/runtime/scheduler.heartbeat').stat().st_mtime
            deadline = time.monotonic() + 75
            while time.monotonic() < deadline:
                health = json.loads(artisan('migrator:runtime-health').stdout)
                progressed = (directory / 'framework/runtime/scheduler.heartbeat').stat().st_mtime > initial
                if progressed and health == {'dispatcher_failed': False, 'dispatcher_disabled': False}:
                    break
                time.sleep(1)
            else:
                worker_log = directory / 'logs/dev-workers.log'
                detail = worker_log.read_text()[-2500:] if worker_log.exists() else 'No worker log.'
                raise AssertionError('Laravel runtime unhealthy: ' + repr(health) + '\n' + detail)
            with sqlite3.connect(database) as db:
                assert db.execute('SELECT COUNT(*) FROM migration_requests').fetchone()[0] == 0
                assert db.execute('SELECT COUNT(*) FROM failed_jobs').fetchone()[0] == 0
            with urllib.request.urlopen(f'http://127.0.0.1:{port}/ready', timeout=5) as response:
                assert json.load(response) == {'status': 'ready'}
            print('Development runtime: Laravel scheduling, dispatch and queue processing passed.', flush=True)
            previous = json.loads((directory / 'framework/runtime/development.json').read_text())['pid']
            artisan('migrator:dev', 'restart', '--background', '--port=' + str(port))
            current = json.loads((directory / 'framework/runtime/development.json').read_text())['pid']
            assert current != previous
            assert urllib.request.urlopen(f'http://127.0.0.1:{port}/up').status == 200
            print('Development runtime: restart passed.', flush=True)
        finally:
            artisan('migrator:dev', 'stop')
            for _ in range(100):
                if artisan('migrator:dev', 'status', check=False).returncode != 0:
                    break
                time.sleep(.1)
            else:
                raise AssertionError('Development runtime failed to stop.')
        with socket.socket() as probe:
            assert probe.connect_ex(('127.0.0.1', port)) != 0, 'Web server survived runtime shutdown.'
        print('Development runtime: managed shutdown passed.', flush=True)


if __name__ == '__main__':
    main()
