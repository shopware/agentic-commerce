#!/usr/bin/env bash

set -euo pipefail

# Group headings are translated, so only their position and bullet count are compared.
outline() {
  awk '
    function print_heading_summary() { if (heading != "") print heading " (bullets: " bullet_count ")" }
    /^# / { print_heading_summary(); heading = $0; bullet_count = 0; next }
    /^## / { print_heading_summary(); heading = "## <group>"; bullet_count = 0; next }
    /^- / { bullet_count++ }
    END { print_heading_summary() }
  ' "$1"
}

english="$(outline CHANGELOG.md)"
german="$(outline CHANGELOG_de-DE.md)"

if [[ -z "${english}" ]]; then
  echo 'FAIL: CHANGELOG.md has no heading.' >&2
  exit 1
fi

if [[ "${english}" != "${german}" ]]; then
  echo 'FAIL: CHANGELOG.md and CHANGELOG_de-DE.md differ in their headings, group headings or bullet counts:' >&2
  diff --label CHANGELOG.md --label CHANGELOG_de-DE.md <(echo "${english}") <(echo "${german}") >&2 || true
  exit 1
fi

echo "ok: both changelogs have the same $(wc -l <<<"${english}") headings and bullet counts."
