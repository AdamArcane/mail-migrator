#!/usr/bin/env python3
"""Detach the dev supervisor without inheriting editor/SSH output descriptors."""
import subprocess
import sys

with open(sys.argv[1], 'ab', buffering=0) as log:
    subprocess.Popen(sys.argv[2:], stdin=subprocess.DEVNULL, stdout=log, stderr=log,
                     close_fds=True, start_new_session=True)
