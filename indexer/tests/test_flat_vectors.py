import hashlib
import os
import tempfile
import unittest
from pathlib import Path

import numpy as np

from indexer import embed


class FlatStore(unittest.TestCase):
    """The flat store must give exactly the cache's bytes, and fall back to the cache for anything else."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        os.environ['LIBRARY_BUILD_CACHE_DIR'] = self.tmp.name
        self.cache = embed.open_cache(Path(self.tmp.name) / 'emb.sqlite')
        rng = np.random.default_rng(1)
        self.keys = [hashlib.sha1(str(i).encode()).hexdigest() for i in range(300)]
        self.vecs = {k: rng.standard_normal(8).astype(np.float16).tobytes() for k in self.keys}
        self.cache.executemany('INSERT INTO vec VALUES (?,?)', self.vecs.items())
        self.cache.commit()

    def tearDown(self):
        del os.environ['LIBRARY_BUILD_CACHE_DIR']
        self.cache.close()
        self.tmp.cleanup()

    def test_same_bytes_with_and_without_the_flat_store(self):
        want = self.keys[::-1] + ['0' * 40]                  # one key nobody has
        X0, absent0 = embed.fill(want, 8, self.cache)        # no flat store yet: all from the cache
        half = self.keys[:150] + self.keys[:10]              # last build: half of them, with duplicates
        embed.save_flat(half, np.stack([np.frombuffer(self.vecs[k], np.float16) for k in half]), 8)
        X1, absent1 = embed.fill(want, 8, self.cache)
        self.assertEqual(X0.tobytes(), X1.tobytes())
        self.assertEqual(absent0, [300])
        self.assertEqual(absent1, [300])
        for i, k in enumerate(want[:-1]):
            self.assertEqual(X1[i].tobytes(), self.vecs[k])

    def test_update_flat_writes_what_save_flat_would(self):
        want = self.keys[100:] + self.keys[120:130]          # this build: some old, some new, duplicates
        for start in ('none', 'half', 'same'):
            p = embed.flat_path(8)
            p.unlink(missing_ok=True)
            if start == 'half':                              # last build: keys 0-149
                half = self.keys[:150]
                embed.save_flat(half, np.stack([np.frombuffer(self.vecs[k], np.float16) for k in half]), 8)
            if start == 'same':
                embed.update_flat(want, 8, self.cache)
            X, row, absent = embed.update_flat(want, 8, self.cache, chunk=7)
            self.assertEqual(absent, [])
            for i, k in enumerate(want):
                self.assertEqual(X[row[i]].tobytes(), self.vecs[k])
            got = p.read_bytes()
            del X
            embed.save_flat(want, np.stack([np.frombuffer(self.vecs[k], np.float16) for k in want]), 8)
            self.assertEqual(got, p.read_bytes(), start)

    def test_update_flat_keeps_the_old_store_when_a_vector_is_missing(self):
        embed.save_flat(self.keys, np.stack([np.frombuffer(self.vecs[k], np.float16) for k in self.keys]), 8)
        before = embed.flat_path(8).read_bytes()
        X, row, absent = embed.update_flat(self.keys[:5] + ['0' * 40, self.keys[9]], 8, self.cache)
        self.assertIsNone(X)
        self.assertEqual(absent, [5])
        self.assertEqual(before, embed.flat_path(8).read_bytes())
        self.assertFalse(embed.flat_path(8).with_suffix('.tmp').exists())

    def test_a_damaged_flat_store_is_ignored(self):
        embed.save_flat(self.keys, np.stack([np.frombuffer(self.vecs[k], np.float16) for k in self.keys]), 8)
        p = embed.flat_path(8)
        p.write_bytes(p.read_bytes()[:-5])
        self.assertIsNone(embed.open_flat(8))
        X, absent = embed.fill(self.keys, 8, self.cache)
        self.assertEqual(absent, [])
        self.assertEqual(X[7].tobytes(), self.vecs[self.keys[7]])


class CachePages(unittest.TestCase):
    """A new cache uses 16 KB pages, so a 512-dim float16 row fits in its page (no overflow page per row)."""

    def test_new_cache_is_compact(self):
        with tempfile.TemporaryDirectory() as d:
            db = embed.open_cache(Path(d) / 'emb.sqlite')
            self.assertEqual(db.execute('PRAGMA page_size').fetchone()[0], 16384)
            rows = [(hashlib.sha1(str(i).encode()).hexdigest(), os.urandom(1024)) for i in range(2000)]
            db.executemany('INSERT INTO vec VALUES (?,?)', rows)
            db.commit()
            db.execute('PRAGMA wal_checkpoint(TRUNCATE)')
            size = db.execute('PRAGMA page_count').fetchone()[0] * 16384
            db.close()
            self.assertLess(size / len(rows), 1600)            # 4 KB pages gave ~4,600 bytes a row
            again = embed.open_cache(Path(d) / 'emb.sqlite')
            self.assertEqual(again.execute('SELECT count(*) FROM vec').fetchone()[0], 2000)
            again.close()


if __name__ == '__main__':
    unittest.main()
