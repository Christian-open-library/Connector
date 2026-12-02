"""End-to-end build: corpus -> database -> embeddings -> vector index -> checks.

    python -m indexer.pipeline build                  # full build (needs the Voyage key)
    python -m indexer.pipeline build --sample 40 --fake   # small offline build for tests
    python -m indexer.pipeline nightly                # pull the repo; rebuild + deploy if it changed
    python -m indexer.pipeline verify BUILD_DIR
"""
from __future__ import annotations

import argparse
import contextlib
import json
import os
import shutil
import sqlite3
import subprocess
import sys
import zlib
from datetime import datetime, timezone
from pathlib import Path

from . import build_db, buildcheck, corpus, embed, injection, ivf, references
from .modernize import DATA, build_lexicon

ROOT = Path(__file__).resolve().parent.parent
REPO = Path.home() / 'library-work/books'
# The licensed shelf: present-day documents used by permission (private repo mattm4444/licensed-library; never
# copied into the books repo or anything library members can read). Built into the index beside the books.
LICENSED = Path(os.environ.get('COL_LICENSED', '/mnt/photos/library-work/licensed'))
BUILDS = DATA / 'build'
DEPLOYED = DATA / 'deployed-office.json'   # written by deploy/deploy-office.sh


def step(what: str) -> None:
    """A timestamped line in the update log, so each step's time can be read off it."""
    try:        # free space on the system disk at each step, so a build's peak can be read off the log
        room = f' ({shutil.disk_usage(BUILDS).free / 1e9:.1f} GB free on /)'
    except OSError:
        room = ''
    print(f'--- {datetime.now().strftime("%H:%M:%S")} {what}{room}', flush=True)


def verify(build_dir: Path) -> dict:
    """Sanity checks on a finished build; raises SystemExit on failure."""
    db = sqlite3.connect(f'file:{build_dir / "library.sqlite"}?mode=ro', uri=True)
    meta = dict(db.execute('SELECT key, value FROM meta'))
    n = db.execute('SELECT count(*) FROM passages').fetchone()[0]
    n_vec = db.execute('SELECT count(*) FROM passages WHERE vec_pos IS NOT NULL').fetchone()[0]
    dims = int(meta.get('embed_dims', 0))
    problems = []
    if n == 0:
        problems.append('no passages')
    if n_vec != n:
        problems.append(f'{n - n_vec} passages have no vector')
    vb = build_dir / 'vectors.bin'
    ib = build_dir / 'ids.bin'
    if not vb.exists() or vb.stat().st_size != n_vec * dims:
        problems.append('vectors.bin size mismatch')
    if not ib.exists() or ib.stat().st_size != n_vec * 4:
        problems.append('ids.bin size mismatch')
    k = db.execute('SELECT count(*), sum(count) FROM ivf').fetchone()
    if k[1] != n_vec:
        problems.append(f'ivf lists hold {k[1]} rows, expected {n_vec}')
    hits = db.execute("SELECT count(*) FROM passages_fts WHERE passages_fts MATCH '\"grace\"'").fetchone()[0]
    if hits == 0:
        problems.append('full-text search finds nothing for "grace"')
    row = db.execute('SELECT text FROM passages LIMIT 1').fetchone()
    zlib.decompress(row[0]).decode('utf-8')
    integrity = db.execute('PRAGMA quick_check').fetchone()[0]
    if integrity != 'ok':
        problems.append(f'quick_check: {integrity}')
    db.close()
    # The server runs SQLite 3.37.2; prove that version reads this build (FTS5 + reference tables).
    old_sqlite = ROOT / 'tools/sqlite-3.37.2/sqlite3-3.37.2'
    if old_sqlite.exists():
        probe = ("select count(*) from passages_fts where passages_fts match '\"grace\"';"
                 "select count(*) from works_fts where works_fts match '\"god\"';"
                 "select count(*) from scripture_refs where book=43 and chapter=3;"
                 "select count(*) from dictionary where norm='grace';"
                 "select count(*) from bible where translation='kjv' and book=1;")
        r = subprocess.run([str(old_sqlite), '-readonly', str(build_dir / 'library.sqlite'), probe],
                           capture_output=True, text=True, timeout=600)
        if r.returncode != 0 or 'Error' in r.stderr:
            problems.append(f'SQLite 3.37.2 cannot read the build: {r.stderr.strip()[:300]}')
        else:
            print('SQLite 3.37.2 check ok:', ' '.join(r.stdout.split()))
    if problems:
        raise SystemExit(f'verify failed for {build_dir}: ' + '; '.join(problems))
    print(f'verify ok: {n} passages, {k[0]} lists, {hits} passages mention grace')
    return meta


def licensed_root(required: bool) -> Path | None:
    """The licensed shelf, or None (with a warning) when it is missing; the nightly requires it, so a build
    never drops the shelf because a disk was not mounted."""
    if (LICENSED / '.git').is_dir():
        return LICENSED
    if required:
        raise SystemExit(f'the licensed shelf {LICENSED} is missing; nothing was built')
    print(f'warning: no licensed shelf at {LICENSED}; building without it', file=sys.stderr, flush=True)
    return None


@contextlib.contextmanager
def leaving_out(held: dict, roots: dict):
    """While this is open, the works in held (key -> record) are not part of the library that build_db
    reads, so nothing of them reaches the build. Yields {key: fingerprint} of the works left out. A held
    work whose files or catalog row changed since it was held is not left out: it is built and scanned again
    (it is in .changed of what is yielded, and parse_and_hold then takes it out again whatever the scan
    says: a held work never goes live by itself). A held work Matt has released (injection.released) is
    built too, while its files are still the ones that scanned clean (.released).

    Done here, around corpus.iter_works and corpus.licensed_works, and not as a parameter of build_db.build,
    because build_db.py and corpus.py are in the per-work cache key (indexer/buildcache.py): editing them
    empties the cache and costs a cold run. Make it a parameter the next time those files change anyway."""
    class Left(dict):
        pass
    left = Left()
    left.changed, left.released = {}, set()

    def keep(work) -> bool:
        rec = held.get(work.key)
        if rec is None:
            return True
        fp = injection.fingerprint(roots.get(work.root), work)
        if rec.get('fingerprint') and fp and fp != rec['fingerprint']:
            print(f'held-back work changed, checking it again (it stays held): {work.key!r}', flush=True)
            left.changed[work.key] = fp
            return True
        if injection.released(rec) and fp and fp == rec['fingerprint']:
            print(f'held-back work released by Matt, back in the build: {work.key!r}', flush=True)
            left.released.add(work.key)
            return True
        left[work.key] = fp
        return False

    iter_works, licensed_works = corpus.iter_works, corpus.licensed_works
    corpus.iter_works = lambda *a, **k: (w for w in iter_works(*a, **k) if keep(w))
    corpus.licensed_works = lambda *a, **k: [w for w in licensed_works(*a, **k) if keep(w)]
    try:
        yield left
    finally:
        corpus.iter_works, corpus.licensed_works = iter_works, licensed_works


def parse_and_hold(out: Path, sample: int, processes: int, licensed: Path | None) -> None:
    """Builds library.sqlite in out without the held-back works, scans it for text aimed at an AI
    (indexer/injection.py; THREAT-MODEL.md, T3) and, when a work has a hit that is not allowed, holds that
    work back too: the database is built again without it. Raises SystemExit when the hits look like more
    than a stray sentence (injection.why_stop): nothing is deployed then."""
    # Sample builds hold only part of the library: they keep their own list, and send no alerts.
    path = injection.HELD.with_name('held-back-sample.json') if sample else injection.HELD
    roots = {'': REPO, 'licensed': licensed}
    allowed = injection.load_allow()
    held = injection.load_held(path)
    for key in [k for k, r in held.items() if injection.all_allowed(k, r, allowed)]:
        print(f'held-back work allowed, back in the build: {key!r}', flush=True)
        del held[key]
    with leaving_out(held, roots) as left:
        build_db.build(REPO, out, sample, processes, licensed, use_cache=not sample)
    step('injection check')
    hits = injection.flagged(out, allowed)
    stop = injection.why_stop(hits, held, {**left, **left.changed})
    if stop:
        raise SystemExit(f'injection check: {stop}; nothing was deployed. Read the HIT lines above, then fix '
                         f'the books or add lines to {injection.ALLOW} (on Matt\'s word only)')
    now = injection.record(hits, held, left, changed=left.changed)
    for key in sorted(set(held) - set(now)):
        print(f'no longer held back ({"released by Matt" if key in left.released else "gone from the library"}): '
              f'{key!r}', flush=True)
    injection.save_held(now, path)      # before the second pass: a run cut off here starts with the list
    # Out again: the works just flagged, and every held work that was scanned again because it changed,
    # clean or not (its record has no fingerprint yet, so it is left out whatever its files say).
    again = sorted(set(hits) | (set(left.changed) & set(now)))
    if again:
        for key, rows in sorted(hits.items()):
            print(f'HELD BACK: {key!r}: ' + '; '.join(f'{r[0]} in {r[1]} {r[2]}' for r in rows), flush=True)
        for key in sorted(set(again) - set(hits)):
            print(f'STILL HELD BACK: {key!r} changed and scans clean now; it waits for Matt\'s "release"', flush=True)
        step(f'parse again without the {len(again)} flagged or changed work(s)')
        shutil.rmtree(out)
        with leaving_out({**now, **{k: {} for k in again}}, roots) as left:
            build_db.build(REPO, out, sample, processes, licensed, use_cache=not sample)
        missing = sorted(set(again) - set(left))
        if missing:     # (cannot happen: the same catalog was just read)
            raise SystemExit(f'injection check: could not leave out {missing!r}; nothing was deployed')
        for key in again:
            now[key]['fingerprint'] = left[key]
        injection.save_held(now, path)
    print(f'injection check: {len(now)} work(s) held back' + (f', {len(hits)} of them new' if hits else ''), flush=True)
    if not sample:
        injection.send_alerts(now, path)


def build(sample: int, fake: bool, max_dollars: float, processes: int, licensed: Path | None = None) -> Path:
    if not (DATA / 'lexicon.tsv').exists():
        build_lexicon(REPO)
    stamp = datetime.now(timezone.utc).strftime('%Y%m%d-%H%M%S')
    out = BUILDS / (stamp + ('-sample' if sample else '') + ('-fake' if fake else ''))
    try:
        step('parse works, build library.sqlite')
        parse_and_hold(out, sample, processes, licensed)
        step('references')
        references.build(out, REPO, processes, use_cache=not sample)
        if not fake:
            step('embed new passages')
            embed.run(out, dry_run=False, max_dollars=max_dollars, workers=4,
                      model=embed.DOC_MODEL, dims=embed.DIMS)
        step('vector index')
        ivf.build(out, fake=fake, k=2048, sample=200_000, iters=12, save_flat=not sample)
        step('verify')
        verify(out)
    except BaseException:
        # A failed build is never deployed: do not leave its (multi-GB) directory behind.
        shutil.rmtree(out, ignore_errors=True)
        raise
    build_db.save_ids(out)      # new work ids become permanent only with a good build
    latest = BUILDS / ('LATEST-sample' if sample else 'LATEST')
    tmp = latest.with_name(latest.name + '.tmp')
    if tmp.is_symlink() or tmp.exists():
        tmp.unlink()
    tmp.symlink_to(out.name)
    os.replace(tmp, latest)
    return out


def head(repo: Path) -> str:
    return subprocess.run(['git', '-C', str(repo), 'rev-parse', 'HEAD'], capture_output=True,
                          text=True, check=True).stdout.strip()


def ready_main(repo: Path) -> None:
    """Put a books clone on origin/main for the build, or stop the build (THREAT-MODEL B4).

    Uncommitted or untracked files stop it (someone's unsaved work). A clean clone left on another branch
    (a session that forgot to switch back; the 2026-11-21 nightly built nothing because of one) is switched
    back to main: that branch keeps its commits, so nothing is lost. Then main is pulled fast-forward only.
    """
    def git(*a):
        return subprocess.run(['git', '-C', str(repo), *a], capture_output=True, text=True).stdout.strip()
    if git('status', '--porcelain'):
        raise SystemExit(f'{repo} has uncommitted or untracked files; nothing was built')
    branch = git('rev-parse', '--abbrev-ref', 'HEAD')
    if branch != 'main':
        sw = subprocess.run(['git', '-C', str(repo), 'switch', '-q', 'main'], capture_output=True, text=True)
        if sw.returncode != 0:
            raise SystemExit(f'{repo} is on {branch} and could not switch to main ({sw.stderr.strip()[:200]}); '
                             'nothing was built')
        print(f'{repo} was on {branch} with nothing uncommitted; switched back to main')
    if git('rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}') != 'origin/main':
        raise SystemExit(f'{repo} main does not track origin/main; nothing was built')
    subprocess.run(['git', '-C', str(repo), 'pull', '--ff-only', '-q', 'origin', 'main'], check=True)
    if git('rev-parse', 'HEAD') != git('rev-parse', 'origin/main'):
        raise SystemExit(f'{repo} HEAD is not origin/main after the pull; nothing was built')


def nightly(max_dollars: float):
    # Who may sign in: refreshed every night, even when the books didn't change. A failure here is
    # reported but doesn't stop the rebuild (yesterday's list stays on the server).
    try:
        m = subprocess.run(['bash', str(ROOT / 'deploy/deploy-office.sh'), 'members'], capture_output=True, text=True,
                           timeout=900)
    except subprocess.TimeoutExpired:
        m = subprocess.CompletedProcess([], 124, '', 'members push took longer than 15 minutes; stopped')
    print('members: ' + ((m.stdout or m.stderr).strip().splitlines() or ['no output'])[-1][:200])
    if m.returncode != 0 or m.stderr.strip():
        print('members push said:\n' + m.stderr.strip()[-2000:])
    su = subprocess.run(['python3', '-I', str(ROOT / 'deploy/members.py'), 'signups'], capture_output=True, text=True)
    if su.returncode == 0 and su.stdout.strip():
        print(su.stdout.strip().splitlines()[0][:200])
    # Build only reviewed main (THREAT-MODEL B4): the clone must be on main, tracking origin/main, with
    # nothing uncommitted or untracked, or nothing is built. The same for the licensed shelf (Matt's private repo).
    licensed = licensed_root(required=True)
    for repo in (REPO, licensed):
        ready_main(repo)
    now, now_licensed = head(REPO), head(licensed)
    last = json.loads(DEPLOYED.read_text()) if DEPLOYED.exists() else {}
    # A held-back work whose hits Matt has allowed, or that he has released, rejoins the library tonight,
    # even with no new books.
    held, allowed = injection.load_held(), injection.load_allow()
    injection.send_alerts(held)      # (an alert that could not be sent last night)
    released = injection.wants_build(held, allowed)
    # COL_FORCE=1 (deploy/update.sh by hand): rebuild anyway, for a change in the build code alone.
    force = os.environ.get('COL_FORCE') == '1'
    if last.get('repo_commit') == now and last.get('licensed_commit') == now_licensed and not released and not force:
        print(f'books repo unchanged at {now[:10]}, licensed shelf at {now_licensed[:10]}; nothing to do')
        return
    # Before building too: a run that stops before the deploy (the injection check, the spend cap)
    # never reaches the prune below, and unpruned builds filled the system disk on 2026-11-14.
    prune_builds(keep={last.get('build')})
    disk_room()
    out = build(sample=0, fake=False, max_dollars=max_dollars, processes=3, licensed=licensed)
    # Works that lost parts or text, repo books no catalog row reaches, and losses since the last build
    # (indexer/buildcheck.py). Warnings only, plus a digest alert for new ones: a deliberate removal must not
    # stop the nightly.
    step('build check')
    try:
        previous = BUILDS / last['build'] if last.get('build') else None
        buildcheck.run(out, REPO, previous, set(injection.load_held()), DATA / 'logs')
    except Exception as e:      # noqa: BLE001 (a broken check never stops the deploy)
        print(f'warning: build check could not run ({type(e).__name__}: {str(e)[:200]})', file=sys.stderr, flush=True)
    # The office server (mcp.christianopenlibrary.org).
    step('deploy to the office server')
    subprocess.run(['bash', str(ROOT / 'deploy/deploy-office.sh'), 'build', str(out)], check=True)
    # Again, so tonight's embedding cost is on the public cost card (deploy/funding.py) by morning.
    subprocess.run(['bash', str(ROOT / 'deploy/deploy-office.sh'), 'members'], capture_output=True, text=True)
    prune_builds(keep={out.name})
    step('public catalog')
    propose_catalog(REPO, ORG_REPO)
    step('done')


# The organization's public profile repo (Christian-open-library/.github): its catalog.csv lists every work.
# Refreshed by hand until 2026-11-30, it went 4,700 works stale. Matt chose (11-30): the nightly opens a pull
# request when the list changed, and he merges it.
ORG_REPO = Path(os.environ.get('COL_ORG_REPO', str(Path.home() / 'library-work/front-door')))
ORG_SLUG = 'Christian-open-library/.github'


def propose_catalog(repo: Path, org: Path, gh: str = 'gh') -> str | None:
    """After a deploy: when the books repo's catalog.csv differs from the org repo's, push it on a dated branch
    and open a pull request (closing an older open one it replaces). Never stops the nightly: a missing clone,
    one off main or with unsaved work (a session's), or a failed push is a warning. Returns the PR link or None."""
    def git(*a):
        return subprocess.run(['git', '-C', str(org), *a], capture_output=True, text=True, check=True,
                              timeout=300).stdout.strip()
    branch = 'catalog-refresh-' + datetime.now().strftime('%Y%m%d')
    switched = False
    try:
        if not (org / '.git').exists():
            raise RuntimeError(f'no clone at {org}')
        if git('rev-parse', '--abbrev-ref', 'HEAD') != 'main' or git('status', '--porcelain'):
            raise RuntimeError(f'{org} is off main or has unsaved changes')
        git('pull', '-q', '--ff-only', 'origin', 'main')
        if (repo / 'catalog.csv').read_bytes() == (org / 'catalog.csv').read_bytes():
            print('public catalog: unchanged', flush=True)
            return None
        with open(repo / 'catalog.csv', newline='', encoding='utf-8') as fh:
            n = sum(1 for _ in fh) - 1
        git('switch', '-q', '-C', branch)
        switched = True
        shutil.copyfile(repo / 'catalog.csv', org / 'catalog.csv')
        git('add', 'catalog.csv')
        git('commit', '-q', '-m', f'Refresh the public catalog: {n:,} works')
        git('push', '-q', '-u', 'origin', branch)
        run = lambda *a: subprocess.run([gh, *a, '-R', ORG_SLUG], capture_output=True, text=True,  # noqa: E731
                                        check=True, timeout=120).stdout.strip()
        old = [b for b in run('pr', 'list', '--state', 'open', '--json', 'headRefName', '-q',
                              '.[].headRefName').split() if b.startswith('catalog-refresh-') and b != branch]
        url = run('pr', 'create', '--base', 'main', '--head', branch,
                  '--title', f'Refresh the public catalog ({n:,} works)',
                  '--body', 'Made by the nightly after the books changed. It copies the books repo\'s catalog.csv.')
        for b in old:
            run('pr', 'close', b, '--comment', f'Replaced by {url}', '--delete-branch')
        print(f'public catalog: pull request {url}', flush=True)
        return url
    except Exception as e:      # noqa: BLE001 (the catalog never stops the nightly)
        msg = e.stderr.strip()[:200] if isinstance(e, subprocess.CalledProcessError) and e.stderr else str(e)[:200]
        print(f'warning: public catalog not proposed ({type(e).__name__}: {msg})', file=sys.stderr, flush=True)
        return None
    finally:
        if switched:
            subprocess.run(['git', '-C', str(org), 'switch', '-q', '-f', 'main'], capture_output=True)


# The build the nightly replaces is moved here (a rollback copy) on the big photos disk, not the system SSD;
# the newest KEEP_OLD_BUILDS stay. Tests must patch this as well as BUILDS.
OLD_BUILDS = Path(os.environ.get('COL_OLD_BUILDS', '/mnt/photos/library-work/old-builds'))
KEEP_OLD_BUILDS = 2
OLD_BUILDS_SPARE = 50 * 2**30      # leave this much free on the photos disk after a move


def is_build_name(name: str) -> bool:
    return len(name) == 15 and name[8] == '-' and (name[:8] + name[9:]).isdigit()


def photos_disk_there() -> bool:
    """OLD_BUILDS's folder is on another disk than BUILDS: not the empty mount point on the system disk when the
    photos disk is unplugged."""
    try:
        return os.stat(OLD_BUILDS.parent).st_dev != os.stat(BUILDS).st_dev
    except OSError:
        return False


def old_builds_disk_ok(size: int) -> bool:
    """The photos disk is there with room for size bytes and OLD_BUILDS_SPARE to spare."""
    return photos_disk_there() and shutil.disk_usage(OLD_BUILDS.parent).free > size + OLD_BUILDS_SPARE


def tree_size(path: Path) -> int:
    return sum(f.stat().st_size for f in path.rglob('*') if f.is_file() and not f.is_symlink())


# Room on the system disk, checked before each build (2026-11-30). Builds grew from ~9 GB (11-14) to 16 GB (11-30),
# and twice in a month a build filled / part way through, which also endangers homebox's other services. The build
# that stays (prune_builds leaves one) shows how big tonight's will be.
DISK_FLOOR = 10 * 10**9      # always left free on / for homebox's other services, even at a build's peak
BUILD_GROWTH = 1.25         # tonight's build next to the one that stays: new books, the vector index's scratch files
DISK_WARN = 10 * 10**9       # a digest note when less than this would be left beyond the floor
DISK_NOTE = DATA / 'local-state' / 'disk-note'      # when that note last went: at most one a week


def disk_room(now: float | None = None) -> None:
    """Stops the nightly (SystemExit, so it fails and Matt is alerted) before building when / can't hold another
    build and keep DISK_FLOOR free; queues one digest note a week when it is getting close."""
    fulls = [p for p in BUILDS.iterdir() if p.is_dir() and not p.is_symlink() and 'sample' not in p.name]
    need = int(max((tree_size(p) for p in fulls), default=0) * BUILD_GROWTH)
    free = shutil.disk_usage(BUILDS).free
    left = free - need - DISK_FLOOR
    gb = lambda n: f'{n / 1e9:.0f} GB'      # noqa: E731
    print(f'system disk: {gb(free)} free, tonight\'s build needs about {gb(need)}, {gb(DISK_FLOOR)} kept free for '
          f'the other services: {gb(left)} to spare', flush=True)
    if left < 0:
        msg = (f"The homebox system disk is too full for tonight's library build: {gb(free)} free, the build needs "
               f'about {gb(need)} and {gb(DISK_FLOOR)} must stay free. Nothing was built; the library stays on '
               'the current version. Ask Claude to make room on the system disk.')
        injection.notify('Library nightly: system disk too full', msg)
        raise SystemExit(msg)
    now = now if now is not None else datetime.now().timestamp()
    if left < DISK_WARN and (not DISK_NOTE.exists() or now - DISK_NOTE.stat().st_mtime > 7 * 86400):
        injection.notify('Library nightly: system disk getting full',
                         f"Tonight's build fits, but only {gb(left)} beyond the {gb(DISK_FLOOR)} kept free. As books "
                         'are added it will stop fitting. Ask Claude to make room on the system disk.')
        DISK_NOTE.parent.mkdir(parents=True, exist_ok=True)
        DISK_NOTE.touch()
        os.utime(DISK_NOTE, (now, now))


def move_to_old_builds(name: str) -> bool:
    """Copy build name into OLD_BUILDS (by way of NAME.partial), then delete it from BUILDS. False, with nothing
    left behind in OLD_BUILDS and the build still in BUILDS, if the photos disk isn't there or the copy fails."""
    src = BUILDS / name
    size = tree_size(src)
    if not old_builds_disk_ok(size):
        print(f'photos disk not mounted or short of space: {name} is not kept')
        return False
    OLD_BUILDS.mkdir(exist_ok=True)
    part, dest = OLD_BUILDS / (name + '.partial'), OLD_BUILDS / name
    subprocess.run(['rm', '-rf', '--', str(part)], check=True)
    if subprocess.run(['cp', '-a', '--', str(src), str(part)]).returncode != 0:
        subprocess.run(['rm', '-rf', '--', str(part)])
        print(f'copying {name} to {OLD_BUILDS} failed: it is not kept')
        return False
    subprocess.run(['rm', '-rf', '--', str(dest)], check=True)
    os.replace(part, dest)
    subprocess.run(['rm', '-rf', '--', str(src)], check=True)
    print(f'moved old build {name} to {OLD_BUILDS}')
    return True


def trim_old_builds():
    """Keep the newest KEEP_OLD_BUILDS builds in OLD_BUILDS; delete older ones and copies a crash left half done.
    Touches only folders named like builds (other files there are left alone)."""
    if not OLD_BUILDS.is_dir() or not photos_disk_there():
        return
    olds = sorted(p.name for p in OLD_BUILDS.iterdir()
                  if p.is_dir() and not p.is_symlink() and is_build_name(p.name))
    halves = [p.name for p in OLD_BUILDS.iterdir()
              if p.is_dir() and not p.is_symlink() and p.name.endswith('.partial') and is_build_name(p.name[:-8])]
    for name in olds[:-KEEP_OLD_BUILDS] + halves:
        print(f'deleting old build {name} from {OLD_BUILDS}')
        subprocess.run(['rm', '-rf', '--', str(OLD_BUILDS / name)], check=True)


def prune_builds(keep):
    """Leave exactly one full build on the system disk: the one named in keep (the deployed build) if
    it is there, otherwise LATEST's, otherwise the newest. The newest of the others is moved to OLD_BUILDS
    on the photos disk (or deleted if that disk isn't there or is short of space); the rest are deleted.
    No spare is kept on the SSD: on 2026-11-29 two 16 GB builds and the embedding cache left / at 97%, too
    little for the next build. Never deletes the last full build. Sample builds and LATEST-sample (the local
    test setup) are left alone. If LATEST pointed at a removed build, it is pointed at the one that stays,
    so the recall tests never find it dangling."""
    fulls = sorted(p.name for p in BUILDS.iterdir()
                   if p.is_dir() and not p.is_symlink() and 'sample' not in p.name)
    if not fulls:
        return
    latest = BUILDS / 'LATEST'
    target = Path(os.readlink(latest)).name if latest.is_symlink() else None
    stay = (next((n for n in fulls if n in keep), None)
            or (target if target in fulls else None)
            or fulls[-1])
    others = [n for n in fulls if n != stay]
    for name in others:
        if name == others[-1] and move_to_old_builds(name):
            continue
        print(f'deleting old build {name}')
        subprocess.run(['rm', '-rf', '--', str(BUILDS / name)], check=True)
    if latest.is_symlink() and target != stay:
        tmp = latest.with_name('LATEST.tmp')
        if tmp.is_symlink() or tmp.exists():
            tmp.unlink()
        tmp.symlink_to(stay)
        os.replace(tmp, latest)
        print(f'LATEST now points at {stay}')
    trim_old_builds()


def main(argv=None):
    ap = argparse.ArgumentParser()
    sub = ap.add_subparsers(dest='cmd', required=True)
    b = sub.add_parser('build')
    b.add_argument('--sample', type=int, default=0)
    b.add_argument('--fake', action='store_true')
    b.add_argument('--max-dollars', type=float, default=15.0)
    b.add_argument('--processes', type=int, default=3)
    b.add_argument('--no-licensed', action='store_true', help='leave out the licensed shelf')
    nt = sub.add_parser('nightly')
    nt.add_argument("--max-dollars", type=float, default=5.0)
    v = sub.add_parser('verify')
    v.add_argument('build_dir', type=Path)
    args = ap.parse_args(argv)
    if args.cmd == 'build':
        build(args.sample, args.fake, args.max_dollars, args.processes,
              None if args.no_licensed else licensed_root(required=False))
    elif args.cmd == 'nightly':
        nightly(args.max_dollars)
    else:
        verify(args.build_dir)


if __name__ == '__main__':
    sys.exit(main())
