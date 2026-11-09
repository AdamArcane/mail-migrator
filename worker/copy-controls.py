#!/usr/bin/env python3
"""Turn the approved copy scope into bounded imapsync arguments."""
import datetime
import json
import sys


def arguments(scope, plan=None):
    folders = scope['folders']
    mapping = ({row['source']: row['target'] for row in plan['paths']}
               if plan is not None else scope.get('folder_mapping', {}))
    args = []
    if plan is not None:
        args.extend(['--sep2', plan['separator']])
    for folder in folders:
        args.append('--folder=' + folder)
        if folder in mapping:
            args.extend(['--f1f2', folder + '=' + mapping[folder]])
    search = []
    if scope.get('date_from'):
        date = datetime.date.fromisoformat(scope['date_from'])
        search.extend(['SINCE', date.strftime('%d-%b-%Y')])
    if scope.get('date_through'):
        date = datetime.date.fromisoformat(scope['date_through']) + datetime.timedelta(days=1)
        search.extend(['BEFORE', date.strftime('%d-%b-%Y')])
    if search:
        args.extend(['--search', ' '.join(search)])
    if scope.get('gmail_labels', 'folders') == 'skip_duplicates':
        args.append('--skipcrossduplicates')
    return folders, args


if __name__ == '__main__':
    plan = None
    if len(sys.argv) == 2:
        with open(sys.argv[1]) as plan_file:
            plan = json.load(plan_file)
    folders, args = arguments(json.load(sys.stdin), plan)
    for item in [str(len(folders)), *args]:
        sys.stdout.buffer.write(item.encode() + b'\0')
