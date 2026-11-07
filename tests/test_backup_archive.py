import importlib.util
import io
import pathlib
import tarfile
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('backup_archive', pathlib.Path(__file__).parents[1] / 'ops/archive.py')
archive = importlib.util.module_from_spec(spec)
spec.loader.exec_module(archive)


class BackupArchiveTest(unittest.TestCase):
    def attempt(self, members):
        with tempfile.TemporaryDirectory() as directory:
            root = pathlib.Path(directory)
            with tarfile.open(root / 'input.tar', 'w') as bundle:
                for name, kind in members:
                    member = tarfile.TarInfo(name)
                    if kind == 'link':
                        member.type = tarfile.SYMTYPE
                        member.linkname = '/etc/passwd'
                        bundle.addfile(member)
                    else:
                        member.size = 1
                        bundle.addfile(member, io.BytesIO(b'x'))
            archive.extract(root / 'input.tar', root / 'restored')
            self.assertEqual((root / 'restored/nested/file').read_bytes(), b'x')
            self.assertEqual((root / 'restored/nested/file').stat().st_mode & 0o777, 0o600)

    def test_regular_file_is_restored_privately(self):
        self.attempt([('nested/file', 'file')])

    def test_path_traversal_is_rejected(self):
        with self.assertRaises(ValueError):
            self.attempt([('../outside', 'file')])

    def test_absolute_path_is_rejected(self):
        with self.assertRaises(ValueError):
            self.attempt([('/outside', 'file')])

    def test_symbolic_link_is_rejected(self):
        with self.assertRaises(ValueError):
            self.attempt([('nested/file', 'link')])

    def test_duplicate_path_is_rejected(self):
        with self.assertRaises(ValueError):
            self.attempt([('nested/file', 'file'), ('nested/file', 'file')])
