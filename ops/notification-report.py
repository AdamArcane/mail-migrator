#!/usr/bin/env python3
"""Report migration dispatcher health without service transcripts or secrets."""
import json
import subprocess


def dispatcher_health(output):
    status = {}
    for block in output.strip().split('\n\n'):
        values = dict(line.split('=', 1) for line in block.splitlines() if '=' in line)
        if 'Id' in values:
            status[values['Id']] = values
    return {
        'dispatcher_failed': status.get('arcane-imap-test.service', {}).get('Result', '') not in ('', 'success'),
        'dispatcher_disabled': status.get('arcane-imap-test.timer', {}).get('ActiveState') != 'active',
    }


def main():
    response = subprocess.run([
        'systemctl', 'show', 'arcane-imap-test.service', 'arcane-imap-test.timer',
        '-p', 'Id', '-p', 'ActiveState', '-p', 'Result',
    ], capture_output=True, text=True, timeout=10, check=True)
    print(json.dumps(dispatcher_health(response.stdout)))


if __name__ == '__main__':
    main()
