#!/usr/bin/env bash
# Stops a release whose version does not match, or that Packagist would not see. Needs VERSION, such as 0.1.0.
set -euo pipefail
cd "$(dirname "$0")/.."
fail() { echo "::error::$1"; exit 1; }

[[ $VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc)\.?[0-9]+)?$ ]] || fail "Use a version such as 0.1.0, without a v."
[ "$GITHUB_REF" = refs/heads/main ] || fail "Release from the main branch."

for file in rust/Cargo.toml rust/macros/Cargo.toml; do
    crate=$(awk -F'"' '/^version = /{print $2; exit}' $file)
    [ "$crate" = "$VERSION" ] || fail "$file says $crate. Change it to $VERSION first."
done

awk -v v="$VERSION" '$1 == "##" && $2 == v {found = 1} END {exit !found}' CHANGELOG.md || fail "Add a \"## $VERSION\" section to CHANGELOG.md."

# A signed tag points at a tag object; ^{} gives the commit it tags.
tag=$(git ls-remote "https://github.com/$GITHUB_REPOSITORY" "refs/tags/v$VERSION" "refs/tags/v$VERSION^{}" | tail -1 | cut -f1)
[ -z "$tag" ] || [ "$tag" = "$GITHUB_SHA" ] || fail "v$VERSION is already released from another commit. Choose a new version."

package=$(jq -r .name composer.json)
status=$(curl -sSL -o /dev/null -w '%{http_code}' "https://packagist.org/packages/$package.json")
[ "$status" = 200 ] || fail "Packagist answered $status for $package. Submit it there first. See RELEASING.md."

echo "Ready to release $VERSION"
