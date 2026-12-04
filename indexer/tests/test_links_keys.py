"""deploy/links.py keeps keys for church tools (KeyApi) apart from personal connector links in the server copy."""
import hashlib
import importlib.util
import json
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class mock_argv:
    def __init__(self, argv):
        self.argv = argv

    def __enter__(self):
        import sys
        self.old, sys.argv = sys.argv, self.argv

    def __exit__(self, *exc):
        import sys
        sys.argv = self.old


def links():
    spec = importlib.util.spec_from_file_location('links', ROOT / 'deploy/links.py')
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


class KeysApart(unittest.TestCase):
    def test_server_copy_splits_keys_from_links(self):
        data = {'links': [
            {'id': 'l1a2b3c', 'name': 'Ben', 'key': 'a' * 43, 'calls_per_day': 500, 'calls_per_minute': 30, 'revoked': None}],
            'keys': [
            {'id': 'k1a2b3c', 'name': 'Tool', 'key': 'colk_' + 'b' * 43, 'calls_per_day': 100, 'calls_per_minute': 10,
             'revoked': None},
            {'id': 'k4d5e6f', 'name': 'Old tool', 'key': 'colk_' + 'c' * 43, 'calls_per_day': 100,
             'calls_per_minute': 10, 'revoked': '2026-12-01'}]}
        out = json.loads(links().server_json(data))
        self.assertEqual(['l1a2b3c'], [l['id'] for l in out['links']])
        self.assertEqual(['k1a2b3c'], [k['id'] for k in out['api_keys']], 'a withdrawn key is not sent')
        self.assertEqual(hashlib.sha256(('colk_' + 'b' * 43).encode()).hexdigest(), out['api_keys'][0]['sha256'])
        self.assertNotIn('colk_', json.dumps(out), 'hashes only, no keys or names')
        self.assertNotIn('Tool', json.dumps(out))

    def test_add_key_keeps_keys_out_of_the_links_list(self):
        # A copy of links.py from before keys (another worktree) reads only data['links']; a key there would make
        # the server refuse every personal link (Links::parse takes only ids starting with l).
        import contextlib, io, sys, tempfile
        mod = links()
        with tempfile.TemporaryDirectory() as tmp:
            mod.LOCAL = Path(tmp) / 'links.json'
            mod.LOCAL.write_text(json.dumps({'links': [{'id': 'l1a2b3c', 'name': 'Ben', 'key': 'a' * 43,
                'calls_per_day': 500, 'calls_per_minute': 30, 'created': '2026-11-09', 'revoked': None}]}))
            mod.push = lambda data: None
            out = io.StringIO()
            with mock_argv(['links.py', 'add-key', 'Church tool']), contextlib.redirect_stdout(out):
                mod.main()
            data = json.loads(mod.LOCAL.read_text())
            self.assertEqual(['l1a2b3c'], [l['id'] for l in data['links']])
            self.assertEqual(1, len(data['keys']))
            key = data['keys'][0]
            self.assertTrue(key['id'].startswith('k') and key['key'].startswith('colk_'))
            self.assertEqual((100, 10), (key['calls_per_day'], key['calls_per_minute']))
            self.assertIn(key['key'], out.getvalue(), 'printed once for Matt')
            with mock_argv(['links.py', 'revoke', 'Church tool']), contextlib.redirect_stdout(io.StringIO()):
                mod.main()
            self.assertEqual([], json.loads(mod.server_json(json.loads(mod.LOCAL.read_text())))['api_keys'])

    def test_key_shape_matches_the_server(self):
        php = (ROOT / 'plugin/col-library-connector/src/KeyApi.php').read_text()
        pattern = re.search(r"KEY_PATTERN = '/(.*?)/D'", php).group(1)
        import secrets
        self.assertRegex('colk_' + secrets.token_urlsafe(32), pattern)


if __name__ == '__main__':
    unittest.main()
