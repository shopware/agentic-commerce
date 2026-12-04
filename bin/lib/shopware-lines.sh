# shellcheck shell=bash
# The Shopware lines the install lanes test, the PHP version each line runs on, and their releases
# on Packagist. Sourced by bin/ci-plan-zip-install.sh and bin/ci-plan-composer-install.sh.

SHOPWARE_LINES_JQ_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly SHOPWARE_LINES_JQ_DIR
# shellcheck disable=SC2034 # read by the scripts that source this file
readonly SHOPWARE_LINES=(6.5 6.6 6.7)

php_version_of() {
  case "$1" in
    6.5) echo 8.2 ;;
    6.6) echo 8.3 ;;
    *) echo 8.4 ;;
  esac
}

# Prints the shopware/core releases as a JSON array of {version, time}.
fetch_core_releases() {
  curl -fsS --retry 3 https://repo.packagist.org/p2/shopware/core.json | jq -L "${SHOPWARE_LINES_JQ_DIR}" -c '
    include "packagist";
    [expanded_releases("shopware/core")[]
      | select(.version | test("^v?[0-9]+\\.[0-9]+\\.[0-9]+\\.[0-9]+$"))
      | {version: (.version | ltrimstr("v")), time}]'
}

# newest_patch_of <releases> <line> <released-at-or-before-epoch>
newest_patch_of() {
  jq -L "${SHOPWARE_LINES_JQ_DIR}" -r --arg line "$2" --argjson limit "$3" '
    include "packagist";
    map(select((.version | startswith($line + ".")) and (.time | epoch) <= $limit))
    | sort_by(.version | split(".") | map(tonumber)) | last | .version // empty' <<< "$1"
}
