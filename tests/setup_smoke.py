#!/usr/bin/env python3
"""Install/bootstrap a disposable checkout; never install OS packages or use real data."""
import hashlib
import os
import pathlib
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[1]


def main():
    with tempfile.TemporaryDirectory(prefix='arcane-setup-fixture-') as temporary:
        checkout = pathlib.Path(temporary) / 'app'

        def ignore(directory, names):
            excluded = {'.git', '__pycache__', '.phpunit.cache', '.phpunit.result.cache'}
            excluded |= {name for name in names if '.sqlite' in name}
            if pathlib.Path(directory) == ROOT / 'worker':
                excluded.add('mailboxes.local')
            if pathlib.Path(directory) == ROOT:
                excluded |= {'vendor', 'storage', '.env'}
                excluded |= {name for name in names if name.startswith('.env.') and name != '.env.example'}
            return excluded & set(names)

        shutil.copytree(ROOT, checkout, ignore=ignore)
        shutil.copytree(ROOT / 'vendor', checkout / 'vendor')
        # Copying dependencies, not symlinking/hardlinking, isolates Composer writes.
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        env = {key: value for key, value in os.environ.items()
               if not key.startswith(('APP_', 'DB_', 'LARAVEL_', 'ARCANE_', 'MIGRATOR_'))}

        def run(*arguments, success=True):
            result = subprocess.run(arguments, cwd=checkout, env=env, capture_output=True, text=True, timeout=120)
            if success:
                assert result.returncode == 0, result.stdout + result.stderr
            else:
                assert result.returncode != 0, 'Setup unexpectedly succeeded.'
            return result

        try:
            run('bash', 'setup.sh', '--skip-system', '--port=' + str(port))
            configuration = (checkout / '.env').read_bytes()
            assert b'APP_KEY="base64:' in configuration
            assert (checkout / '.env').stat().st_mode & 0o777 == 0o600
            database = checkout / 'database/database.sqlite'
            assert database.stat().st_mode & 0o777 == 0o600
            assert urllib.request.urlopen(f'http://localhost:{port}/up').status == 200
            with sqlite3.connect(database) as db:
                db.execute('CREATE TABLE setup_preservation_fixture (value TEXT)')
                db.execute('INSERT INTO setup_preservation_fixture VALUES (?)', ('private-fixture-data',))
            credentials = checkout / 'worker/mailboxes.local'
            credentials.write_text('fixture-only-configuration\n')
            credentials.chmod(0o600)
            result = run('bash', 'setup.sh', '--skip-system', '--port=' + str(port))
            assert 'already running' in result.stdout
            assert (checkout / '.env').read_bytes() == configuration
            print('Setup: fresh bootstrap, background startup and running-instance preservation passed.', flush=True)
        finally:
            run('php', 'artisan', 'migrator:dev', 'stop')
            for _ in range(100):
                status = subprocess.run(['php', 'artisan', 'migrator:dev', 'status'], cwd=checkout, env=env, capture_output=True)
                if status.returncode != 0:
                    break
                time.sleep(.1)
            else:
                raise AssertionError('Fixture runtime did not stop.')

        run('bash', 'setup.sh', '--skip-system', '--no-start', '--port=' + str(port))
        assert (checkout / '.env').read_bytes() == configuration
        assert credentials.read_text() == 'fixture-only-configuration\n'
        with sqlite3.connect(database) as db:
            assert db.execute('SELECT value FROM setup_preservation_fixture').fetchone()[0] == 'private-fixture-data'
            db.execute('DELETE FROM migrations WHERE id = (SELECT MIN(id) FROM migrations)')
        before = hashlib.sha256(database.read_bytes()).digest()
        run('php', 'ops/setup.php', str(port), success=False)
        assert hashlib.sha256(database.read_bytes()).digest() == before
        assert (checkout / '.env').read_bytes() == configuration
        print('Setup: existing keys, config and records preserved; pending migrations refused without writes.', flush=True)

        database.rename(checkout / 'database/saved.sqlite')
        run('php', 'ops/setup.php', str(port), success=False)
        assert not database.exists(), 'Setup silently substituted a missing database.'
        (checkout / 'database/saved.sqlite').rename(database)
        (checkout / '.env').rename(checkout / 'saved.env')
        run('php', 'ops/setup.php', str(port), success=False)
        assert not (checkout / '.env').exists(), 'Setup generated a replacement key for an existing database.'
        (checkout / 'saved.env').rename(checkout / '.env')
        print('Setup: missing database and missing matching key/config fail safely.', flush=True)
        tool = checkout / 'third_party/imapsync/imapsync'
        with tool.open('ab') as output:
            output.write(b'\n')
        result = run('bash', 'setup.sh', '--skip-system', '--no-start', success=False)
        assert 'checksum mismatch' in result.stderr
        assert (checkout / '.env').read_bytes() == configuration
        assert hashlib.sha256(database.read_bytes()).digest() == before
        print('Setup: modified bundled executable is rejected before execution.', flush=True)


if __name__ == '__main__':
    main()
