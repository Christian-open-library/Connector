#!/usr/bin/env bash
# Nightly update of the Christian Open Library connector (cron; see README, "Nightly updates").
#
#   deploy/update.sh
#   COL_FORCE=1 deploy/update.sh     rebuild even with no new books (a change in the build code alone)
#   COL_NO_DEPLOY=1 deploy/update.sh build and check but stop before going live (test a big batch first)
#
# Runs `python -m indexer.pipeline nightly`: pull the books repo; if its commit differs from the one
# in data/deployed.json, rebuild, embed only the new passages (the embedding cache keeps the rest,
# at most $3 per night), rebuild the vector index, verify, and deploy with deploy/deploy-office.sh.
# A work with a new hit in the injection check is left out and the rest goes live (indexer/injection.py).
# Around it:
#  - a lock (data/update.lock): one run at a time; a run that finds the lock held exits quietly;
#  - the normal CPU and disk priority, with this user's other busy jobs lowered to nice 19 while it runs
#    (deploy/yield_cpu.py: at nice 10 on 2026-12-07 the update waited for a CPU 90% of the time), and a time limit of 20 hours (raised from 12 on 2026-12-12 for the big merge, ~55,300 works; a nightly after an indexer code change rebuilds every
#    work: ~6.5 h, ~9.6 h with a big book batch and a held-back work; 6 h cut off the 11-28 and 11-30 runs);
#  - other jobs of this user go first if memory runs out (deploy/yield_cpu.py), and a run killed for memory is
#    tried again, at most twice;
#  - a log per day, data/logs/update-YYYYMMDD.log (appended), of which the newest 14 are kept.
# It prints nothing when the update succeeds or there was nothing to do; on failure it prints one
# line to stderr (cron mails it, if mail is set up). Exit status: the pipeline's.
set -uo pipefail
umask 077

PROJECT="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/.." && pwd)"
LOGS="$PROJECT/data/logs"
KEEP_LOGS=14
TIME_LIMIT=20h

mkdir -p "$LOGS"
LOG="$LOGS/update-$(date +%Y%m%d).log"
stamp() { date '+%Y-%m-%d %H:%M:%S'; }

exec 9>"$PROJECT/data/update.lock"
if ! flock -n 9; then
    echo "$(stamp) another update is still running: this one was skipped" >>"$LOG"
    exit 0
fi

# MAX_DOLLARS=N deploy/update.sh raises the embedding spend cap for one hand-started run (cron keeps the default).
# cron starts with a minimal environment. No prompts: git and ssh must fail rather than wait.
export PATH="/usr/local/bin:/usr/bin:/bin:${PATH:-}"
export GIT_TERMINAL_PROMPT=0 GIT_SSH_COMMAND='ssh -o BatchMode=yes -o ConnectTimeout=30'
cd "$PROJECT" || exit 1

started=$(date +%s)
echo "=== $(stamp) update started" >>"$LOG"
python3 -I "$PROJECT/deploy/yield_cpu.py" "$$" >>"$LOG" 2>&1 </dev/null &
yielder=$!
# Killed for memory (137) well inside the time limit: try again, at most twice (2026-12-21). The paid embeddings are
# cached as they are made, so a new try repeats only unpaid steps.
for try in 1 2 3; do
    begun=$(date +%s)
    timeout --kill-after=5m "$TIME_LIMIT" \
        "$PROJECT/.venv/bin/python" -u -m indexer.pipeline nightly ${MAX_DOLLARS:+--max-dollars "$MAX_DOLLARS"} >>"$LOG" 2>&1 </dev/null
    status=$?
    [ "$status" = 137 ] && [ "$try" -lt 3 ] && [ $(($(date +%s) - begun)) -lt 43200 ] || break
    echo "$(stamp) the update was killed (most likely out of memory): trying again in 5 minutes" >>"$LOG"
    sleep "${COL_RETRY_WAIT:-300}"
done
kill "$yielder" 2>/dev/null
minutes=$(( ($(date +%s) - started + 59) / 60 ))
if [ "$status" = 124 ]; then
    echo "$(stamp) stopped: the update took longer than $TIME_LIMIT" >>"$LOG"
fi
echo "=== $(stamp) update finished: exit $status after $minutes min" >>"$LOG"

# Keep the newest logs only (names sort by date).
mapfile -t logs < <(find "$LOGS" -maxdepth 1 -type f -name 'update-*.log' | sort)
if [ "${#logs[@]}" -gt "$KEEP_LOGS" ]; then
    rm -f -- "${logs[@]:0:${#logs[@]}-KEEP_LOGS}"
fi

# One line for a watchdog (THREAT-MODEL.md, T3 and T8): "ok|failed <epoch> <exit> <log>". A build the
# injection check stops (more than a stray sentence: injection.why_stop) fails here, so a stale library
# shows up instead of passing silently. A held-back work is not a failure: Matt gets its own phone alert.
STATUS_FILE="$HOME/.local/state/library-update.status"
mkdir -p "$(dirname "$STATUS_FILE")"
if [ "$status" = 0 ]; then word=ok; else word=failed; fi
printf '%s %s %s %s\n' "$word" "$(date +%s)" "$status" "$LOG" >"$STATUS_FILE.tmp" && mv -f "$STATUS_FILE.tmp" "$STATUS_FILE"

if [ "$status" != 0 ]; then
    echo "library-connector nightly update failed (exit $status); log: $LOG" >&2
fi
exit "$status"
