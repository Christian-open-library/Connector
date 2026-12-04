"""deploy/members.py's "unlimited" list (WorkOS ids with no per-person limits): read from a private file on
homebox, only well-formed ids, none when there is no file. Pure: nothing here calls WorkOS or GitHub."""
import importlib.util
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent.parent


def load():
    spec = importlib.util.spec_from_file_location('members_under_test', ROOT / 'deploy' / 'members.py')
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class Unlimited(unittest.TestCase):
    def setUp(self):
        self.m = load()
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.m.UNLIMITED = Path(self.dir.name) / 'unlimited.txt'

    def test_no_file_means_nobody(self):
        self.assertEqual([], self.m._unlimited())

    def test_only_workos_ids_count_and_comments_are_skipped(self):
        self.m.UNLIMITED.write_text('# Matt\nuser_01BBBBBBBBBBBBBBBBBBBBBBBB  # his account\n\nnot an id\n'
                                    'user_01AAAAAAAAAAAAAAAAAAAAAAAA\nuser_01AAAAAAAAAAAAAAAAAAAAAAAA\nuser_x;rm\n')
        self.assertEqual(['user_01AAAAAAAAAAAAAAAAAAAAAAAA', 'user_01BBBBBBBBBBBBBBBBBBBBBBBB'], self.m._unlimited())


class Preview(unittest.TestCase):
    """The "preview" list (accounts that see features still being tried out): the same rules."""

    def setUp(self):
        self.m = load()
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.m.PREVIEW = Path(self.dir.name) / 'preview.txt'

    def test_no_file_means_nobody(self):
        self.assertEqual([], self.m._preview())

    def test_only_workos_ids_count_and_comments_are_skipped(self):
        self.m.PREVIEW.write_text('# Matt\nuser_01BBBBBBBBBBBBBBBBBBBBBBBB  # his account\nnot an id\nuser_x;rm\n')
        self.assertEqual(['user_01BBBBBBBBBBBBBBBBBBBBBBBB'], self.m._preview())


if __name__ == '__main__':
    unittest.main()
