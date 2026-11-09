import datetime
import importlib.util
import pathlib
import unittest

path = pathlib.Path(__file__).parents[1] / 'worker' / 'copy-controls.py'
spec = importlib.util.spec_from_file_location('copy_controls', path)
controls = importlib.util.module_from_spec(spec)
spec.loader.exec_module(controls)


class CopyControlsTest(unittest.TestCase):
    def test_args_apply_to_preview_copy_and_rerun(self):
        folders, args = controls.arguments({
            'folders': ['INBOX'],
            'folder_mapping': {'INBOX': 'Imported Inbox'},
            'date_from': '2024-01-01', 'date_through': '2024-01-31',
            'gmail_labels': 'skip_duplicates',
        })
        self.assertEqual(folders, ['INBOX'])
        self.assertEqual(args, ['--folder=INBOX', '--f1f2', 'INBOX=Imported Inbox',
                                '--search', 'SINCE 01-Jan-2024 BEFORE 01-Feb-2024',
                                '--skipcrossduplicates'])


if __name__ == '__main__':
    unittest.main()
