import importlib.util
import pathlib
import unittest

spec = importlib.util.spec_from_file_location('notification_report', pathlib.Path(__file__).parents[1] / 'ops/notification-report.py')
report = importlib.util.module_from_spec(spec)
spec.loader.exec_module(report)


class NotificationReportTest(unittest.TestCase):
    def test_native_dispatch_requires_a_healthy_laravel_queue(self):
        dispatcher = 'Id=arcane-imap-test.service\nResult=success\n\nId=arcane-imap-test.timer\nActiveState=active\n'
        self.assertTrue(report.dispatcher_health(dispatcher, require_queue=True)['dispatcher_disabled'])
        queue = '\nId=arcane-mail-queue.service\nResult=success\nActiveState=active\n'
        self.assertEqual(report.dispatcher_health(dispatcher + queue, require_queue=True),
                         {'dispatcher_failed': False, 'dispatcher_disabled': False})
        self.assertTrue(report.dispatcher_health(dispatcher + queue.replace('Result=success', 'Result=signal'),
                                                require_queue=True)['dispatcher_failed'])

    def test_healthy_dispatcher_has_no_alerts(self):
        result = report.dispatcher_health('Id=arcane-imap-test.service\nResult=success\nActiveState=inactive\n\nId=arcane-imap-test.timer\nActiveState=active\n')
        self.assertEqual(result, {'dispatcher_failed': False, 'dispatcher_disabled': False})

    def test_failed_service_and_stopped_timer_are_reported(self):
        result = report.dispatcher_health('Id=arcane-imap-test.service\nResult=signal\n\nId=arcane-imap-test.timer\nActiveState=inactive\n')
        self.assertEqual(result, {'dispatcher_failed': True, 'dispatcher_disabled': True})

    def test_missing_timer_is_reported_without_backup_dependencies(self):
        self.assertTrue(report.dispatcher_health('')['dispatcher_disabled'])
        self.assertEqual(set(report.dispatcher_health('')), {'dispatcher_failed', 'dispatcher_disabled'})
