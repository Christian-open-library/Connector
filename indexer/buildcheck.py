"""After a build: report works that lost text without anyone saying so. Warns only, never stops a build.

    python -m indexer.buildcheck BUILD_DIR [PREVIOUS_BUILD_DIR]

Four checks (the 2026-11-29 audit, where a stale public catalog made complete books look cut short):
  1. a work whose repo part files did not all produce passages (a part file skipped or unreadable);
  2. a work with no passages, or one whose repo text is far longer than its passages hold;
  3. a book file in the repo that no catalog row points at (it can never reach the library), and a
     catalog row with no work in the build that is not held back;
  4. against the previous build: works gone, and works that lost a quarter or more of their passages.

A deliberate removal in the books repo shows up in check 4 for one night; that is the point: every loss
is listed once, by name, in the update log, and anything new since the last check goes into the next
alert digest. The full list goes to data/logs/build-check-<build>.txt.

Kept out of corpus.py and build_db.py: those two are in the per-work cache key (indexer/buildcache.py).
"""
from __future__ import annotations

import os
import sqlite3
import sys
from pathlib import Path

from . import corpus

# Top folders of the books repo that hold books (others hold tools and docs).
BOOK_FOLDERS = ('ArchiveLibrary', 'CCEL_Library', 'ChurchFathers', 'Contributed', 'Creeds', 'Denominations',
                'DocSouth', 'EEBO-TCP', 'PublicDomainLibrary', 'StandardEbooks')
# Repo bytes per passage above this: much of the work's text never became a passage. Passages run
# about 1,000-2,300 characters; markdown, notes and front matter add a little.
MAX_BYTES_PER_PASSAGE = 12_000
MIN_BYTES_FOR_RATIO = 60_000
DROP_SHARE = 0.25          # a work that lost this share of its passages since the last build
DROP_MIN = 20              # ... and at least this many
SHOW = 40                  # lines per check in the update log; the file has them all


def _works(db_path: Path) -> dict[str, tuple[int, int]]:
    """key -> (work id, passages) of a build."""
    db = sqlite3.connect(f'file:{db_path}?mode=ro', uri=True)
    try:
        return {k: (i, n or 0) for i, k, n in db.execute('SELECT id, key, n_passages FROM works')}
    finally:
        db.close()


def _parts_seen(db_path: Path) -> dict[int, int]:
    """work id -> number of distinct part files that produced passages."""
    db = sqlite3.connect(f'file:{db_path}?mode=ro', uri=True)
    try:
        return dict(db.execute('SELECT work_id, count(DISTINCT part) FROM passages GROUP BY work_id'))
    finally:
        db.close()


def _size(repo: Path, rels: list[str]) -> int:
    n = 0
    for rel in rels:
        try:
            n += os.path.getsize(corpus.repo_file(repo, rel))
        except (corpus.UnsafePath, OSError):
            pass
    return n


def repo_book_files(repo: Path) -> set[str]:
    """Main book files in the repo (part files and READMEs left out), as repo-relative paths."""
    out = set()
    for top in BOOK_FOLDERS:
        base = repo / top
        if not base.is_dir():
            continue
        for dirpath, dirnames, filenames in os.walk(base):
            dirnames[:] = [d for d in dirnames if not d.startswith('.')]
            for name in filenames:
                if not name.endswith('.md') or corpus.PART_RE.match(name) or name.lower() in (
                        'readme.md', 'index.md', 'contributing.md', 'agents.md', 'claude.md'):
                    continue
                out.add(os.path.relpath(os.path.join(dirpath, name), repo).replace(os.sep, '/'))
    return out


def check(build_dir: Path, repo: Path, previous: Path | None = None, held: set[str] | None = None
          ) -> dict[str, list[str]]:
    """The problems found, by check name. Empty lists when all is well."""
    held = held or set()
    db_path = build_dir / 'library.sqlite'
    works = _works(db_path)
    parts_seen = _parts_seen(db_path)
    rows = corpus.load_catalog(repo)
    catalog_keys = {r.get('File') for r in rows if r.get('File')}
    out: dict[str, list[str]] = {'parts': [], 'text': [], 'uncatalogued': [], 'unbuilt': [], 'lost': []}

    for key, (wid, n) in sorted(works.items()):
        if key not in catalog_keys:      # licensed shelf and other non-repo works
            continue
        files = corpus.part_files(repo, key) or [key]
        got = parts_seen.get(wid, 0)
        if got < len(files):
            out['parts'].append(f'{key}: {got} of {len(files)} part files produced passages')
        size = _size(repo, files)
        if n == 0:
            out['text'].append(f'{key}: no passages from {size:,} bytes')
        elif size >= MIN_BYTES_FOR_RATIO and size / n > MAX_BYTES_PER_PASSAGE:
            out['text'].append(f'{key}: {n:,} passages from {size:,} bytes ({size // n:,} bytes each)')

    for key in sorted(repo_book_files(repo) - catalog_keys):
        out['uncatalogued'].append(f'{key}: in the repo, in no catalog row ({_size(repo, [key]):,} bytes)')
    for key in sorted(catalog_keys - set(works) - held):
        out['unbuilt'].append(f'{key}: in the catalog, not in the build')

    if previous and (previous / 'library.sqlite').exists():
        before = _works(previous / 'library.sqlite')
        for key in sorted(set(before) - set(works)):
            out['lost'].append(f'{key}: gone ({before[key][1]:,} passages last build)'
                               + (' (held back)' if key in held else ''))
        for key in sorted(set(before) & set(works)):
            was, now = before[key][1], works[key][1]
            if was - now >= DROP_MIN and now < was * (1 - DROP_SHARE):
                out['lost'].append(f'{key}: {was:,} -> {now:,} passages')
    return out


TITLES = {
    'parts': 'part files that produced no passages',
    'text': 'works with no or too few passages for their size',
    'uncatalogued': 'book files no catalog row points at',
    'unbuilt': 'catalog rows missing from the build',
    'lost': 'works gone or shrunk since the last build',
}


def report(found: dict[str, list[str]], log_file: Path | None = None) -> str:
    """Prints the warnings (at most SHOW lines per check) and writes them all to log_file."""
    total = sum(len(v) for v in found.values())
    head = 'build check: ok' if not total else 'build check: ' + ', '.join(
        f'{len(v)} {TITLES[k]}' for k, v in found.items() if v)
    print(head, flush=True)
    full = [head]
    for k, lines in found.items():
        if not lines:
            continue
        full.append(f'\n{TITLES[k]} ({len(lines)}):')
        full += ['  ' + line for line in lines]
        for line in lines[:SHOW]:
            print(f'warning: build check, {TITLES[k]}: {line}', file=sys.stderr, flush=True)
        if len(lines) > SHOW:
            print(f'warning: build check: {len(lines) - SHOW} more in {log_file}', file=sys.stderr, flush=True)
    if log_file:
        log_file.parent.mkdir(parents=True, exist_ok=True)
        log_file.write_text('\n'.join(full) + '\n', encoding='utf-8')
    return head


def alert_new(found: dict[str, list[str]], log_file: Path, previous_log: Path | None) -> int:
    """One digest alert (indexer/injection.notify) when this check found lines the last one did not.
    Returns the number of new lines."""
    from . import injection
    seen = set()
    if previous_log and previous_log.exists():
        seen = {line.strip() for line in previous_log.read_text(encoding='utf-8').splitlines()}
    new = [(k, line) for k, lines in found.items() for line in lines if line.strip() not in seen]
    if new:
        kinds = sorted({TITLES[k] for k, _ in new})
        injection.notify(f'Library build check: {len(new)} new warning(s)',
                         f'{"; ".join(kinds)}. First: {new[0][1][:200]}. Full list: {log_file}')
    return len(new)


def run(build_dir: Path, repo: Path, previous: Path | None, held: set[str], logs: Path) -> None:
    """The nightly's call: check, report, and alert on anything new since the last build's check."""
    if previous is None or not (previous / 'library.sqlite').exists():
        print(f'build check: no previous build to compare with ({previous})', flush=True)
        previous = None
    found = check(build_dir, repo, previous, held)
    log_file = logs / f'build-check-{build_dir.name}.txt'
    report(found, log_file)
    alert_new(found, log_file, logs / f'build-check-{previous.name}.txt' if previous else None)


def main(argv=None) -> None:
    from . import injection
    from .pipeline import DATA, REPO
    args = (argv if argv is not None else sys.argv[1:])
    if not args or len(args) > 2:
        raise SystemExit(__doc__)
    build_dir = Path(args[0])
    previous = Path(args[1]) if len(args) > 1 else None
    run(build_dir, REPO, previous, set(injection.load_held()), DATA / 'logs')


if __name__ == '__main__':
    main()
