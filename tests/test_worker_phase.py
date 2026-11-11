import importlib.util
import json
import os
import pathlib
import stat
import subprocess
import sys
import tempfile
import time
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('worker_phase', pathlib.Path(__file__).parents[1] / 'worker/run-phase.py')
phase = importlib.util.module_from_spec(spec)
spec.loader.exec_module(phase)


class WorkerPhaseTest(unittest.TestCase):
    def test_temporary_control_database_error_retries_only_the_command(self):
        with patch.object(phase.time, 'sleep'):
            for statuses, reason in (([75, 0], None), ([75, 1], 'interrupted'), ([75, 75, 75], 'worker_database_busy')):
                calls = []
                remaining = iter(statuses)

                def artisan(*args):
                    calls.append(args)
                    return subprocess.CompletedProcess(args, next(remaining))

                with self.subTest(statuses=statuses):
                    if reason is None:
                        phase.require_active_attempt(artisan, 'heartbeat', '--phase=copy')
                    else:
                        with self.assertRaises(phase.PhaseFailure) as error:
                            phase.require_active_attempt(artisan, 'heartbeat', '--phase=copy')
                        self.assertEqual(error.exception.reason, reason)
                    self.assertEqual(calls, [('heartbeat', '--phase=copy')] * len(statuses))

    def test_progress_contention_does_not_abort_copy_or_hide_transfer_exit(self):
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory) / 'relay.1234abcd'
            run.mkdir()
            (run / 'attempt.json').write_text(json.dumps({
                'kind': 'copy', 'renewable': False, 'hard_deadline': time.time() + 60,
            }))
            (run / 'copy.log').touch()
            request_id = '00000000-0000-4000-8000-000000000001'
            calls = []

            def artisan(command, **options):
                action = command[4]
                calls.append(action)
                return subprocess.CompletedProcess(command, 75 if action == 'progress' else 0)

            def supervise(command, maintain, timeout, *, observe, **options):
                maintain()
                observe()
                return 102

            args = [str(spec.origin), request_id, request_id, 'arcane-imap-test-1234abcd', str(run), 'copy', 'test']
            with patch.dict(os.environ, {'ARCANE_WORKER_ROOT': directory, 'LARAVEL_STORAGE_PATH': directory}), \
                 patch.object(sys, 'argv', args), patch.object(phase.subprocess, 'run', side_effect=artisan), \
                 patch.object(phase, 'supervise', side_effect=supervise):
                self.assertEqual(phase.main(), 102)
            self.assertEqual(calls, ['heartbeat', 'check', 'progress'])
            self.assertFalse((run / 'failure-reason').exists())

    def test_verification_attempt_refuses_copy_phases_and_requires_dry_mode(self):
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory) / 'relay.1234abcd'
            run.mkdir()
            (run / 'attempt.json').write_text(json.dumps({'kind': 'verify'}))
            request_id = '00000000-0000-4000-8000-000000000001'
            for phase_name, flag in [('copy', '--dry'), ('rerun', '--dry'), ('verify', '--nodry')]:
                with self.subTest(phase_name=phase_name, flag=flag), patch.dict(os.environ, {'ARCANE_WORKER_ROOT': directory}):
                    args = [str(spec.origin), request_id, request_id, 'arcane-imap-test-1234abcd', str(run), phase_name, 'test', flag]
                    with patch.object(sys, 'argv', args), patch.object(phase, 'supervise') as supervise, patch.object(phase.subprocess, 'run'):
                        self.assertEqual(phase.main(), 1)
                        supervise.assert_not_called()
                    self.assertEqual((run / 'failure-reason').read_text(), 'verification_check_failed')

    def test_rotation_updates_directory_visible_file_and_keeps_private_permissions(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            phase.rotate_access_token(root, b'first-access', int(time.time()) + 3600)
            old_inode = (root / 'access-token').stat().st_ino
            phase.rotate_access_token(root, b'new-access', int(time.time()) + 3600)
            self.assertEqual((root / 'access-token').read_bytes(), b'new-access\n')
            self.assertNotEqual((root / 'access-token').stat().st_ino, old_inode)
            self.assertEqual(stat.S_IMODE((root / 'access-token').stat().st_mode), 0o600)
            self.assertEqual(len(list(root.iterdir())), 1)

    def test_invalid_or_expired_tokens_are_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            for token, expiry in [(b'access\ninjection', time.time() + 3600), (b'access', time.time())]:
                with self.assertRaises(phase.PhaseFailure):
                    phase.rotate_access_token(pathlib.Path(directory), token, expiry)

    def test_supervisor_maintains_lease_during_running_phase(self):
        pulses = []
        result = phase.supervise([sys.executable, '-c', 'import time; time.sleep(.15)'], lambda: pulses.append(True), 2, interval=.03)
        self.assertEqual(result, 0)
        self.assertGreater(len(pulses), 2)

    def test_runtime_deadline_terminates_child(self):
        with self.assertRaises(phase.PhaseFailure) as error:
            phase.supervise([sys.executable, '-c', 'import time; time.sleep(10)'], lambda: None, .1)
        self.assertEqual(error.exception.reason, 'time_limit')

    def test_failed_heartbeat_terminates_child(self):
        def maintain():
            calls.append(True)
            if len(calls) > 1:
                raise phase.PhaseFailure('authorization_failed')
        calls = []
        with self.assertRaises(phase.PhaseFailure) as error:
            phase.supervise([sys.executable, '-c', 'import time; time.sleep(10)'], maintain, 2, interval=.03)
        self.assertEqual(error.exception.reason, 'authorization_failed')

    def test_parent_death_prevents_starting_child(self):
        with self.assertRaises(phase.PhaseFailure) as error:
            phase.supervise(['command-that-must-not-run'], lambda: None, 2, parent_alive=lambda: False)
        self.assertEqual(error.exception.reason, 'interrupted')


class ProgressReaderTest(unittest.TestCase):
    def test_preview_folder_progress_matches_only_approved_source_names(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory) / 'preview.log'
            log.write_bytes(b'Folder     1/2 [INBOX]                 -> [Imported/INBOX]\n'
                            b'Folder     2/2 [unapproved]            -> [Imported/Other]\n')
            reader = phase.ProgressReader(log, 'preview', ['Caf&AOk-', 'INBOX'])
            reader.read()
            self.assertEqual(reader.folder, (1, 1))
            with log.open('ab') as output:
                output.write('Folder     2/2 [Caf&AOk-] = [Café]      -> [Imported/Cafe]\n'.encode())
            reader.read()
            self.assertEqual(reader.folder, (2, 0))

    def test_preview_uses_planned_new_copies_including_zero(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory) / 'preview.log'
            log.write_bytes(b'Host1 Nb messages: 500 messages\nMessages transferred : 0\t(could be 123 without --dry mode)\n')
            reader = phase.ProgressReader(log, 'preview')
            self.assertEqual(reader.read(), ('--total=', 123))
            self.assertEqual(reader.read(), ('--total=', 123))
            log.write_bytes(b'Messages transferred : 0 (could be 0 without --dry mode)\n')
            self.assertEqual(phase.ProgressReader(log, 'preview').read(), ('--total=', 0))

    def test_copy_events_are_incremental_and_partial_lines_wait(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory) / 'copy.log'
            event = b'msg Folder/12 {300} copied to Folder/34 1.00 msgs/s  300 B/s 300 B copied ETA: 0 s 9/10 msgs left\n'
            log.write_bytes(b'Folder     1/2 [INBOX] -> [INBOX]\n' + event + event[:20])
            reader = phase.ProgressReader(log, 'copy', ['Archive', 'INBOX'])
            self.assertEqual(reader.read(), ('--copied=', 1))
            self.assertEqual(reader.folder, (1, 1))
            self.assertEqual(reader.read(), ('--copied=', 1))
            with log.open('ab') as output:
                output.write(event[20:] + b'Folder     2/2 [Archive] -> [Archive]\nMessages transferred : 2\n')
            self.assertEqual(reader.read(), ('--copied=', 2))
            self.assertEqual(reader.folder, (2, 0))

    def test_verification_never_overwrites_copy_progress(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory) / 'rerun.log'
            log.write_bytes(b'Folder     1/1 [INBOX] -> [INBOX]\nMessages transferred : 0\n')
            reader = phase.ProgressReader(log, 'rerun', ['INBOX'])
            self.assertIsNone(reader.read())
            self.assertEqual(reader.folder, (1, 0))

    def test_noise_and_large_unterminated_lines_do_not_become_counts(self):
        with tempfile.TemporaryDirectory() as directory:
            log = pathlib.Path(directory) / 'copy.log'
            log.write_bytes(b'x' * 100000 + b'\nAUTHENTICATIONFAILED private token\nMessages transferred : nope\n')
            reader = phase.ProgressReader(log, 'copy')
            self.assertEqual(reader.read(), ('--copied=', 0))
            self.assertLessEqual(len(reader.pending), 16384)
