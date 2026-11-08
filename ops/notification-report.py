#!/usr/bin/env python3
"""Compatibility wrapper; Laravel owns runtime health."""
import pathlib
import subprocess
import sys

root = pathlib.Path(__file__).resolve().parents[1]
if __name__ == '__main__':
    sys.exit(subprocess.call(['php', 'artisan', 'migrator:runtime-health'], cwd=root))
