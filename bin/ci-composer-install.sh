#!/usr/bin/env bash
#
# Installs the plugin into a shop the way a developer does with `composer require
# shopware/agentic-commerce` from Packagist: the source packed like GitHub packs a tag, required into
# vendor/, installed and activated on the command line, checked before and after the project builds
# the Administration, and finally uninstalled. While composer.json pins a prerelease SDK, the shop
# requires that SDK version as well, as a developer has to.
#
# Fails when
#   - requiring the plugin moved or removed a package the shop already had,
#   - the plugin did not land in vendor/shopware/agentic-commerce with the SDK next to it,
#   - the archive holds anything but src/ without tests and the manifest, readme, license and changelogs,
#   - Composer resolved the plugin from anywhere but the archive packed here,
#   - plugin:install changed composer.json or composer.lock, so Shopware ran Composer itself,
#   - the plugin is not active at the required version and managed by Composer,
#   - before the Administration build, the storefront, the Administration or /.well-known/ucp does
#     not answer HTTP 200, or the plugin's Administration entry is served, so the package carries a
#     compiled Administration,
#   - the storefront, the Administration, /.well-known/ucp or the plugin's Administration entry
#     does not answer HTTP 200,
#   - plugin:uninstall failed, changed composer.json, composer.lock or vendor/, left the plugin
#     installed, or the storefront or the Administration no longer answers HTTP 200.
#
# Exit codes: 0 passed, 1 a check failed, 2 wrong usage, 3 the shop could not be prepared.
#
# Usage: bin/ci-composer-install.sh <shop-dir> [--exec-user <uid>] [--work-dir <dir>]
#   <shop-dir> is a shop that bin/ci-create-shop.sh made.
set -euo pipefail

PLUGIN_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=bin/lib/lane.sh
source "${PLUGIN_ROOT}/bin/lib/lane.sh"

readonly PLUGIN="SwagAgenticCommerce"
readonly PACKAGE="shopware/agentic-commerce"
readonly SHOP_URL="http://127.0.0.1:8000"
readonly ARTIFACTS_DIR="var/composer-artifacts"

shop_dir=""
exec_user="www-data"
work_dir=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --exec-user) exec_user="$2"; shift 2 ;;
    --work-dir) work_dir="$2"; shift 2 ;;
    -*) echo "Unknown argument: $1" >&2; exit 2 ;;
    *)
      if [[ -n "${shop_dir}" ]]; then
        echo "Unexpected argument: $1" >&2
        exit 2
      fi
      shop_dir="$1"
      shift
      ;;
  esac
done

if [[ -z "${shop_dir}" ]]; then
  echo "Usage: bin/ci-composer-install.sh <shop-dir> [--exec-user <uid>] [--work-dir <dir>]" >&2
  exit 2
fi

shop_dir="$(cd "${shop_dir}" && pwd)"
work_dir="${work_dir:-$(mktemp -d)}"
mkdir -p "${work_dir}"
work_dir="$(cd "${work_dir}" && pwd)"
cd "${shop_dir}"
read -ra compose <<< "$(lane_detect_compose_cmd)"

# A UID without an entry in the container has HOME=/, where npm cannot create its cache.
in_shop() { "${compose[@]}" exec -T -u "${exec_user}" -e HOME=/tmp web sh -c "cd /var/www/html && $1"; }
say() { printf '  %s\n' "$1"; }
setup_failure() { echo "SETUP FAILURE: $1" >&2; exit 3; }

has_failed=0
fail() { echo "FAIL: $1" >&2; has_failed=1; }

# Usage: expect_http_200 <message prefix> <path>...
expect_http_200() {
  local prefix="$1" path
  shift
  for path in "$@"; do
    if lane_wait_for_200 "${SHOP_URL}${path}"; then
      say "${prefix}GET ${path}: HTTP 200"
    else
      fail "${prefix}GET ${path} does not answer 200."
    fi
  done
}

capture_composer_state() {
  cp composer.json "${work_dir}/$1-composer.json"
  cp composer.lock "${work_dir}/$1-composer.lock"
  cp vendor/composer/installed.json "${work_dir}/$1-installed.json"
}

version="$(jq -er '.version' "${PLUGIN_ROOT}/composer.json")"

echo "== packing ${PACKAGE} ${version} the way GitHub packs a tag for Packagist"
mkdir -p "${ARTIFACTS_DIR}"
archive="${ARTIFACTS_DIR}/agentic-commerce-${version}.zip"
# git archive applies the export-ignore rules of .gitattributes, as GitHub's tag archives do.
git -C "${PLUGIN_ROOT}" archive --format=zip --prefix=agentic-commerce/ -o "${shop_dir}/${archive}" HEAD \
  || setup_failure "git archive failed."
in_shop "composer config repositories.agentic-commerce-source '{\"type\": \"artifact\", \"url\": \"${ARTIFACTS_DIR}\"}'" \
  || setup_failure "the artifact repository could not be configured."
say "packed $(unzip -Z1 "${archive}" | wc -l) entries"
# The Store archive's contents without the bundled SDK and the compiled Administration.
unexpected_files="$(unzip -Z1 "${archive}" | sed 's#^agentic-commerce/##' \
  | grep -vE '^(composer\.json|LICENSE|README\.md|CHANGELOG(_de-DE)?\.md|\.shopware-extension\.yml|src/.*)?$' \
  || true)$(unzip -Z1 "${archive}" | grep -E '^agentic-commerce/src/Ucp/Test/|\.spec\.js$' || true)"
if [[ -z "${unexpected_files}" ]]; then
  say "the archive holds only what the Store archive ships"
else
  fail "the archive holds files that .gitattributes should export-ignore:"
  head -n 10 <<< "${unexpected_files}" | sed 's/^/        /' >&2
fi

# A shop's minimum-stability is "stable", and Composer honours the stability of an exact prerelease pin
# (1.0.0-beta12) only for a root requirement. While the plugin pins a prerelease SDK, a developer has
# to require that SDK version next to the plugin, so this does the same. A stable pin is left to the
# plugin's own requirement.
prerelease_sdk_requires="$(jq -er '[.require | to_entries[]
  | select((.key | startswith("ucp-php-sdk/")) and (.value | test("-")))
  | "\(.key):\(.value)"] | join(" ")' "${PLUGIN_ROOT}/composer.json")"

echo "== requiring ${PACKAGE}:${version} ${prerelease_sdk_requires}"
capture_composer_state before
in_shop "composer require --no-interaction ${PACKAGE}:${version} ${prerelease_sdk_requires}" \
  || setup_failure "composer require failed."
capture_composer_state required

# Once the version is on Packagist too, an archive Composer cannot read would silently fall back to it.
locked_dist="$(jq -r --arg name "${PACKAGE}" \
  '.packages[] | select(.name == $name) | "\(.dist.url // "-") \(.dist.shasum // "-")"' "${work_dir}/required-composer.lock")"
read -r dist_url dist_shasum <<< "${locked_dist}"
if [[ "${dist_url}" == *"${archive}" && "${dist_shasum}" == "$(sha1sum "${archive}" | cut -d ' ' -f 1)" ]]; then
  say "Composer resolved ${PACKAGE} from ${archive}"
else
  fail "Composer resolved ${PACKAGE} from '${dist_url}' (sha1 ${dist_shasum}), not from ${archive}."
fi

# Added packages are the plugin, the SDK and the SDK's own dependencies. A package the shop already
# had must stay where it was.
moved="$(jq -rn --slurpfile before "${work_dir}/before-composer.lock" --slurpfile after "${work_dir}/required-composer.lock" '
  def packages: ((.packages // []) + (.["packages-dev"] // []))
    | map({key: .name, value: [.version, (.dist.reference // null)]}) | from_entries;
  ($before[0] | packages) as $was | ($after[0] | packages) as $now
  | $was | keys[] | select($was[.] != $now[.])
  | "\(.): \($was[.] | tojson) -> \($now[.] // "removed" | tojson)"')"
if [[ -z "${moved}" ]]; then
  say "no package the shop already had moved"
else
  fail "requiring the plugin moved packages the shop already had:"
  printf '        %s\n' "${moved}" >&2
fi
added="$(jq -rn --slurpfile before "${work_dir}/before-composer.lock" --slurpfile after "${work_dir}/required-composer.lock" '
  [$before[0].packages[].name] as $was
  | [$after[0].packages[] | select(.name | IN($was[]) | not) | "\(.name) \(.version)"] | join(", ")')"
say "added: ${added}"

if [[ -f "vendor/${PACKAGE}/composer.json" && ! -e "custom/plugins/${PLUGIN}" ]]; then
  say "the plugin is in vendor/${PACKAGE}, not in custom/plugins"
else
  fail "the plugin is not in vendor/${PACKAGE} alone."
fi
for sdk_package in core symfony-bundle; do
  if [[ -f "vendor/ucp-php-sdk/${sdk_package}/composer.json" ]]; then
    say "vendor/ucp-php-sdk/${sdk_package} is installed"
  else
    fail "vendor/ucp-php-sdk/${sdk_package} is missing."
  fi
done

echo "== installing and activating ${PLUGIN}"
in_shop "php bin/console plugin:refresh && php bin/console plugin:install --activate ${PLUGIN}" \
  || fail "plugin:install --activate failed."
capture_composer_state installed
if cmp -s "${work_dir}/required-composer.json" "${work_dir}/installed-composer.json" \
  && cmp -s "${work_dir}/required-composer.lock" "${work_dir}/installed-composer.lock"; then
  say "plugin:install left composer.json and composer.lock alone"
else
  fail "plugin:install changed composer.json or composer.lock, so Shopware ran Composer for the plugin."
fi

plugin_row="$(db_query "SELECT active, version, managed_by_composer, path FROM plugin WHERE name = '${PLUGIN}'")"
read -r is_active installed_version is_managed_by_composer plugin_path <<< "${plugin_row}"
if [[ "${is_active}" == "1" && "${installed_version}" == "${version}" && "${is_managed_by_composer}" == "1" ]]; then
  say "the plugin is active at ${installed_version}, managed by Composer from ${plugin_path}"
else
  fail "the plugin record is '${plugin_row}', expected active, ${version} and managed by Composer."
fi

shopware_version="$(jq -r '.packages[] | select(.name == "shopware/core") | .version | ltrimstr("v")' composer.lock)"
# 6.5 and 6.6 build with webpack to a fixed path; 6.7 builds with Vite and names the hashed entry
# in entrypoints.json.
admin_dir="/bundles/swagagenticcommerce/administration"
entrypoints_url="${SHOP_URL}${admin_dir}/.vite/entrypoints.json"
if [[ "${shopware_version}" == 6.5.* || "${shopware_version}" == 6.6.* ]]; then
  unbuilt_admin_path="${admin_dir}/js/swag-agentic-commerce.js"
else
  unbuilt_admin_path="${admin_dir}/.vite/entrypoints.json"
fi

echo "== checking the shop before the Administration build"
expect_http_200 "before the build, " / /admin /.well-known/ucp
unbuilt_admin_status="$(curl -s -o /dev/null -w '%{http_code}' --max-time 60 "${SHOP_URL}${unbuilt_admin_path}" || true)"
if [[ "${unbuilt_admin_status}" == "404" ]]; then
  say "before the build, ${unbuilt_admin_path} is not served (HTTP 404)"
else
  fail "before the build, ${unbuilt_admin_path} answers HTTP ${unbuilt_admin_status}, expected 404, so the package carries a compiled Administration."
fi

echo "== building the Administration as the project does"
build_command="bin/build-administration.sh"
if [[ "${shopware_version}" == 6.5.* ]]; then
  # 6.5 requires Node 18 to 20, and no shop image ships one; bin/ci-admin-smoke.sh relaxes it the same way.
  build_command="npm_config_engine_strict=false ${build_command}"
fi
in_shop "${build_command}" > "${work_dir}/build-administration.log" 2>&1 \
  || { tail -n 40 "${work_dir}/build-administration.log" >&2; fail "bin/build-administration.sh failed."; }
in_shop "php bin/console cache:clear" > /dev/null || fail "cache:clear failed."

echo "== checking the shop after the Administration build"
expect_http_200 "" / /admin /.well-known/ucp

if [[ "${shopware_version}" == 6.5.* || "${shopware_version}" == 6.6.* ]]; then
  admin_entry="${admin_dir}/js/swag-agentic-commerce.js"
else
  admin_entry="$(curl -fsS --max-time 60 "${entrypoints_url}" 2>/dev/null \
    | jq -r '.entryPoints["swag-agentic-commerce"].js[0] // empty' 2>/dev/null || true)"
fi
if [[ -z "${admin_entry}" ]]; then
  fail "${entrypoints_url} names no JavaScript entry for swag-agentic-commerce."
else
  [[ "${admin_entry}" == /* ]] || admin_entry="${admin_dir}/${admin_entry}"
  admin_entry_bytes="$(curl -fsS -o /dev/null -w '%{size_download}' --max-time 60 "${SHOP_URL}${admin_entry}" || echo 0)"
  if [[ "${admin_entry_bytes}" -gt 0 ]]; then
    say "the Administration entry ${admin_entry} is served (${admin_entry_bytes} bytes)"
  else
    fail "the Administration entry ${admin_entry} is not served."
  fi
fi

echo "== uninstalling ${PLUGIN}"
in_shop "php bin/console plugin:uninstall ${PLUGIN}" || fail "plugin:uninstall failed."
capture_composer_state uninstalled
if cmp -s "${work_dir}/installed-composer.json" "${work_dir}/uninstalled-composer.json" \
  && cmp -s "${work_dir}/installed-composer.lock" "${work_dir}/uninstalled-composer.lock" \
  && cmp -s "${work_dir}/installed-installed.json" "${work_dir}/uninstalled-installed.json"; then
  say "plugin:uninstall left composer.json, composer.lock and vendor/ alone"
else
  fail "plugin:uninstall changed composer.json, composer.lock or vendor/, so Shopware ran Composer for the plugin."
fi
if [[ "$(db_query "SELECT installed_at IS NULL FROM plugin WHERE name = '${PLUGIN}'")" == "1" ]]; then
  say "the plugin is uninstalled"
else
  fail "the plugin record still has an installation date after plugin:uninstall."
fi
expect_http_200 "after the uninstall, " / /admin

if [[ "${has_failed}" -eq 0 ]]; then
  echo "== PASS: ${PACKAGE} ${version} installs through Composer, runs from vendor/ with and without a built Administration and uninstalls without Composer"
fi
exit "${has_failed}"
