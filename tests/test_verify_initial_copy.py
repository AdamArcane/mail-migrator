import pathlib
import subprocess
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]


class VerifyInitialCopyTest(unittest.TestCase):
    def verify(self, rerun_uids, copied_uid):
        with tempfile.TemporaryDirectory() as temp:
            initial, rerun = (pathlib.Path(temp) / name for name in ('copy.log', 'rerun.log'))
            initial.write_text('Host1: folder [INBOX] considering 2 messages, LIST gives: 1 4\n')
            copied = f'msg INBOX/{copied_uid} {{400}} copied to INBOX/12 3.00 msgs/s  1 KiB/s 400 bytes copied ETA\n'
            rerun.write_text(f'Host1: folder [INBOX] considering {len(rerun_uids.split())} messages, LIST gives: {rerun_uids}\n' + copied)
            return subprocess.run(['python3', ROOT / 'worker/verify-initial-copy.py', initial, rerun, '1', '1'],
                                  check=False).returncode

    def test_rerun_can_copy_a_new_arrival(self):
        self.assertEqual(self.verify('1 4 5', 5), 0)

    def test_rerun_cannot_count_a_new_copy_of_an_initial_message_as_verified(self):
        self.assertEqual(self.verify('1 4 5', 4), 1)

    def test_rerun_must_account_for_every_initial_source_message(self):
        self.assertEqual(self.verify('1 5', 5), 1)
