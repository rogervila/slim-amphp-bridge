#!/usr/bin/env bash
# code-review-graph: incremental update after write/replace (Gemini CLI hook)
# Must output ONLY JSON on stdout. Low-noise: no systemMessage.
set -euo pipefail

cat > /dev/null || true

crg() {
    if command -v uvx >/dev/null 2>&1; then uvx code-review-graph "$@"
    elif command -v code-review-graph >/dev/null 2>&1; then code-review-graph "$@"
    else return 127
    fi
}
crg update --skip-flows --repo "/home/ubuntu/code/slim-amphp-bridge" >/dev/null 2>&1 || true
echo '{"suppressOutput": true}'
exit 0
