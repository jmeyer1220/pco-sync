#!/usr/bin/env bash
# Phase 3 against the plugin's bundled Action Scheduler 3.8.2 (no stubs): real recurring actions in the scratch DB.
# Mock Planning Center responses only; no live calls.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
export PCO_REAL_AS=1
exec "$HERE/run.sh" as-real
