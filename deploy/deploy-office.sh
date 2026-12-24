#!/usr/bin/env bash
# deploy-office.sh: deploy the connector to the office server (https://mcp.christianopenlibrary.org).
# Runs on homebox (the build machine) as the maintainer over Tailscale to libdeploy@library, whose key may only upload into
# /srv/library/incoming and run library-deploy's commands (see deploy/office/connector/).
#
#   deploy/deploy-office.sh release              app code at git HEAD (plugin src + server/www), then smoke
#   deploy/deploy-office.sh build BUILD_DIR      a finished index (data/build/<id>): upload, check, switch, smoke
#   deploy/deploy-office.sh upload BUILD_DIR     the same checks and upload, but no switch: the live library doesn't change.
#                                                For sending a build while its search tests still run; `build` then
#                                                skips what is already done for that exact manifest
#   deploy/deploy-office.sh links                the personal-links list (hashes only, from deploy/links.py)
#   deploy/deploy-office.sh scan                 the page finder's copy of the scans' word positions (new or changed files)
#   deploy/deploy-office.sh members              who may sign in (WorkOS users who are GitHub members; deploy/members.py),
#                                                with the cost card's costs and gifts (deploy/funding.py)
#   deploy/deploy-office.sh smoke | status | rollback
#   deploy/deploy-office.sh errors               error lines from the last 72 h (needs deploy/office/log-errors.sh once)
#   deploy/deploy-office.sh usage                7 days of usage numbers, JSON (needs deploy/office/usage-report-2026-11-12.sh once)
#   deploy/deploy-office.sh people               how real people use it since launch (daily, weekly, by first-use
#                                                week), counts only, JSON (needs deploy/office/people-report-2026-12-03.sh once)
#   deploy/deploy-office.sh accounts             7 days of call times and tools for the heaviest accounts, JSON (no searches;
#                                                needs deploy/office/account-patterns-2026-11-24.sh once)
#   deploy/deploy-office.sh backup DEST_DIR      fetch the office's newest encrypted backup of its settings into
#                                                DEST_DIR/office-backup.tar.gz.age; fails if it is the one already there
#                                                (needs deploy/office/office-backup-2026-12-13.sh once)
#   deploy/deploy-office.sh apps                 each licensed app's tool calls per month (counts only), with what each month
#                                                comes to (deploy/apps.py, private; reads the owner-only library/apps)
set -euo pipefail
cd "$(dirname "$0")/.."
# user@host of the deploy account (on the maintainer's machine: ~/.config/library-connector/office-host)
HOST=${LIBRARY_DEPLOY_HOST:-$(cat "$HOME/.config/library-connector/office-host" 2>/dev/null || echo libdeploy@library)}
CONF=$HOME/.config/library-connector
URL_FILE=$CONF/connector-url-office
SSH=(ssh -o BatchMode=yes -o ConnectTimeout=20)
DEPLOYED=data/deployed-office.json
UPLOADED=data/uploaded-office.json      # the build whose checks passed and whose upload began: "ID MANIFEST_SHA256"

url_file() {   # the owner URL on the office domain
    if [ ! -s "$URL_FILE" ]; then
        local key; key=$(sed -E 's#.*/mcp/##' "$CONF/connector-url" | tr -dc 'A-Za-z0-9_-')
        (umask 077; printf 'https://mcp.christianopenlibrary.org/mcp/%s\n' "$key" > "$URL_FILE")
    fi
    printf '%s' "$URL_FILE"
}
record() { python3 -I - "$DEPLOYED" "$1" "$2" <<'PY'
import json, sys, datetime
path, key, value = sys.argv[1:4]
try:
    d = json.load(open(path))
except (OSError, ValueError):
    d = {}
d[key] = value
d['when'] = datetime.datetime.now().isoformat(timespec='seconds')
json.dump(d, open(path, 'w'), indent=1)
PY
}

case "${1:-}" in
  release)
    git diff --quiet HEAD -- plugin/col-library-connector/src server tests/php || { echo "commit first: releases use the last commit" >&2; exit 1; }
    # No release with a failing test (LIBRARY_PHP: another PHP 8.1+ binary, e.g. php, where tools/php isn't set up).
    echo "--- $(date +%H:%M:%S) tests"
    if ! out=$("${LIBRARY_PHP:-tools/php}" tests/php/run.php 2>&1); then
        printf '%s\n' "$out" | grep -E '^  FAIL|^    at |^  failed: | passed, ' | head -n 40 >&2
        echo "tests failed: nothing was released" >&2; exit 1
    fi
    printf '%s\n' "$out" | tail -n 1
    rev=$(git rev-parse --short=12 HEAD)
    tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
    git archive HEAD plugin/col-library-connector/src server/www server/oauth.php server/authkit-metadata.json | tar -x -C "$tmp"
    mkdir "$tmp/r" && mv "$tmp/plugin/col-library-connector/src" "$tmp/r/src" && mv "$tmp/server/www" "$tmp/r/www"
    mv "$tmp/server/oauth.php" "$tmp/server/authkit-metadata.json" "$tmp/r/"
    printf "<?php\n// Written by deploy/deploy-office.sh: the git revision of this release.\ndefined('ABSPATH') || exit;\nreturn '%s';\n" "$rev" > "$tmp/r/revision.php"
    rsync -rt --chmod=Du=rwx,Dg=rx,Do=,Fu=rw,Fg=r,Fo= -e "${SSH[*]}" "$tmp/r/" "$HOST:releases/$rev/"
    "${SSH[@]}" "$HOST" activate-release "$rev"
    record release "$rev"
    python3 -I deploy/smoke.py "$(url_file)" "$rev" ;;
  build|upload)
    dir=${2:?build directory}; id=$(basename "$dir")
    for f in manifest.json library.sqlite vectors.bin ids.bin; do [ -f "$dir/$f" ] || { echo "missing $dir/$f" >&2; exit 1; }; done
    # One build upload at a time, and the office PC's own checks (name, sizes, dates, free room) before any byte
    # is sent: a mismatch found after the upload costs the whole upload (2026-12-14).
    mkdir -p "$HOME/.local/state"
    exec 8>"$HOME/.local/state/library-deploy-build.lock"
    flock -n 8 || { echo "another build upload is running; nothing was deployed" >&2; exit 1; }
    echo "--- $(date +%H:%M:%S) preflight"
    # Sent ahead by `upload`, or cut off while sending (same manifest, so the same file checksums): its room on the
    # office PC was checked and is partly or wholly taken by the build itself, and the injection check has passed.
    # rsync sends only what is missing, and the office still checks every sha256 before it switches.
    sum=$(sha256sum "$dir/manifest.json" | cut -d' ' -f1); sent=
    if [ "$(cat "$UPLOADED" 2>/dev/null || true)" = "\"$id $sum\"" ]; then sent=--uploaded; fi
    python3 -I deploy/preflight.py "$dir" $sent || { echo "preflight failed: nothing was deployed" >&2; exit 1; }
    # Text aimed at an AI (THREAT-MODEL.md, T3): every passage reaches someone's AI chat, so a build with an
    # unreviewed hit is not deployed. Reviewed false positives: indexer/injection-allow.tsv. Book text in the
    # output is printed without control characters. The build step (indexer/pipeline.py) has already left
    # out any work with such a hit, so this finds nothing new unless that step was skipped or the hit is in
    # a Bible or dictionary: it is the last check, and it stays all-or-nothing.
    echo "--- $(date +%H:%M:%S) injection check"
    if [ -n "$sent" ]; then
        scan=; echo "injection check: passed before this build's upload began"
    elif ! scan=$(.venv/bin/python -m indexer.injection "$dir" 2>&1); then
        printf '%s\n' "$scan" | head -n 40 | tr -d '\000-\010\013-\037\177' >&2
        echo "the injection check found text aimed at an AI in $id; nothing was deployed" >&2; exit 1
    fi
    [ -n "$sent" ] || echo "injection check: $(printf '%s\n' "$scan" | grep -c '^allowed') allowed hit(s), none new"
    printf '"%s %s"\n' "$id" "$sum" > "$UPLOADED"
    echo "--- $(date +%H:%M:%S) upload"
    # zstd on the wire: about 20% fewer bytes (the office rsync decompresses; no change needed there)
    rsync -t --partial --info=progress2 -z --compress-choice=zstd --compress-level=3 -e "${SSH[*]}" "$dir/manifest.json" "$dir/library.sqlite" "$dir/vectors.bin" \
        "$dir/ids.bin" "$HOST:builds/$id/"
    if [ "$1" = upload ]; then
        echo "--- $(date +%H:%M:%S) sent ahead, not live: run the build command to switch"; exit 0
    fi
    echo "--- $(date +%H:%M:%S) activate"
    "${SSH[@]}" "$HOST" activate-build "$id"
    record build "$id"
    record repo_commit "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["meta"]["repo_commit"])' "$dir/manifest.json")"
    record licensed_commit "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["meta"].get("licensed_commit",""))' "$dir/manifest.json")"
    record scans_commit "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["meta"].get("scans_commit",""))' "$dir/manifest.json")"
    echo "--- $(date +%H:%M:%S) smoke test"
    python3 -I deploy/smoke.py "$(url_file)" ;;
  links)
    python3 -I deploy/links.py server-json | "${SSH[@]}" "$HOST" links ;;
  scan)
    # The page finder's copy of where the words sit on each scanned page (built on homebox: SCAN_BOOKS, default
    # /mnt/photos/library-work/scan-words/book). Sends only files new or changed since the last send (listed in
    # data/deployed-scan.json), a few MB/s at most, then the server checks them and puts them in place.
    books=${SCAN_BOOKS:-/mnt/photos/library-work/scan-words/book}
    tmp=$(mktemp); trap 'rm -f "$tmp" "$tmp.json"' EXIT
    python3 -I - "$books" data/deployed-scan.json "$tmp" <<'PY'
import json, os, sys
books, sent_path, out = sys.argv[1:4]
try:
    sent = json.load(open(sent_path))
except (OSError, ValueError):
    sent = {}
new = {}
for f in sorted(os.listdir(books)):
    if f.endswith('.scan'):
        st = os.stat(os.path.join(books, f))
        if sent.get(f) != [st.st_size, int(st.st_mtime)]:
            new[f] = [st.st_size, int(st.st_mtime)]
open(out, 'w').write(''.join(f + '\n' for f in new))
json.dump(new, open(out + '.json', 'w'))   # as listed: a file rebuilt while sending is sent again next time
print(len(new), 'to send')
PY
    if [ -s "$tmp" ]; then
        rsync -t --chmod=Fu=rw,Fg=,Fo= --bwlimit="${SCAN_KBPS:-3000}" --files-from="$tmp" -e "${SSH[*]}" "$books/" "$HOST:scan/"
    fi
    "${SSH[@]}" "$HOST" scan-copy
    python3 -I - "$books" data/deployed-scan.json "$tmp" <<'PY'
import json, os, sys
books, sent_path, done = sys.argv[1:4]
try:
    sent = json.load(open(sent_path))
except (OSError, ValueError):
    sent = {}
sent.update(json.load(open(done + '.json')))
json.dump(sent, open(sent_path, 'w'), indent=0, sort_keys=True)
PY
    ;;
  members)
    # One run at a time, and no run longer than 10 minutes: sign-up is open, and members.py asks the
    # sign-in service about every account. A run that is cut off sends nothing, so the server keeps its list.
    mkdir -p "$HOME/.local/state"
    exec 9>"$HOME/.local/state/library-members.lock"
    flock -n 9 || { echo "members: another run is still going; skipped" >&2; exit 1; }
    # funding.py (the cost card's costs and gifts) is kept out of the public copy; without it the list goes as it is.
    attach() { if [ -f deploy/funding.py ]; then python3 -I deploy/funding.py attach; else cat; fi; }
    # The same accounts are shut out of the e-reader pages (deploy/ereader_counts.py, not in the public copy either).
    shut_out() { if [ -f deploy/ereader_counts.py ]; then python3 -I deploy/ereader_counts.py shut; else cat; fi; }
    timeout --kill-after=30s 10m python3 -I deploy/members.py json | shut_out | attach \
      | timeout --kill-after=30s 12m "${SSH[@]}" "$HOST" members ;;
  smoke)
    python3 -I deploy/smoke.py "$(url_file)" "$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1])).get("release",""))' "$DEPLOYED" 2>/dev/null || true)" ;;
  apps)
    # deploy/apps.py (the licensed apps' names and terms) is kept out of the public copy.
    if [ -f deploy/apps.py ]; then url_file > /dev/null; python3 -I deploy/apps.py report; else echo 'deploy/apps.py is not here'; exit 1; fi ;;
  backup)
    # Only homebox's settings-backup key can open the file; this checks it is one and not cut short.
    dest=${2:?usage: deploy-office.sh backup DEST_DIR}
    (umask 077; mkdir -p "$dest")
    part="$dest/.office-backup.part"
    (umask 077; timeout --kill-after=30s 15m "${SSH[@]}" "$HOST" backup > "$part") \
      || { rm -f "$part"; echo "backup: the office PC sent no backup" >&2; exit 1; }
    if [ "$(head -c 21 "$part")" != "age-encryption.org/v1" ] || [ "$(stat -c %s "$part")" -lt 1000 ]; then
      rm -f "$part"; echo "backup: what came back is not an encrypted backup" >&2; exit 1
    fi
    # Each night's copy is encrypted afresh, so the same bytes mean the office made no new one.
    if cmp -s "$part" "$dest/office-backup.tar.gz.age"; then
      rm -f "$part"; echo "backup: the office PC made no new backup since the last fetch" >&2; exit 1
    fi
    mv -f "$part" "$dest/office-backup.tar.gz.age"
    echo "backup: saved $dest/office-backup.tar.gz.age ($(du -h "$dest/office-backup.tar.gz.age" | cut -f1))" ;;
  status|rollback|errors|usage|accounts|people)
    "${SSH[@]}" "$HOST" "$1" ;;
  *)
    sed -n '2,26p' "$0"; exit 1 ;;
esac
