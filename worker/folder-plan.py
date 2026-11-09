#!/usr/bin/env python3
"""Resolve exact copy targets from the pinned imapsync folder discovery output."""
import base64
import json
import re
import sys
from pathlib import Path


class DuplicateTarget(ValueError):
    pass


def layout(log, side):
    prefix = f'Host{side}: separator and prefix: '
    rows = [line[len(prefix):] for line in log if line.startswith(prefix)]
    if len(rows) != 1:
        raise ValueError('Missing folder layout')
    match = re.fullmatch(r'\[([!-~])\]\[([ -~]*)\]', rows[0])
    if not match:
        raise ValueError('Unsupported folder layout')
    sep, namespace = match.groups()
    if f'Host{side}: separator given by NAMESPACE: [{sep}]' in log:
        return sep, namespace

    # Without NAMESPACE, use the LIST delimiter instead of the heuristic based
    # on folder names. An Inbox-only mailbox may still use a dot hierarchy.
    heading = f'Host{side}: folders list (first the raw imap format then the [X] = [Y]):'
    start = log.index(heading) + 1
    delimiters = set()
    for line in log[start:]:
        if line.startswith(('Host1:', 'Host2:')):
            break
        match = re.match(r'^\* LIST \([^)]*\) (NIL|"(?:[^"\\]|\\.)*") ', line, re.I)
        if match:
            delimiters.add(match[1])
    if len(delimiters) != 1 or 'NIL' in delimiters:
        raise ValueError('Unsupported or unknown folder hierarchy')
    delimiter = json.loads(delimiters.pop())
    if not re.fullmatch(r'[!-~]', delimiter):
        raise ValueError('Unsupported separator')
    return delimiter, namespace


def wire_name(value):
    def encode(match):
        data = base64.b64encode(match[0].encode('utf-16-be')).decode().rstrip('=').replace('/', ',')
        return '&' + data + '-'

    return re.sub(r'[^ -~]+', encode, value.replace('&', '&-'))


def valid_target(value):
    return bool(value) and value != '0' and len(value.encode()) <= 8192 and not re.search(r'[\x00-\x1f\x7f]', value)


def resolve(scope, log, previous=None):
    source_sep, source_prefix = layout(log, 1)
    sep, namespace = layout(log, 2)
    if previous is not None:
        if (sep, namespace) != (previous['separator'], previous['namespace']):
            raise ValueError('Destination layout changed')
        return previous

    editor = scope['folder_tree']
    root = editor['root']
    overrides = {row['source']: row for row in editor['overrides']}
    legacy = scope.get('folder_mapping', {})
    inbox_case = {match[1]: match[2] for line in log
                  if (match := re.match(r'^(?:INBOX Inbox|Inbox INBOX) so (\w+) -> (\w+) mapping', line))}
    targets = set()
    paths = []
    for source in scope['folders']:
        override = overrides.get(source)
        relative = source.removeprefix(source_prefix) or 'INBOX'
        if override and override['exact']:
            target = override['path']
        elif not root and not override and source in legacy:
            target = legacy[source]
        elif not root and not override and relative.upper() == 'INBOX':
            target = inbox_case.get(relative, relative)
        else:
            pieces = root.split('/') if root else []
            if override:
                pieces += override['path'].split('/')
                pieces = [wire_name(part) for part in pieces]
            else:
                pieces = [wire_name(part) for part in pieces] + relative.split(source_sep)
            if any(not part or sep in part for part in pieces):
                raise ValueError('A folder segment contains the destination separator')
            target = namespace + sep.join(pieces)
        key = target.casefold()
        if '=' in source or not valid_target(target):
            raise ValueError('Unsupported folder name')
        if key in targets:
            raise DuplicateTarget('Duplicate target folder')
        targets.add(key)
        paths.append({'source': source, 'target': target, 'exists': False})
    return {'separator': sep, 'namespace': namespace, 'paths': paths}


def confirm(plan, log):
    if layout(log, 2) != (plan['separator'], plan['namespace']):
        raise ValueError('Destination layout changed')
    existing = {match[1] for line in log
                if (match := re.fullmatch(r'Host2: folder \[(.*)\] has \d+ messages in total \(mentioned by SELECT\)', line))}
    for row in plan['paths']:
        row['exists'] = row['target'] in existing
    return plan


if __name__ == '__main__':
    try:
        action, log_path, data_path = sys.argv[1:4]
        with Path(log_path).open(encoding='utf-8', errors='surrogateescape') as stream:
            log = [line.rstrip('\r\n') for line in stream
                   if line.startswith(('Host1:', 'Host2:', '* LIST ', 'INBOX Inbox so ', 'Inbox INBOX so '))]
        data = json.loads(Path(data_path).read_text())
        if action == 'resolve':
            plan = resolve(json.load(sys.stdin), log, data.get('resolved_folder_plan'))
        else:
            plan = confirm(data, log)
        result = json.dumps(plan, ensure_ascii=True)
        if len(result) > 524288:
            raise ValueError('Resolved folder plan is too long')
        print(result)
    except DuplicateTarget:
        sys.exit(2)
    except (OSError, ValueError, KeyError, UnicodeError):
        sys.exit('Destination folder plan could not be verified.')
