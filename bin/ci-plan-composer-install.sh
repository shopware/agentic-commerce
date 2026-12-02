#!/usr/bin/env bash
# Plans the composer-install job: the newest release of every Shopware line the zip install tests.
set -euo pipefail

# shellcheck source=bin/lib/shopware-lines.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")/lib" && pwd)/shopware-lines.sh"

core_releases="$(fetch_core_releases)"
now_epoch="$(date -u +%s)"

entries=()
for line in "${SHOPWARE_LINES[@]}"; do
  shopware_version="$(newest_patch_of "${core_releases}" "${line}" "${now_epoch}")"
  if [[ -z "${shopware_version}" ]]; then
    echo "Packagist lists no Shopware ${line} release." >&2
    exit 1
  fi
  entries+=("$(jq -nc --arg line "${line}" --arg php_version "$(php_version_of "${line}")" \
    --arg shopware_version "${shopware_version}" \
    '{line: $line, php_version: $php_version, shopware_version: $shopware_version}')")
  echo "${line}: Shopware ${shopware_version}" >&2
done

matrix="$(printf '%s\n' "${entries[@]}" | jq -sc .)"
jq . <<< "${matrix}"
if [[ -n "${GITHUB_OUTPUT:-}" ]]; then
  echo "matrix=${matrix}" >> "${GITHUB_OUTPUT}"
fi
