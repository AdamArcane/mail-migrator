import importlib.util
import os
import pathlib
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('native_runtime', pathlib.Path(__file__).parents[1] / 'worker/runtime.py')
runtime = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime)


class NativeRuntimeTest(unittest.TestCase):
    def test_native_is_default_and_sidecar_can_be_selected(self):
        with patch.dict(os.environ, {}, clear=True):
            self.assertEqual(runtime.backend(), 'native')
            os.environ['ARCANE_WORKER_RUNTIME'] = 'sidecar'
            self.assertEqual(runtime.backend(), 'sidecar')
            os.environ['ARCANE_WORKER_RUNTIME'] = 'invalid'
            with self.assertRaises(ValueError):
                runtime.backend()

    def test_cleanup_rejects_arbitrary_names(self):
        with self.assertRaises(ValueError):
            runtime.stop('ssh.service')

    def test_pid_reuse_is_never_signalled_or_acknowledged(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {'ARCANE_WORKER_ROOT': directory}):
            run = pathlib.Path(directory) / 'relay.1234abcd'
            run.mkdir(mode=0o700)
            runtime.atomic_json(run / 'process.json', {'pid': 12345, 'start': 'old', 'group': 12345})
            with patch.object(runtime, 'process_identity', return_value={'pid': 12345, 'start': 'new', 'group': 12345}), patch.object(runtime.os, 'killpg') as kill:
                self.assertFalse(runtime.stop('arcane-imap-test-1234abcd'))
                kill.assert_not_called()

    def test_missing_process_is_confirmed_only_if_the_group_is_empty(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {'ARCANE_WORKER_ROOT': directory}):
            run = pathlib.Path(directory) / 'relay.1234abcd'
            run.mkdir(mode=0o700)
            runtime.atomic_json(run / 'process.json', {'pid': 12345, 'start': 'old', 'group': 12345})
            with patch.object(runtime, 'process_identity', return_value=None), patch.object(runtime, 'group_alive', return_value=True):
                self.assertFalse(runtime.stop('arcane-imap-test-1234abcd'))
            with patch.object(runtime, 'process_identity', return_value=None), patch.object(runtime, 'group_alive', return_value=False):
                self.assertTrue(runtime.stop('arcane-imap-test-1234abcd'))
