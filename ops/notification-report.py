#!/usr/bin/env python3
"""Report migration dispatcher health without service transcripts or secrets."""
import json
import os
import pathlib
import subprocess


def dispatcher_health(output, require_queue=False):
    status = {}
    for block in output.strip().split('\n\n'):
        values = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        if 'Id' in values:
            status[values['Id']] = values
    result = {
        'dispatcher_failed': status.get('arcane-imap-test.service', {}).get('Result', '') not in ('', 'success'),
        'dispatcher_disabled': status.get('arcane-imap-test.timer', {}).get('ActiveState') != 'active',
    }
    if require_queue:
        queue = status.get('arcane-mail-queue.service', {})
        result['dispatcher_disabled'] |= queue.get('ActiveState') != 'active'
        result['dispatcher_failed'] |= queue.get('Result', '') not in ('', 'success')
    return result


def main():
    response = subprocess.run([
        'systemctl', 'show', 'arcane-imap-test.service', 'arcane-imap-test.timer',
        'arcane-mail-queue.service',
        '-p', 'Id', '-p', 'ActiveState', '-p', 'Result',
    ], capture_output=True, text=True, timeout=10, check=True)
    native = os.environ.get('ARCANE_RUNTIME', 'native') == 'native'
    health = dispatcher_health(response.stdout, require_queue=native)
    if native:
        root = pathlib.Path(__file__).resolve().parents[1]
        queued = subprocess.run(['bash', str(root / 'bin/console'), 'migrator:queue-health'],
                                cwd=root, capture_output=True, timeout=20)
        health['dispatcher_failed'] |= queued.returncode != 0
    print(json.dumps(health))


if __name__ == '__main__':
    main()
