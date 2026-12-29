#!/usr/bin/env bash
#
# The public mirrors, one repository per package.
#
#   mirrors.sh exist             every package has its repository
#   mirrors.sh split <commit>    push each package's history to its mirror's main
#   mirrors.sh hold <commit>     every mirror's main holds that commit's split
#   mirrors.sh plan <commit> <tag> [<previous tag>]
#   mirrors.sh tag <commit> <tag> [<previous tag>]
#
# A split is `git subtree split`: the same history gives the same commits on any machine, so every push is a
# fast-forward and none is ever forced. A refused push means a mirror was written by something else; a person looks.
#
# Published tags never move. `tag` plans every package first and writes nothing if one of them would.
#
# TOKEN is the App's. MIRRORS is where the repositories are, for trying this against copies of them.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
cd "$root"
export GIT_TERMINAL_PROMPT=0
export MIRRORS=${MIRRORS:-https://${TOKEN:+x-access-token:$TOKEN@}github.com/phpdot}

# Only the network is tried again.
retry() {
  local attempt
  for attempt in 1 2 3; do
    "$@" && return 0
    sleep $((attempt * 5))
  done
  "$@"
}

address() {
  echo "$MIRRORS/$1.git"
}

split_of() {
  git subtree split --quiet --prefix="packages/$1" "$2"
}

on_mirror() {
  retry git ls-remote "$(address "$1")" "$2" | cut -f1
}

# Whether the mirror's main is at the split, or already past it.
holds() {
  local package=$1 split=$2 main
  main=$(on_mirror "$package" refs/heads/main)
  [ "$main" = "$split" ] && return 0
  [ -n "$main" ] || return 1
  retry git fetch --quiet --no-tags --no-write-fetch-head "$(address "$package")" refs/heads/main || return 1
  git merge-base --is-ancestor "$split" "$main"
}

one_exist() {
  retry git ls-remote "$(address "$1")" > /dev/null 2>&1 \
    || { echo "::error::packages/$1 has no mirror. Create the repository phpdot/$1, public and completely empty, with the two rulesets of the others."; return 1; }
}

one_split() {
  local split
  split=$(split_of "$1" "$2")
  if holds "$1" "$split"; then
    echo "$1: main already holds $split"
  else
    retry git push --quiet "$(address "$1")" "$split:refs/heads/main" || { echo "::error::$1: the mirror refused $split"; return 1; }
    echo "$1: main -> $split"
  fi
}

one_hold() {
  local split
  split=$(split_of "$1" "$2")
  holds "$1" "$split" || { echo "::error::$1: the mirror's main does not hold $split"; return 1; }
}

# Prints "<package> <split>" for a tag to push, "<package> -" for one there is nothing to do for.
one_plan() {
  local package=$1 commit=$2 tag=$3 previous=${4:-} split present
  if [ "${tag##*.}" != 0 ] && [ -n "$previous" ] && git diff --quiet "$previous" "$commit" -- "packages/$package"; then
    echo "$package - unchanged since $previous"
    return 0
  fi
  split=$(split_of "$package" "$commit")
  present=$(on_mirror "$package" "refs/tags/$tag")
  if [ -z "$present" ]; then
    echo "$package $split"
  elif [ "$present" = "$split" ]; then
    echo "$package - already tagged"
  else
    echo "::error::$package: $tag is published at $present and this commit's split is $split; a published tag never moves" >&2
    return 1
  fi
}

one_tag() {
  local package=$1 tag=$2 split=$3
  retry git push --quiet "$(address "$package")" "$split:refs/tags/$tag" || { echo "::error::$package: $tag could not be pushed"; return 1; }
  echo "$package: $tag -> $split"
}

export -f retry address split_of on_mirror holds one_exist one_split one_hold one_plan one_tag

# Run one of the functions above for every package, some side by side; fails if any did, after all have run.
every() {
  local function=$1
  shift
  find packages -mindepth 1 -maxdepth 1 -type d -exec basename {} \; | sort \
    | xargs -P "$(getconf _NPROCESSORS_ONLN)" -I{} bash -euo pipefail -c "$function"' "$@"' "$function" {} "$@"
}

case "${1:-}" in
  exist) every one_exist ;;
  split) every one_split "$2" ;;
  hold) every one_hold "$2" ;;
  plan) every one_plan "${@:2}" ;;
  tag)
    plan=$(every one_plan "${@:2}") || { echo "::error::nothing was tagged"; exit 1; }
    awk '$2 == "-"' <<< "$plan"
    awk '$2 != "-"' <<< "$plan" | xargs -P 4 -L 1 bash -euo pipefail -c 'one_tag "$2" "$1" "$3"' tag "$3"
    ;;
  *) sed -n '3,9p' "$0"; exit 2 ;;
esac
