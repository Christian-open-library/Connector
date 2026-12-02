"""The nightly's public catalog pull request (indexer/pipeline.py propose_catalog)."""
import contextlib
import io
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

from indexer import pipeline


def git(repo, *a):
    return subprocess.run(['git', '-C', str(repo), *a], capture_output=True, text=True, check=True).stdout.strip()


class ProposeCatalog(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        root = Path(self.tmp.name)
        self.origin, self.org, self.books = root / 'org.git', root / 'org', root / 'books'
        subprocess.run(['git', 'init', '-q', '--bare', '-b', 'main', str(self.origin)], check=True)
        subprocess.run(['git', 'clone', '-q', str(self.origin), str(self.org)], check=True, capture_output=True)
        for k, v in (('user.name', 't'), ('user.email', 't@example.invalid'), ('commit.gpgsign', 'false')):
            git(self.org, 'config', k, v)
        (self.org / 'catalog.csv').write_text('Author,Title\nA,One\n')
        git(self.org, 'add', 'catalog.csv')
        git(self.org, 'commit', '-q', '-m', 'first')
        git(self.org, 'push', '-q', '-u', 'origin', 'main')
        self.books.mkdir()
        # A stand-in for gh: logs its arguments, lists one older open catalog PR, prints a PR link.
        self.log = root / 'gh.log'
        self.gh = root / 'gh'
        self.gh.write_text('#!/bin/sh\necho "$@" >> "%s"\n'
                           'case "$1 $2" in\n'
                           '  "pr list") echo catalog-refresh-20000101 ;;\n'
                           '  "pr create") echo https://github.com/x/pull/7 ;;\n'
                           'esac\n' % self.log)
        os.chmod(self.gh, 0o755)

    def tearDown(self):
        self.tmp.cleanup()

    def run_it(self):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()) as err:
            return pipeline.propose_catalog(self.books, self.org, gh=str(self.gh)), err.getvalue()

    def test_opens_a_pull_request_and_leaves_main_alone(self):
        (self.books / 'catalog.csv').write_text('Author,Title\nA,One\nB,Two\n')
        url, _ = self.run_it()
        self.assertEqual(url, 'https://github.com/x/pull/7')
        self.assertEqual(git(self.origin, 'log', '-1', '--format=%s', 'main'), 'first')
        branches = git(self.origin, 'branch', '--format=%(refname:short)').split()
        new = [b for b in branches if b.startswith('catalog-refresh-')]
        self.assertEqual(len(new), 1)
        self.assertEqual(git(self.origin, 'log', '-1', '--format=%s', new[0]), 'Refresh the public catalog: 2 works')
        self.assertEqual(git(self.org, 'rev-parse', '--abbrev-ref', 'HEAD'), 'main')
        self.assertEqual((self.org / 'catalog.csv').read_text(), 'Author,Title\nA,One\n')
        calls = self.log.read_text()
        self.assertIn('pr create', calls)
        self.assertIn('pr close catalog-refresh-20000101', calls)

    def test_nothing_when_unchanged(self):
        (self.books / 'catalog.csv').write_text('Author,Title\nA,One\n')
        self.assertEqual(self.run_it()[0], None)
        self.assertFalse(self.log.exists())

    def test_leaves_a_sessions_unsaved_work_alone(self):
        (self.org / 'README.md').write_text('draft\n')
        (self.books / 'catalog.csv').write_text('Author,Title\nB,Two\n')
        url, err = self.run_it()
        self.assertIsNone(url)
        self.assertIn('not proposed', err)
        self.assertEqual((self.org / 'README.md').read_text(), 'draft\n')


if __name__ == '__main__':
    unittest.main()
