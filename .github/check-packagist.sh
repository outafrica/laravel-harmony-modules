#!/usr/bin/env bash
# Waits up to ten minutes for Packagist to list a version made from this commit. Needs VERSION, such as 0.1.0.
set -euo pipefail
cd "$(dirname "$0")/.."
package=$(jq -r .name composer.json)
for _ in $(seq 1 40); do
    found=$(curl -sS "https://repo.packagist.org/p2/$package.json" | jq -r --arg name "$package" --arg v "v$VERSION" '.packages[$name][]? | select(.version == $v) | .source.reference' 2> /dev/null || true)
    if [ "$found" = "$GITHUB_SHA" ]; then echo "Packagist has $package v$VERSION"; exit 0; fi
    [ -z "$found" ] || { echo "::error::Packagist has v$VERSION from another commit: $found"; exit 1; }
    sleep 15
done
echo "::error::Packagist does not list v$VERSION yet. Press Update on https://packagist.org/packages/$package, then run this job again."
exit 1
