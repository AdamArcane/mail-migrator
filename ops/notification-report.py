#!/usr/bin/env python3
"""Emit fixed health flags only, without credentials or service transcripts."""
import json
import os
import pathlib
import re
import subprocess
import time


def backup_health(root, now):
    backups = []
    if root.is_dir():
        backups = [p for p in root.iterdir() if p.is_dir() and not p.is_symlink()
                   and re.fullmatch(r'backup-\d{8}T\d{6}Z-[a-f0-9]{8}', p.name)
                   and (p / 'complete').is_file()]
    newest = max(((p / 'complete').stat().st_mtime for p in backups), default=0)
    verified = []
    for backup in backups:
        try:
            report = json.loads((backup / 'restore-verified.json').read_text())
            if report['result'] == 'success' and isinstance(report['checked_at'], (int, float)):
                verified.append(report['checked_at'])
        except (OSError, ValueError, KeyError, TypeError):
            pass
    return {'backup_stale': now - newest > 36 * 3600,
            'restore_stale': now - max(verified, default=0) > 8 * 86400}


def main():
    units = ['arcane-imap-test.service', 'arcane-mail-backup.service', 'arcane-mail-restore-check.service',
             'arcane-imap-test.timer', 'arcane-mail-backup.timer', 'arcane-mail-restore-check.timer']
    response = subprocess.run(['systemctl', 'show', *units, '-p', 'Id', '-p', 'ActiveState', '-p', 'Result'],
                              capture_output=True, text=True, timeout=10, check=True)
    status = {}
    for block in response.stdout.strip().split('\n\n'):
        values = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        if 'Id' in values:
            status[values['Id']] = values
    report = {}
    for label, stem in [('dispatcher', 'arcane-imap-test'), ('backup', 'arcane-mail-backup'), ('restore', 'arcane-mail-restore-check')]:
        report[label + '_failed'] = status.get(stem + '.service', {}).get('Result', '') not in ('', 'success')
        report[label + '_disabled'] = status.get(stem + '.timer', {}).get('ActiveState') != 'active'
    root = pathlib.Path(os.environ.get('ARCANE_BACKUP_ROOT', str(pathlib.Path.home() / '.local/share/arcane-mail-backups')))
    report.update(backup_health(root, time.time()))
    print(json.dumps(report))


if __name__ == '__main__':
    main()
