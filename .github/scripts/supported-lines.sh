#!/usr/bin/env bash
#
# Print the supported lines, the older first: the two newest that were released.
#
# A released line is a branch named after it, `0.8`, which the release of its first version makes. An older one keeps
# its branch and its tags, and gets nothing more.
set -euo pipefail

cd "$(dirname "$0")/../.."
git for-each-ref --format='%(refname:lstrip=3)' refs/remotes/origin | { grep -xE '[0-9]+\.[0-9]+' || true; } | sort -V | tail -2
