#!/usr/bin/env bash
#
# Move a line to a commit that passed the pipeline.
#
#   promote.sh <branch> <commit>
#
# `next` leads to `main` and `next-0.8` to `0.8`. The move is a fast-forward or it is refused.
#
# A line is never made here: the release of its first version opens it, on the monorepo and on every mirror. A commit
# whose manifests are on another line is refused, which is what a merge in the wrong direction, `next` into `next-0.8`,
# would bring.
set -euo pipefail

cd "$(dirname "$0")/../.."
branch=$1
commit=$2
origin=origin
[ -z "${TOKEN:-}" ] || origin=https://x-access-token:$TOKEN@github.com/phpdot/monorepo.git

stop() {
  echo "::error::$*"
  exit 1
}

if [ "$branch" = next ]; then
  line=main
elif [[ $branch =~ ^next-([0-9]+\.[0-9]+)$ ]]; then
  line=${BASH_REMATCH[1]}
else
  stop "$branch leads to no line"
fi

git fetch --quiet origin '+refs/heads/*:refs/remotes/origin/*'
git rev-parse --verify --quiet "refs/remotes/origin/$line" > /dev/null \
  || stop "there is no line $line: the release of $line.0 opens it, and nothing else does"

on=$(git show "$commit:composer.json" | jq -r '.extra["branch-alias"]["dev-main"] // "no line"')
[ "$line" = main ] || [ "$on" = "$line.x-dev" ] || stop "$commit is on $on, not on $line.x-dev: a line is merged upwards, never into an older one"

if git merge-base --is-ancestor "$commit" "origin/$line"; then
  echo "$line already holds $commit"
else
  git push --quiet "$origin" "$commit:refs/heads/$line"
  echo "$line -> $commit"
fi

[ -z "${GITHUB_OUTPUT:-}" ] || echo "line=$line" >> "$GITHUB_OUTPUT"
