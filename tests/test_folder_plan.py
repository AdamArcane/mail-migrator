import importlib.util
import pathlib
import unittest

path = pathlib.Path(__file__).parents[1] / 'worker' / 'folder-plan.py'
spec = importlib.util.spec_from_file_location('folder_plan', path)
folder_plan = importlib.util.module_from_spec(spec)
spec.loader.exec_module(folder_plan)


class FolderPlanTest(unittest.TestCase):
    def setUp(self):
        self.log = [
            'Host1: separator given by NAMESPACE: [/]',
            'Host1: separator and prefix: [/][Mail/]',
            'Host2: separator and prefix: [/][]',
            'Host2: folders list (first the raw imap format then the [X] = [Y]):',
            '* LIST (\\HasNoChildren) "." "INBOX"',
        ]
        self.scope = {
            'folders': ['INBOX', 'Mail/Projects/2025', 'Mail/Archive'],
            'folder_tree': {
                'root': 'Imported',
                'overrides': [{'source': 'Mail/Archive', 'path': 'Café/Old Mail', 'exact': False}],
            },
        }

    def test_root_uses_reported_hierarchy_and_wraps_inbox(self):
        plan = folder_plan.resolve(self.scope, self.log)
        self.assertEqual([row['target'] for row in plan['paths']],
                         ['Imported.INBOX', 'Imported.Projects.2025', 'Imported.Caf&AOk-.Old Mail'])
        preview = self.log + ['Host2: folder [Imported.INBOX] has 1 messages in total (mentioned by SELECT)']
        self.assertEqual([row['exists'] for row in folder_plan.confirm(plan, preview)['paths']], [True, False, False])

    def test_case_collisions_and_destination_layout_drift_are_rejected(self):
        plan = folder_plan.resolve(self.scope, self.log)
        changed = self.log[:-1] + ['* LIST (\\HasNoChildren) "/" "INBOX"']
        with self.assertRaisesRegex(ValueError, 'layout changed'):
            folder_plan.resolve(self.scope, changed, plan)

        self.scope['folder_tree']['overrides'][0]['path'] = 'projects/2025'
        with self.assertRaisesRegex(ValueError, 'duplicate target'):
            folder_plan.resolve(self.scope, self.log)
