"""The nightly's old-build cleanup (indexer/pipeline.py prune_builds).

Exactly one full build stays on the system disk (2026-11-29: two 16 GB builds and the embedding
cache left / at 97%). The build it replaces goes to the photos disk's old-builds folder, which keeps
the newest two; with the photos disk gone or short of space it is deleted instead. Sample builds are
never touched, the last full build is never deleted, and LATEST is never left dangling. OLD_BUILDS is
always patched: a test must never touch the real old-builds folder.
"""
import contextlib
import io
import os
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from indexer import pipeline


class Prune(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.builds = Path(self.tmp.name) / 'build'
        self.builds.mkdir()
        self.old = Path(self.tmp.name) / 'old-builds'
        self.photos = False     # photos disk "there"? (the temp folders are all on one disk)
        for name in ('20261108-145143-sample', '20261112-224241-sample-fake'):
            self.make(name)
        os.symlink('20261112-224241-sample-fake', self.builds / 'LATEST-sample')

    def tearDown(self):
        self.tmp.cleanup()

    def make(self, name):
        (self.builds / name).mkdir()
        (self.builds / name / 'library.sqlite').write_text('x')

    def latest(self, name):
        os.symlink(name, self.builds / 'LATEST')

    def prune(self, keep, spare=0):
        with mock.patch.object(pipeline, 'BUILDS', self.builds), mock.patch.object(pipeline, 'OLD_BUILDS', self.old), \
                mock.patch.object(pipeline, 'photos_disk_there', lambda: self.photos), \
                mock.patch.object(pipeline, 'OLD_BUILDS_SPARE', spare), contextlib.redirect_stdout(io.StringIO()) as out:
            pipeline.prune_builds(keep)
        return out.getvalue()

    def olds(self):
        return sorted(p.name for p in self.old.iterdir()) if self.old.exists() else []

    def full(self):
        return sorted(p.name for p in self.builds.iterdir()
                      if p.is_dir() and not p.is_symlink() and 'sample' not in p.name)

    def samples_untouched(self):
        self.assertTrue((self.builds / '20261108-145143-sample').is_dir())
        self.assertTrue((self.builds / '20261112-224241-sample-fake' / 'library.sqlite').exists())
        self.assertEqual(os.readlink(self.builds / 'LATEST-sample'), '20261112-224241-sample-fake')

    def test_after_deploy_only_the_new_build_stays(self):
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.latest('20261129-063101')
        self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertEqual(os.readlink(self.builds / 'LATEST'), '20261129-063101')
        self.samples_untouched()

    def test_before_build_deployed_stays_and_latest_follows_it(self):
        # deploy failed last night: LATEST is a newer build that never went live
        self.make('20261127-010101')
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.latest('20261129-063101')
        self.prune({'20261128-032457'})
        self.assertEqual(self.full(), ['20261128-032457'])
        self.assertEqual(os.readlink(self.builds / 'LATEST'), '20261128-032457')
        self.samples_untouched()

    def test_deployed_missing_keeps_latest(self):
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.latest('20261128-032457')
        self.prune({'20261120-000000'})
        self.assertEqual(self.full(), ['20261128-032457'])
        self.assertEqual(os.readlink(self.builds / 'LATEST'), '20261128-032457')

    def test_nothing_matches_keeps_the_newest(self):
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.prune({None})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertFalse((self.builds / 'LATEST').is_symlink())
        self.samples_untouched()

    def test_dangling_latest_is_pointed_at_the_build_that_stays(self):
        self.make('20261128-032457')
        self.latest('20261129-063101')     # its build was moved away by hand
        self.prune({None})
        self.assertEqual(self.full(), ['20261128-032457'])
        self.assertEqual(os.readlink(self.builds / 'LATEST'), '20261128-032457')

    def test_one_build_is_never_deleted(self):
        self.make('20261129-063101')
        self.latest('20261129-063101')
        self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.prune({'gone'})
        self.assertEqual(self.full(), ['20261129-063101'])

    def test_no_full_builds_is_fine(self):
        self.prune({'20261129-063101'})
        self.assertEqual(self.full(), [])
        self.samples_untouched()


    # --- the replaced build goes to the photos disk

    def test_replaced_build_moves_to_photos_and_only_two_are_kept_there(self):
        self.photos = True
        self.old.mkdir()
        for name in ('20261123-063053', '20261126-203132', '20261125-000000.partial'):
            (self.old / name).mkdir()
        (self.old / 'work_ids.before-20261128.json').write_text('{}')
        (self.old / 'notes').mkdir()
        self.make('20261127-010101')
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.latest('20261129-063101')
        self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertEqual(self.olds(), ['20261126-203132', '20261128-032457', 'notes', 'work_ids.before-20261128.json'])
        self.assertEqual((self.old / '20261128-032457' / 'library.sqlite').read_text(), 'x')
        self.samples_untouched()

    def test_first_move_makes_the_folder(self):
        self.photos = True
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertEqual(self.olds(), ['20261128-032457'])

    def test_photos_disk_missing_deletes_and_writes_nothing(self):
        self.make('20261128-032457')
        self.make('20261129-063101')
        out = self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertFalse(self.old.exists())
        self.assertIn('not kept', out)

    def test_photos_disk_short_of_space_deletes(self):
        self.photos = True
        self.make('20261128-032457')
        self.make('20261129-063101')
        out = self.prune({'20261129-063101'}, spare=2**62)
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertEqual(self.olds(), [])
        self.assertIn('short of space', out)

    @unittest.skipIf(os.geteuid() == 0, 'root can read anything')
    def test_failed_copy_leaves_nothing_half_done(self):
        self.photos = True
        self.make('20261128-032457')
        self.make('20261129-063101')
        secret = self.builds / '20261128-032457' / 'unreadable'
        secret.write_text('y')
        secret.chmod(0)
        out = self.prune({'20261129-063101'})
        self.assertEqual(self.full(), ['20261129-063101'])
        self.assertEqual(self.olds(), [])
        self.assertIn('failed', out)

    def test_same_build_already_there_is_replaced(self):
        self.photos = True
        (self.old / '20261128-032457').mkdir(parents=True)
        (self.old / '20261128-032457' / 'stale').write_text('old')
        self.make('20261128-032457')
        self.make('20261129-063101')
        self.prune({'20261129-063101'})
        self.assertEqual(sorted(p.name for p in (self.old / '20261128-032457').iterdir()), ['library.sqlite'])




class DiskRoom(unittest.TestCase):
    """Before building, the nightly stops (and says why) when / can't hold another build plus DISK_FLOOR, and
    sends one note a week when it is getting close (2026-11-30)."""
    GB = 10**9

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.builds = Path(self.tmp.name) / 'build'
        (self.builds / '20261130-063103').mkdir(parents=True)
        (self.builds / '20261130-063103' / 'library.sqlite').write_bytes(b'x' * 1000)   # the build that stays
        (self.builds / '20261108-145143-sample').mkdir()
        (self.builds / '20261108-145143-sample' / 'big').write_bytes(b'x' * 5000)      # samples don't count
        self.note = Path(self.tmp.name) / 'disk-note'
        self.sent = []

    def tearDown(self):
        self.tmp.cleanup()

    def room(self, free, now=1_000_000_000.0):
        usage = mock.Mock(return_value=mock.Mock(free=free))
        with mock.patch.object(pipeline, 'BUILDS', self.builds), mock.patch.object(pipeline, 'DISK_NOTE', self.note), \
                mock.patch.object(pipeline, 'DISK_FLOOR', 400), mock.patch.object(pipeline, 'DISK_WARN', 300), \
                mock.patch.object(pipeline.shutil, 'disk_usage', usage), \
                mock.patch.object(pipeline.injection, 'notify', lambda t, b: self.sent.append((t, b))), \
                contextlib.redirect_stdout(io.StringIO()) as out:
            pipeline.disk_room(now=now)
        return out.getvalue()

    def test_plenty_of_room_says_nothing(self):
        out = self.room(free=1250 + 400 + 300)        # need 1000 x 1.25, floor 400, 300 to spare = no note
        self.assertIn('system disk:', out)
        self.assertEqual(self.sent, [])

    def test_too_full_stops_before_building_and_says_why(self):
        with self.assertRaises(SystemExit) as stop:
            self.room(free=1250 + 399)
        self.assertIn('too full', str(stop.exception))
        self.assertEqual([t for t, _ in self.sent], ['Library nightly: system disk too full'])

    def test_getting_close_notes_once_a_week(self):
        self.room(free=1250 + 400 + 100)
        self.room(free=1250 + 400 + 100, now=1_000_000_000.0 + 6 * 86400)
        self.assertEqual(len(self.sent), 1)
        self.room(free=1250 + 400 + 100, now=1_000_000_000.0 + 8 * 86400)
        self.assertEqual(len(self.sent), 2)
        self.assertIn('getting full', self.sent[0][0])

    def test_no_build_yet_needs_only_the_floor(self):
        import shutil
        shutil.rmtree(self.builds / '20261130-063103')
        self.room(free=400 + 300)
        self.assertEqual(self.sent, [])


if __name__ == '__main__':
    unittest.main()
