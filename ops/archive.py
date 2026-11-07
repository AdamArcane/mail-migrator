#!/usr/bin/env python3
"""Extract authenticated backup payloads without links or path traversal."""
import pathlib
import sys
import tarfile


def extract(archive, destination):
    root = pathlib.Path(destination)
    root.mkdir(mode=0o700, parents=True, exist_ok=True)
    seen = set()
    with tarfile.open(archive, 'r:') as bundle:
        for member in bundle:
            path = pathlib.PurePosixPath(member.name)
            if path.is_absolute() or '..' in path.parts or '\\' in member.name:
                raise ValueError('Unsafe archive path')
            if str(path) == '.' and member.isdir():
                continue
            if str(path) in seen or not (member.isdir() or member.isfile()):
                raise ValueError('Duplicate path or unsupported archive entry')
            seen.add(str(path))
            target = root.joinpath(*path.parts)
            if member.isdir():
                target.mkdir(mode=0o700, parents=True, exist_ok=True)
            else:
                target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                with bundle.extractfile(member) as source, target.open('xb') as output:
                    while chunk := source.read(1024 * 1024):
                        output.write(chunk)
                target.chmod(0o600)


if __name__ == '__main__':
    try:
        extract(sys.argv[1], sys.argv[2])
    except Exception:
        sys.exit('Backup archive validation failed.')
