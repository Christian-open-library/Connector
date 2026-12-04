"""Our serving copy of one scan's word positions, built from the archive's _djvu.xml (kept gzipped in out/).
    python3 -I book.py ID [ID ...]        (or ALL=1) -> book/ID.scan

ID.scan: one line of JSON (the index), then zlib blobs:
  index  {"v":1,"id":ID,"text":[off,len],"pages":[[leaf,width,height,off,len,rot],...]}   offsets after the index line;
         rot 90 or 270 for a page scanned sideways (a microfilm frame): the picture is turned that far clockwise to
         read, and width, height and every box are already of the page turned upright
  text   the book's words for searching, one line per page in index order: each word lowercased, long s as s, only
         its letters and digits (any alphabet), split at hyphens and dashes, single spaces between words
  page   JSON [[l,t,r,b,line], ...], one per search word in order, line numbered from 0 down the page; a word
         broken over two lines ("crea-" "tion") is one search word with its second part's box after: [...,l,t,r,b,line]
         (a word the search splits at a hyphen inside a line gives each part the whole word's box)
"""
import sys, os, re, gzip, json, zlib, unicodedata, xml.etree.ElementTree as ET
ROOT = os.environ.get('SCAN_WORDS') or '/mnt/photos/library-work/scan-words'
os.makedirs(ROOT + '/book', exist_ok=True)
SPLIT = re.compile(r'[\s‐-―-]+')
def norm_word(w):
    w = w.lower().replace('ſ', 's')
    return ''.join(ch for ch in w if unicodedata.category(ch)[0] in 'LN')
def norm_tokens(s):
    """The search words of a text, the same way on both sides (see Scan.php)."""
    return [t for t in (norm_word(x) for x in SPLIT.split(s)) if t]
def turn(raw):
    """0, or how far clockwise a sideways page's picture must turn to read: from which way the words run along lines."""
    run = {'right': 0, 'down': 0, 'up': 0}
    for (_, a, la), (_, b, lb) in zip(raw, raw[1:]):
        if la != lb: continue
        dx, dy = b[0] - a[0], b[1] - a[1]
        if abs(dx) > abs(dy): run['right'] += dx > 0
        elif dy > 0: run['down'] += 1
        else: run['up'] += 1
    n = sum(run.values())
    if n < 10: return 0
    return 270 if run['down'] > n * .6 else 90 if run['up'] > n * .6 else 0
def build(ident):
    src = '%s/out/%s_djvu.xml.gz' % (ROOT, ident)
    pages, texts = [], []
    with gzip.open(src) as f:
        for ev, el in ET.iterparse(f, events=('end',)):
            if el.tag != 'OBJECT': continue
            m = re.search(r'_(\d+)\.djvu$', el.get('usemap') or '')
            leaf = int(m.group(1)) if m else len(pages) + 1
            w, h = int(el.get('width') or 0), int(el.get('height') or 0)
            raw, k = [], 0   # (text, box, line number) in reading order
            for par in el.iter('PARAGRAPH'):
                for line in par.iter('LINE'):
                    n0 = len(raw)
                    for wd in line.iter('WORD'):
                        try: l, b, r, t = (int(v) for v in (wd.get('coords') or '').split(',')[:4])
                        except ValueError: continue
                        if (wd.text or '').strip(): raw.append(((wd.text or '').strip(), [l, t, r, b], k))
                    if len(raw) > n0: k += 1
            rot = turn(raw)
            if rot:
                W, H = w, h
                raw = [(t, [b[1], W - b[2], b[3], W - b[0]] if rot == 270 else [H - b[3], b[0], H - b[1], b[2]], n) for t, b, n in raw]
                w, h = H, W
            # A word broken at a line's end ("crea-" / "tion") is one word, as the library's text has it.
            boxes, words, i = [], [], 0
            while i < len(raw):
                txt, box, ln = raw[i]; extra = []
                if txt[-1:] in '-\u00ac' and i + 1 < len(raw) and raw[i + 1][2] != ln and norm_word(txt[:-1]):
                    txt = txt[:-1] + raw[i + 1][0]; extra = raw[i + 1][1] + [raw[i + 1][2]]; i += 1
                for tok in norm_tokens(txt):
                    boxes.append(box + [ln] + extra); words.append(tok)
                i += 1
            el.clear()
            if words:
                pages.append([leaf, w, h, rot, zlib.compress(json.dumps(boxes, separators=(',', ':')).encode(), 9)])
                texts.append(' '.join(words))
    text = zlib.compress('\n'.join(texts).encode('utf8'), 9)
    off, idx = len(text), []
    for leaf, w, h, rot, blob in pages:
        idx.append([leaf, w, h, off, len(blob), rot]); off += len(blob)
    head = json.dumps({'v': 1, 'id': ident, 'text': [0, len(text)], 'pages': idx}, separators=(',', ':')).encode()
    dest = '%s/book/%s.scan' % (ROOT, ident)
    with open(dest + '.part', 'wb') as f:
        f.write(head + b'\n'); f.write(text)
        for p in pages: f.write(p[4])
    os.replace(dest + '.part', dest)
    return len(pages), os.path.getsize(dest)
if __name__ == '__main__':
    ids = sys.argv[1:] or [f[:-len('_djvu.xml.gz')] for f in sorted(os.listdir(ROOT + '/out')) if f.endswith('_djvu.xml.gz')]
    for i in ids:
        if os.environ.get('SKIP') and os.path.exists('%s/book/%s.scan' % (ROOT, i)): continue
        try: n, size = build(i); print(i, n, 'pages', size // 1024, 'KB', flush=True)
        except Exception as e: print(i, 'ERROR', e, flush=True)
