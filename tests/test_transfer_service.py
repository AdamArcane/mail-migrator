import importlib.util
import os
import pathlib
import tempfile
import unittest
from unittest.mock import patch

WORKER = pathlib.Path(__file__).parents[1] / 'worker'
import sys
sys.path.insert(0, str(WORKER))
spec = importlib.util.spec_from_file_location('transfer_service', WORKER / 'transfer-service.py')
service = importlib.util.module_from_spec(spec)
spec.loader.exec_module(service)


class TransferServiceTest(unittest.TestCase):
    def test_relay_routing_preserves_explicit_tls_hostname_validation(self):
        run = pathlib.Path('/private/relay.1234abcd')
        args = ['--host1', 'source.example.com', '--host2', 'dest.example.com',
                '--passfile1', '/source-credentials/password', '--passfile2', '/destination-password',
                '--sslargs1', 'SSL_hostname=source.example.com', '--sslargs2', 'SSL_verifycn_name=dest.example.com']
        command = service.command_for(run, run / 'destination', args)
        forwarded = command[5:]
        self.assertEqual(forwarded[forwarded.index('--host1') + 1], '127.0.0.1')
        self.assertEqual(forwarded[forwarded.index('--host2') + 1], '127.0.0.1')
        self.assertIn('SSL_hostname=source.example.com', forwarded)
        self.assertIn('SSL_verifycn_name=dest.example.com', forwarded)
        self.assertIn('/private/relay.1234abcd/source-credentials/password', forwarded)

    def test_executable_hook_is_rejected_before_any_transfer_starts(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {'ARCANE_WORKER_ROOT': directory}):
            run = pathlib.Path(directory) / 'relay.1234abcd'
            run.mkdir(mode=0o700)
            destination = run / 'destination'
            destination.write_text('fixture')
            destination.chmod(0o600)
            request = {'name': 'arcane-imap-test-1234abcd', 'destination': str(destination),
                       'hosts': ['source.example.com', 'dest.example.com'], 'arguments': ['--pipemess', 'arbitrary command']}
            with patch.object(service.subprocess, 'Popen') as launch:
                with self.assertRaises(ValueError):
                    service.execute(run, request)
                launch.assert_not_called()
            self.assertFalse((run / 'claimed').exists())
