import importlib.util
import os
import pathlib
import subprocess
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('native_runtime', pathlib.Path(__file__).parents[1] / 'worker/runtime.py')
runtime = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime)


class NativeRuntimeTest(unittest.TestCase):
    def test_native_is_default_and_worker_backend_can_be_selected_independently(self):
        with patch.dict(os.environ, {}, clear=True):
            self.assertEqual(runtime.backend(), 'native')
            os.environ['ARCANE_WORKER_RUNTIME'] = 'docker'
            self.assertEqual(runtime.backend(), 'docker')
            os.environ['ARCANE_WORKER_RUNTIME'] = 'invalid'
            with self.assertRaises(ValueError):
                runtime.backend()

    def test_cleanup_does_not_acknowledge_bus_failure_or_running_service(self):
        name = 'arcane-imap-test-1234abcd'
        with patch.dict(os.environ, {}, clear=True), patch.object(runtime.subprocess, 'run') as run:
            run.return_value = subprocess.CompletedProcess([], 1, stdout='', stderr='bus unavailable')
            self.assertFalse(runtime.stop(name))
            run.return_value = subprocess.CompletedProcess([], 0, stdout='LoadState=loaded\nActiveState=active\n')
            self.assertFalse(runtime.stop(name))
            run.return_value = subprocess.CompletedProcess([], 4, stdout='LoadState=not-found\nActiveState=inactive\n')
            self.assertTrue(runtime.stop(name))

    def test_cleanup_rejects_arbitrary_service_names(self):
        with self.assertRaises(ValueError):
            runtime.stop('ssh.service')

    def test_failed_unit_with_surviving_tasks_is_not_confirmed_stopped(self):
        with patch.dict(os.environ, {}, clear=True), patch.object(runtime.subprocess, 'run') as run:
            run.return_value = subprocess.CompletedProcess([], 0, stdout='LoadState=loaded\nActiveState=failed\nControlGroup=/system.slice/fixture.service\n')
            with patch.object(pathlib.Path, 'read_text', return_value='1234\n'):
                self.assertFalse(runtime.stop('arcane-imap-test-1234abcd'))
            with patch.object(pathlib.Path, 'read_text', return_value=''):
                self.assertTrue(runtime.stop('arcane-imap-test-1234abcd'))
