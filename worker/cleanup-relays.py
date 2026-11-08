#!/usr/bin/env python3
"""Stop only this user's socat relays for one exact private run directory."""
import os
import pathlib
import signal
import sys
import time


def relay_pids(directory):
    prefixes = tuple(('UNIX-LISTEN:' + str(directory / ('imap' + str(index) + '.sock')) + ',').encode()
                     for index in (0, 1))
    result = []
    for entry in pathlib.Path('/proc').iterdir():
        if not entry.name.isdigit():
            continue
        try:
            if entry.stat().st_uid != os.getuid():
                continue
            args = (entry / 'cmdline').read_bytes().split(b'\0')
            if not args or pathlib.Path(os.fsdecode(args[0])).name != 'socat':
                continue
            if any(argument.startswith(prefixes) for argument in args):
                result.append(int(entry.name))
        except (FileNotFoundError, ProcessLookupError, PermissionError):
            continue
    return result


def stop_relays(directory, timeout=3):
    deadline = time.monotonic() + timeout
    while pids := relay_pids(directory):
        for pid in pids:
            try:
                os.kill(pid, signal.SIGKILL if time.monotonic() >= deadline else signal.SIGTERM)
            except ProcessLookupError:
                pass
        if time.monotonic() >= deadline + 1:
            return False
        time.sleep(.05)
    return True


def main():
    import re
    directory = pathlib.Path(sys.argv[1])
    if directory.parent != pathlib.Path(os.environ.get('ARCANE_WORKER_ROOT', str(pathlib.Path(__file__).resolve().parents[1] / 'storage/framework/worker'))).resolve() or not re.fullmatch(r'relay\.[A-Za-z0-9]{8}', directory.name):
        return 2
    if directory.is_symlink() or directory.stat().st_uid != os.getuid():
        return 2
    return 0 if stop_relays(directory) else 1


if __name__ == '__main__':
    sys.exit(main())
