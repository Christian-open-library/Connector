#!/usr/bin/env bash
# Schedule the nightly library update (deploy/update.sh) at 12:30 a.m., box time (Central).
# 12:30 and not 2:23 (2026-11-14): on a night with a pending kernel update the box reboots at 4:00 and
# cut a 2:23 run off. A usual night takes about 2 hours, a night that holds a new work back about 3.
# Nothing else heavy runs then (GitHub backup 1:30, other backups 2:30 to 3:00, website list 5:37).
# Run it yourself: bash ~/library-connector/deploy/install-nightly.sh
# Also the nightly guard (deploy/nightly_guard.py, 2026-12-09, after a 4:00 reboot cut off the run at verify):
# after a restart it starts a cut-off run again, and at 7:05 it holds an alert for the 7:30 digest if the
# newest run didn't finish well.
# Safe to run again: it replaces any earlier lines for update.sh and the guard. Undo: crontab -e, delete them.
set -euo pipefail
script="$HOME/library-connector/deploy/update.sh"
[ -x "$script" ] || { echo "missing or not executable: $script" >&2; exit 1; }
mkdir -p "$HOME/.local/state"
{
  crontab -l 2>/dev/null | grep -v -F 'library-connector/deploy/update.sh' | grep -v -F '# Library connector: nightly' | grep -v -F 'deploy/nightly_guard.py' || true
  echo '# Library connector: nightly rebuild + deploy when the books repo changes (logs: ~/library-connector/data/logs/)'
  echo '30 0 * * * $HOME/library-connector/deploy/update.sh > $HOME/.local/state/library-update.log 2>&1'
  echo '@reboot sleep 300; cd $HOME/library-connector && python3 -I deploy/nightly_guard.py resume >> $HOME/.local/state/library-guard.log 2>&1'
  echo '5 7 * * * cd $HOME/library-connector && python3 -I deploy/nightly_guard.py check >> $HOME/.local/state/library-guard.log 2>&1'
} | crontab -
echo "Nightly update scheduled for 12:30 a.m.:"
crontab -l | grep -F -e update.sh -e nightly_guard.py
