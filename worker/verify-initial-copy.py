#!/usr/bin/env python3
"""Compare the source UID inventory reported by the bundled imapsync passes."""

import re
import sys


INVENTORY = re.compile(rb'Host1: folder \[(.*)\] considering ([0-9]+) messages, LIST gives:([ 0-9]*)\n')
COPIED = re.compile(rb'msg (.*?)/([0-9]+) \{[0-9]+\} +copied to .+\n')


def read_pass(path):
    folders = {}
    copied = set()
    with open(path, 'rb') as log:
        for line in log:
            match = INVENTORY.fullmatch(line)
            if match:
                folder, count, raw_uids = match.groups()
                uids = set(map(int, raw_uids.split()))
                if folder in folders or len(uids) != int(count):
                    raise ValueError('Invalid source inventory')
                folders[folder] = uids
                continue
            match = COPIED.fullmatch(line)
            if match:
                folder, uid = match.groups()
                copied.add((folder, int(uid)))
    return folders, copied


def verified(initial_path, rerun_path, folder_count, rerun_count):
    initial, _ = read_pass(initial_path)
    rerun, copied = read_pass(rerun_path)
    if len(initial) != folder_count or initial.keys() != rerun.keys() or len(copied) != rerun_count:
        return False
    if any(not uids <= rerun[folder] for folder, uids in initial.items()):
        return False
    last_uid = {folder: max(uids, default=0) for folder, uids in initial.items()}
    return all(folder in rerun and uid in rerun[folder] and uid > last_uid[folder] for folder, uid in copied)


if __name__ == '__main__':
    try:
        ok = verified(sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4]))
    except (OSError, ValueError):
        ok = False
    sys.exit(0 if ok else 1)
