"""indexer/buildcheck.py: lost parts, empty works, uncatalogued books and losses since the last build."""
import csv
import sqlite3
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from indexer import buildcheck

FIELDS = ['Author', 'Title', 'Full title', 'Year', 'Type', 'License', 'Parts', 'File', 'Source']


def write(path: Path, text: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(text, encoding='utf-8')


def make_build(d: Path, works: dict[str, tuple[int, list[int]]]) -> Path:
    """works: key -> (id, part number of each passage)."""
    d.mkdir(parents=True)
    db = sqlite3.connect(d / 'library.sqlite')
    db.executescript('CREATE TABLE works(id INTEGER PRIMARY KEY, key TEXT, n_passages INTEGER);'
                     'CREATE TABLE passages(id INTEGER PRIMARY KEY, work_id INTEGER, part INTEGER);')
    for key, (wid, parts) in works.items():
        db.execute('INSERT INTO works VALUES (?,?,?)', (wid, key, len(parts)))
        db.executemany('INSERT INTO passages(work_id, part) VALUES (?,?)', [(wid, p) for p in parts])
    db.commit()
    db.close()
    return d


class BuildCheckTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.repo = self.root / 'books'
        lib = self.repo / 'CCEL_Library'
        write(lib / 'A - Whole.md', 'x' * 100)
        write(lib / 'A - Split.md', '# Split\n')
        for n in (1, 2, 3):
            write(lib / f'A - Split — Part {n:03d}.md', 'y' * 100)
        write(lib / 'A - Empty.md', 'z' * 100)
        write(lib / 'A - Forgotten.md', 'w' * 100)          # in the repo, in no catalog row
        write(lib / 'A - Held.md', 'h' * 100)
        with open(self.repo / 'catalog_full.csv', 'w', newline='', encoding='utf-8') as fh:
            w = csv.DictWriter(fh, FIELDS)
            w.writeheader()
            for name in ('Whole', 'Split', 'Empty', 'Held', 'Unbuilt'):
                w.writerow({'Author': 'A', 'Title': name, 'File': f'CCEL_Library/A - {name}.md'})
        write(lib / 'A - Unbuilt.md', 'u' * 100)

    def tearDown(self):
        self.tmp.cleanup()

    def test_finds_each_kind_of_loss(self):
        k = lambda name: f'CCEL_Library/A - {name}.md'      # noqa: E731
        prev = make_build(self.root / 'prev', {k('Whole'): (1, [1] * 100), k('Split'): (2, [1, 2, 3]),
                                               k('Empty'): (3, [1]), k('Gone'): (9, [1] * 5)})
        new = make_build(self.root / 'new', {k('Whole'): (1, [1] * 50), k('Split'): (2, [1, 1]),
                                             k('Empty'): (3, [])})
        found = buildcheck.check(new, self.repo, prev, held={k('Held')})
        self.assertEqual(found['parts'], [f'{k("Empty")}: 0 of 1 part files produced passages',
                                          f'{k("Split")}: 1 of 3 part files produced passages'])
        self.assertEqual(found['text'], [f'{k("Empty")}: no passages from 100 bytes'])
        self.assertEqual(found['uncatalogued'], [f'{k("Forgotten")}: in the repo, in no catalog row (100 bytes)'])
        self.assertEqual(found['unbuilt'], [f'{k("Unbuilt")}: in the catalog, not in the build'])
        self.assertEqual(found['lost'], [f'{k("Gone")}: gone (5 passages last build)',
                                         f'{k("Whole")}: 100 -> 50 passages'])

    def test_quiet_when_all_is_well(self):
        k = lambda name: f'CCEL_Library/A - {name}.md'      # noqa: E731
        (self.repo / 'CCEL_Library/A - Forgotten.md').unlink()
        works = {k('Whole'): (1, [1] * 10), k('Split'): (2, [1, 2, 3]), k('Empty'): (3, [1]),
                 k('Unbuilt'): (4, [1])}
        new = make_build(self.root / 'new', works)
        prev = make_build(self.root / 'prev', works)
        found = buildcheck.check(new, self.repo, prev, held={k('Held')})
        self.assertEqual({key: v for key, v in found.items() if v}, {})
        log = self.root / 'logs' / 'check.txt'
        self.assertEqual(buildcheck.report(found, log), 'build check: ok')
        self.assertTrue(log.exists())

    def test_alerts_only_new_lines(self):
        logs = self.root / 'logs'
        found = {'parts': ['a: 0 of 2 part files produced passages'], 'text': [], 'uncatalogued': [],
                 'unbuilt': [], 'lost': []}
        buildcheck.report(found, logs / 'build-check-old.txt')
        with mock.patch('indexer.injection.notify') as notify:
            self.assertEqual(buildcheck.alert_new(found, logs / 'new.txt', logs / 'build-check-old.txt'), 0)
            notify.assert_not_called()
            found['lost'] = ['b: gone (5 passages last build)']
            self.assertEqual(buildcheck.alert_new(found, logs / 'new.txt', logs / 'build-check-old.txt'), 1)
            self.assertIn('1 new warning', notify.call_args[0][0])
            self.assertIn('b: gone', notify.call_args[0][1])


if __name__ == '__main__':
    unittest.main()
