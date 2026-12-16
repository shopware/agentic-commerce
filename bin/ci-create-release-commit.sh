#!/usr/bin/env bash
#
# Creates the commit a release tag points to: HEAD plus the compiled Administration of the release
# archive. Packagist serves the tagged commit, and main does not track the compiled files.
#
# Prints the commit's SHA. Branch, index and working tree stay as they are, so nothing but a tag
# keeps the commit. The same HEAD and archive always give the same SHA, so a re-run of a release
# that failed after pushing the tag pushes the same tag again.
#
# Usage: bin/ci-create-release-commit.sh <extension-zip>
set -euo pipefail

if [[ $# -ne 1 ]]; then
  echo "Usage: bin/ci-create-release-commit.sh <extension-zip>" >&2
  exit 2
fi

PLUGIN_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly PLUGIN="SwagAgenticCommerce"
readonly BUNDLE_PATH="src/Resources/public/administration"

work_dir="$(mktemp -d)"
trap 'rm -rf "${work_dir}"' EXIT

if ! unzip -q "$1" "${PLUGIN}/${BUNDLE_PATH}/*" -d "${work_dir}"; then
  echo "FAIL: ${PLUGIN}/${BUNDLE_PATH} could not be extracted from $1." >&2
  echo "      The release commit needs the compiled Administration from that folder." >&2
  exit 1
fi

cd "${PLUGIN_ROOT}"
git_dir="$(git rev-parse --absolute-git-dir)"
parent="$(git rev-parse HEAD)"
commit_date="$(git show -s --format=%cI "${parent}")"

export GIT_INDEX_FILE="${work_dir}/index"
git read-tree "${parent}"
# -f, because .gitignore excludes the compiled files.
(cd "${work_dir}/${PLUGIN}" && git --git-dir="${git_dir}" --work-tree=. add -f -- "${BUNDLE_PATH}")
tree="$(git write-tree)"

commit="$(
  GIT_AUTHOR_NAME="github-actions[bot]" GIT_AUTHOR_EMAIL="41898282+github-actions[bot]@users.noreply.github.com" \
  GIT_COMMITTER_NAME="github-actions[bot]" GIT_COMMITTER_EMAIL="41898282+github-actions[bot]@users.noreply.github.com" \
  GIT_AUTHOR_DATE="${commit_date}" GIT_COMMITTER_DATE="${commit_date}" \
    git commit-tree --no-gpg-sign "${tree}" -p "${parent}" \
    -m "chore(release): add the compiled Administration of $(jq -r '.version' composer.json)"
)"

git archive --format=zip --prefix="${PLUGIN}/" -o "${work_dir}/package.zip" "${commit}"
bin/ci-assert-zip-admin-bundle.sh "${work_dir}/package.zip" >&2

echo "${commit}"
