import importlib.util
import json
import pathlib
import tempfile
import unittest
import os

spec = importlib.util.spec_from_file_location('notification_report', pathlib.Path(__file__).parents[1] / 'ops/notification-report.py')
report = importlib.util.module_from_spec(spec)
spec.loader.exec_module(report)


class NotificationReportTest(unittest.TestCase):
    def test_missing_and_incomplete_backups_are_stale(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            (root / 'backup-20261107T120000Z-aaaaaaaa').mkdir()
            self.assertEqual(report.backup_health(root, 2000000), {'backup_stale': True, 'restore_stale': True})

    def test_persistent_restore_receipt_survives_service_restart_and_ages_out(self):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            backup = root / 'backup-20261107T120000Z-aaaaaaaa'
            backup.mkdir()
            complete = backup / 'complete'
            complete.touch()
            os.utime(complete, (2000000, 2000000))
            (backup / 'restore-verified.json').write_text(json.dumps({'result': 'success', 'checked_at': 2000000}))
            self.assertEqual(report.backup_health(root, 2000001), {'backup_stale': False, 'restore_stale': False})
            self.assertEqual(report.backup_health(root, 2000000 + 37 * 3600), {'backup_stale': True, 'restore_stale': False})
            self.assertTrue(report.backup_health(root, 2000000 + 9 * 86400)['restore_stale'])
