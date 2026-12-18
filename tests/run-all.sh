#!/usr/bin/env bash
# Every pco-sync test: plain-PHP unit tests, then the scratch WordPress suites (mock Planning Center only).
set -uo pipefail
cd "$(dirname "$0")/.."
rc=0
echo "== unit"; php tests/unit/run.php | tail -1; [ "${PIPESTATUS[0]}" = 0 ] || rc=1
for t in phase0 phase1 ak v2 phase3 migration admin oauth; do echo "== scratch $t"; tests/scratch/run.sh $t | tail -1; [ "${PIPESTATUS[0]}" = 0 ] || rc=1; done
echo "== scratch as-real (bundled Action Scheduler)"; tests/scratch/run-as.sh | tail -1; [ "${PIPESTATUS[0]}" = 0 ] || rc=1
echo "== scratch cpt"; tests/scratch/run-cpt.sh | tail -1; [ "${PIPESTATUS[0]}" = 0 ] || rc=1
echo "== cli dry run"; tests/scratch/cli-dry-run.sh >/dev/null 2>&1 && echo "ok" || { echo "FAILED"; rc=1; }
exit $rc
