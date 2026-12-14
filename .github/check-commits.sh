#!/usr/bin/env bash
# Checks that commit messages look like "fix(scope): description". Needs a range, such as origin/main..HEAD.
set -euo pipefail
pattern='^[0-9a-f]+ (feat|fix|perf|refactor|docs|test|build|ci|chore|style|revert)(\([a-z0-9._/-]+\))?!?: .+'
commits=$(git log --no-merges --format='%h %s' "$1")
if bad=$(grep -vE "$pattern" <<< "${commits:-0 ci: none}"); then
    echo "::error::Write commit messages like \"fix(scope): description\". See CONTRIBUTING.md."
    echo "$bad"
    exit 1
fi
