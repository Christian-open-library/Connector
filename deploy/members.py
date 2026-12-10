#!/usr/bin/env python3
"""The connector's sign-in lists: members (WorkOS users whose GitHub account is in the
Christian-open-library organization) and blocked accounts. Since 2026-11-10 anyone signed in may use the
connector (oauth.php members_only false) except blocked accounts; the member list stays for later use.

    python3 -I deploy/members.py json           print {"members": [...], "blocked": [...], "paused": [...], "ok": [...],
                                                "unlimited": [...], "preview": [...], "research": [...]} (WorkOS user ids)
    python3 -I deploy/members.py signups        print the account count and the change since the last day recorded
    python3 -I deploy/members.py list           who signed in: members, others, blocked
    python3 -I deploy/members.py block LOGIN    block a GitHub account or an email address (then: deploy/deploy-office.sh members)
    python3 -I deploy/members.py unblock LOGIN  (LOGIN: a GitHub login or an email address)

Second accounts are blocked automatically by deploy/dupes.py where it is present (it is not published).

The WorkOS API key stays on homebox (~/.config/library-connector/workos.key); GitHub membership comes
from the gh CLI (Matt's login). The office server only ever receives the list of WorkOS user ids.
deploy/deploy-office.sh members sends it; the nightly update does that every night.
"""
import json
import os
import re
import shutil
import subprocess
import sys
import urllib.parse
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))   # dupes.py (python3 -I leaves the script folder out)

ORG = 'Christian-open-library'
CONF = Path.home() / '.config' / 'library-connector'
API = 'https://api.workos.com'
BLOCKED = CONF / 'blocked.txt'   # GitHub logins, one per line


def workos(path, params=None):
    key = (CONF / 'workos.key').read_text().strip()
    url = API + path + ('?' + urllib.parse.urlencode(params) if params else '')
    req = urllib.request.Request(url, headers={'Authorization': f'Bearer {key}', 'User-Agent': 'col-members/1.0'})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read().decode())


def users():
    out, after = [], None
    while True:
        d = workos('/user_management/users', {'limit': 100, **({'after': after} if after else {})})
        out += d.get('data', [])
        after = (d.get('list_metadata') or {}).get('after')
        if not after:
            return out


def github_ids(user_id):
    d = workos(f'/user_management/users/{urllib.parse.quote(user_id)}/identities')
    items = d if isinstance(d, list) else d.get('data', [])
    return {str(i['idp_id']) for i in items
            if isinstance(i, dict) and str(i.get('provider', '')).lower() == 'githuboauth' and i.get('idp_id')}


def org_members():
    gh = shutil.which('gh') or str(Path.home() / '.local' / 'bin' / 'gh')
    r = subprocess.run([gh, 'api', f'orgs/{ORG}/members', '--paginate', '--jq', '.[] | "\\(.id) \\(.login)"'],
                       capture_output=True, text=True, check=True)
    return dict(line.split(' ', 1) for line in r.stdout.splitlines() if ' ' in line)


def resolve_login(login):
    """The numeric GitHub id of a login (raises if GitHub doesn't know it)."""
    gh = shutil.which('gh') or str(Path.home() / '.local' / 'bin' / 'gh')
    r = subprocess.run([gh, 'api', f'users/{login}', '--jq', '.id'], capture_output=True, text=True, timeout=60)
    if r.returncode != 0 or not r.stdout.strip().isdigit():
        raise SystemExit(f'no GitHub account {login!r}: nothing pushed (fix blocked.txt or unblock it)')
    return r.stdout.strip()


def blocked_ids():
    """GitHub user ids of the blocked accounts, and the blocked email addresses (lower case).

    blocked.txt holds one entry per line: "login:12345" (the GitHub id saved when blocking, so a
    rename can't lift the block), a bare login (older entries, resolved now; a failure stops the
    push so yesterday's list stays), or an email address."""
    ids, emails = set(), set()
    for entry in (BLOCKED.read_text().split() if BLOCKED.exists() else []):
        if '@' in entry:
            emails.add(entry.lower())
        elif ':' in entry and entry.rsplit(':', 1)[1].isdigit():
            ids.add(entry.rsplit(':', 1)[1])
        else:
            ids.add(resolve_login(entry))
    return ids, emails


def _with_ids():
    """Every WorkOS user with its GitHub ids, and the org members (one pass over the sign-in service)."""
    members = org_members()
    return members, [(u, github_ids(u['id'])) for u in users()]


def _rows(members, accounts):
    return [(u.get('email') or '', u.get('created_at') or '', bool(u.get('last_sign_in_at')),
             any(g in members for g in gids)) for u, gids in accounts]


def _dupes():
    """deploy/dupes.py (second accounts), or None where it is not present: it is kept out of the public copy,
    because the rule it applies would be easy to get around once read."""
    try:
        import dupes
    except ModuleNotFoundError:
        return None
    return dupes


def _paused():
    """WorkOS ids paused for heavy reading by deploy/reading.py, where it is present (kept out of the public
    copy like dupes.py); [] elsewhere. If its paused.json exists but can't be read this raises, so `json` fails
    and deploy-office.sh sends nothing: the server keeps its list instead of letting every paused account in."""
    try:
        import reading
    except ModuleNotFoundError:
        return []
    return reading.paused_ids()


def _ok():
    """WorkOS ids let in by hand (reading.py's "ok"), [] where reading.py is absent. The connector ignores this
    key; the office usage report uses it to count real people apart from the owner's and let-in accounts."""
    try:
        import reading
    except ModuleNotFoundError:
        return []
    return reading.ok_ids()


UNLIMITED = CONF / 'unlimited.txt'   # WorkOS ids with no per-person limits (Matt's own account), one per line


def _unlimited():
    """WorkOS ids on homebox's private "unlimited" list (Matt, 2026-11-29: his own account), [] when there is no
    file. The connector lifts the per-person limits for these (OAuth::isUnlimited); the shared ones still hold.
    Lines that aren't WorkOS ids are left out; # starts a comment."""
    try:
        text = UNLIMITED.read_text()
    except FileNotFoundError:
        return []
    ids = (line.split('#', 1)[0].strip() for line in text.splitlines())
    return sorted({i for i in ids if re.fullmatch(r'user_[A-Za-z0-9]{10,64}', i)})


PREVIEW = CONF / 'preview.txt'   # WorkOS ids that see features still being tried out (Matt's own account), one per line


def _preview():
    """WorkOS ids on homebox's private "preview" list (Matt, 2026-12-04: his own account, to try the page view in
    Claude and ChatGPT before anyone else sees it), [] when there is no file. The connector shows these accounts the
    preview features (OAuth::isPreview); nothing else changes for them. Same format as unlimited.txt."""
    try:
        text = PREVIEW.read_text()
    except FileNotFoundError:
        return []
    ids = (line.split('#', 1)[0].strip() for line in text.splitlines())
    return sorted({i for i in ids if re.fullmatch(r'user_[A-Za-z0-9]{10,64}', i)})


RESEARCH = CONF / 'research.txt'   # WorkOS ids of people doing a research project, one per line


def _research():
    """WorkOS ids on homebox's private "research" list (Matt, 2026-12-10: people who wrote to hello@ about a research
    project), [] when there is no file. The connector gives these accounts five times the daily re-ranking share
    (OAuth::isResearch, RateLimit::RESEARCH_MULTIPLE); every other limit stays. Same format as unlimited.txt."""
    try:
        text = RESEARCH.read_text()
    except FileNotFoundError:
        return []
    ids = (line.split('#', 1)[0].strip() for line in text.splitlines())
    return sorted({i for i in ids if re.fullmatch(r'user_[A-Za-z0-9]{10,64}', i)})


def dupe_rows():
    """Rows for dupes.py dry-run."""
    return _rows(*_with_ids())


def compute():
    members, accounts = _with_ids()
    if (dupes := _dupes()) is not None:
        dupes.check(_rows(members, accounts))  # blocks new second accounts before the list is made
    blocked, blocked_emails = blocked_ids()
    allowed, others, banned = [], [], []
    for u, gids in accounts:
        logins = sorted(members[g] for g in gids if g in members)
        row = (u['id'], logins[0] if logins else '', u.get('email') or '')
        if gids & blocked or (u.get('email') or '').lower() in blocked_emails:
            banned.append(row)
        (allowed if logins else others).append(row)
    return allowed, others, banned


SIGNUPS = CONF / 'signups.json'   # {"YYYY-MM-DD": total accounts that day}, last 60 days; counts only, no names


def record_signups(total):
    """Remember how many accounts exist today, so the nightly log can say how many are new."""
    import datetime
    try:
        days = json.loads(SIGNUPS.read_text())
    except (OSError, ValueError):
        days = {}
    days[datetime.date.today().isoformat()] = total
    days = dict(sorted(days.items())[-60:])
    tmp = SIGNUPS.with_suffix(f'.{os.getpid()}.tmp')
    tmp.write_text(json.dumps(days, indent=1) + '\n')
    tmp.chmod(0o600)
    tmp.replace(SIGNUPS)


def signup_line():
    """"sign-ups: 12 accounts, +3 since 2026-11-10" for the nightly log ('' when there is no history)."""
    try:
        days = json.loads(SIGNUPS.read_text())
    except (OSError, ValueError):
        return ''
    if not days:
        return ''
    today = max(days)
    earlier = [d for d in days if d < today]
    line = f'sign-ups: {days[today]} accounts'
    if earlier:
        base = max(earlier)
        line += f', {days[today] - days[base]:+d} since {base}'
    return line


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else ''
    if cmd == 'json':
        allowed, others, banned = compute()
        record_signups(len(allowed) + len(others))
        print(json.dumps({'members': sorted(uid for uid, _, _ in allowed),
                          'blocked': sorted(uid for uid, _, _ in banned),
                          'paused': _paused(), 'ok': _ok(), 'unlimited': _unlimited(),
                          'preview': _preview(), 'research': _research()}, indent=1))
    elif cmd == 'signups':
        print(signup_line() or 'no sign-up history yet')
    elif cmd == 'list':
        allowed, others, banned = compute()
        print(f'{len(allowed)} library members have signed in:')
        for uid, login, email in allowed:
            print(f'  {login:<24} {email}')
        print(f'{len(others)} others have signed in' + (':' if others else '.'))
        for uid, _, email in others:
            print(f'  {email or uid}')
        if banned:
            print(f'{len(banned)} blocked:')
            for uid, login, email in banned:
                print(f'  {login or email or uid}')
    elif cmd in ('block', 'unblock') and len(sys.argv) == 3:
        login = sys.argv[2].strip().lstrip('@')
        if not re.fullmatch(r'[A-Za-z0-9-]{1,39}|[^\s@]+@[^\s@]+', login):
            sys.exit('give a GitHub login or an email address')
        names = BLOCKED.read_text().split() if BLOCKED.exists() else []
        key = lambda n: n.split(':', 1)[0].lower()
        if cmd == 'block':
            entry = login if '@' in login else f'{login}:{resolve_login(login)}'
            names = sorted({n for n in names if key(n) != login.lower()} | {entry})
        else:
            names = [n for n in names if key(n) != login.lower()]
            if '@' in login and (dupes := _dupes()) is not None:
                dupes.forget(login)            # an unblocked second account stays unblocked
        BLOCKED.write_text(''.join(n + '\n' for n in names))
        BLOCKED.chmod(0o600)
        print(f'{cmd}ed {login}; now run: deploy/deploy-office.sh members')
    else:
        sys.exit(__doc__)


if __name__ == '__main__':
    main()
