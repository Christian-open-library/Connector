"""Fetch each scanned work's word positions from the Internet Archive (_djvu.xml), kept gzipped in out/.
Resumable: a work with out/ID_djvu.xml.gz is skipped. Gentle: KB/s cap per download, a pause between items.
    python3 -I fetch.py [N_PARALLEL] [KBPS]
"""
import sys, os, re, json, gzip, sqlite3, subprocess, time, random, threading, xml.etree.ElementTree as ET
HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.environ.get('SCAN_WORDS') or '/mnt/photos/library-work/scan-words'   # big disk: about 11 GB with every scan (estimate from the first 740)
OUT, TMP, LOG = ROOT + '/out', ROOT + '/tmp', ROOT + '/fetch.log'
DB = os.path.join(os.path.dirname(os.path.dirname(HERE)), 'data/build/LATEST/library.sqlite')
PAR = int(sys.argv[1]) if len(sys.argv) > 1 else 2
KBPS = int(sys.argv[2]) if len(sys.argv) > 2 else 2000
os.makedirs(OUT, exist_ok=True); os.makedirs(TMP, exist_ok=True)
lock = threading.Lock()
def log(*a):
    with lock, open(LOG, 'a') as f: f.write(time.strftime('%m-%d %H:%M:%S ') + ' '.join(map(str, a)) + '\n')
def ids():
    c = sqlite3.connect('file:%s?mode=ro' % DB, uri=True); out = []
    for (u,) in c.execute("select source_url from works where source_url like 'https://archive.org/details/%'"):
        m = re.match(r'^https://archive\.org/details/([A-Za-z0-9][A-Za-z0-9._-]{0,150})/?$', u.strip())
        if m and m[1] not in out: out.append(m[1])
    return out
def curl(url, dest=None, rate=True):
    cmd = ['curl', '-sS', '-L', '--fail', '--max-time', '1800', '--retry', '3', '--retry-delay', '20', '-A', 'christian-open-library-scan-words']
    if rate: cmd += ['--limit-rate', '%dk' % KBPS]
    cmd += ['-o', dest or '-', url]
    r = subprocess.run(cmd, capture_output=True, timeout=2000)
    if r.returncode: raise RuntimeError('curl %d %s' % (r.returncode, r.stderr.decode()[:200]))
    return r.stdout
def one(ident):
    # The archive's own file, kept whole (gzipped): our serving copy is built from it in a separate step, so a change
    # to that copy never means fetching again.
    dest = OUT + '/' + ident + '_djvu.xml.gz'
    if os.path.exists(dest): return 'have'
    files = json.loads(curl('https://archive.org/metadata/%s/files' % ident, rate=False)).get('result') or []
    xml = [f for f in files if f.get('name', '').endswith('_djvu.xml')]
    if not xml:
        open(OUT + '/' + ident + '.none', 'w').close()   # not asked again (delete the file to ask again)
        return 'no word file'
    name = max(xml, key=lambda f: int(f.get('size') or 0))['name']
    tmp = TMP + '/' + ident + '.xml'
    try:
        curl('https://archive.org/download/%s/%s' % (ident, '/'.join(__import__('urllib.parse').parse.quote(x) for x in name.split('/'))), tmp)
        ET.parse(tmp)   # whole and well formed
        part = dest + '.part'
        with open(tmp, 'rb') as fi, gzip.open(part, 'wb', compresslevel=6) as fo:
            while True:
                chunk = fi.read(1 << 20)
                if not chunk: break
                fo.write(chunk)
        os.replace(part, dest)
        return 'ok %d KB, kept %d KB' % (os.path.getsize(tmp) // 1024, os.path.getsize(dest) // 1024)
    finally:
        if os.path.exists(tmp): os.remove(tmp)
def main():
    src = [l.strip() for l in open(os.environ['IDS'])] if os.environ.get('IDS') else ids()
    todo = [i for i in src if i and not os.path.exists(OUT + '/' + i + '_djvu.xml.gz') and not os.path.exists(OUT + '/' + i + '.none')]
    if os.environ.get('ONLY'): todo = todo[:int(os.environ['ONLY'])]
    random.Random(7).shuffle(todo)
    log('start', len(todo), 'to fetch,', PAR, 'at a time,', KBPS, 'KB/s each')
    it = iter(todo)
    def worker():
        for ident in it:
            for attempt in range(3):
                try: log(ident, one(ident)); break
                except Exception as e:
                    log(ident, 'ERROR', attempt, str(e)[:200]); time.sleep(60 * (attempt + 1))
            time.sleep(2)
    ts = [threading.Thread(target=worker) for _ in range(PAR)]
    [t.start() for t in ts]; [t.join() for t in ts]
    log('finished')
if __name__ == '__main__': main()
