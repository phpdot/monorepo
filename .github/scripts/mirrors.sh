#!/usr/bin/env bash
#
# The public mirrors, one repository per package. A line is a branch: `main`, or `0.8` once it was released.
#
#   mirrors.sh exist                    every package has its repository
#   mirrors.sh split <commit> <line>    push each package's history to that branch of its mirror
#   mirrors.sh hold <commit> <line>     that branch of every mirror holds the commit's split
#   mirrors.sh open <commit> <line>     make that branch on every mirror that lacks it
#   mirrors.sh plan <commit> <tag> [<previous tag>]
#   mirrors.sh tag <commit> <tag> [<previous tag>]
#
# A split is `git subtree split`: the same history gives the same commits on any machine, so every push is a
# fast-forward and none is ever forced. A refused push means a mirror was written by something else; a person looks.
#
# The packages are the ones of the commit, not of this checkout: a released line has the packages it was released with.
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

# A split takes long and never changes, so whoever needs it more than once names a directory in SPLITS to keep it in.
split_of() {
  local kept=${SPLITS:+$SPLITS/$1-$2} split
  if [ -n "$kept" ] && [ -s "$kept" ]; then
    cat "$kept"
    return 0
  fi
  split=$(git subtree split --quiet --prefix="packages/$1" "$2") || return 1
  [ -z "$kept" ] || echo "$split" > "$kept"
  echo "$split"
}

on_mirror() {
  retry git ls-remote "$(address "$1")" "$2" | cut -f1
}

# Whether the mirror's branch, whose head is given, is at the split or already past it.
holds() {
  local package=$1 split=$2 line=$3 head=$4
  [ "$head" = "$split" ] && return 0
  [ -n "$head" ] || return 1
  retry git fetch --quiet --no-tags --no-write-fetch-head "$(address "$package")" "refs/heads/$line" || return 1
  git merge-base --is-ancestor "$split" "$head"
}

one_exist() {
  retry git ls-remote "$(address "$1")" > /dev/null 2>&1 \
    || { echo "::error::packages/$1 has no mirror. Create the repository phpdot/$1, public and completely empty, with the two rulesets of the others."; return 1; }
}

# A new mirror is empty, and its first push makes `main`; any other line is made by `open`.
one_split() {
  local package=$1 commit=$2 line=$3 split head
  split=$(split_of "$package" "$commit")
  head=$(on_mirror "$package" "refs/heads/$line")
  if [ -z "$head" ] && [ "$line" != main ]; then
    echo "::error::$package: the mirror has no line $line; the release of $line.0 opens it"
    return 1
  elif holds "$package" "$split" "$line" "$head"; then
    echo "$package: $line already holds $split"
  else
    retry git push --quiet "$(address "$package")" "$split:refs/heads/$line" || { echo "::error::$package: the mirror refused $split"; return 1; }
    echo "$package: $line -> $split"
  fi
}

one_hold() {
  local package=$1 commit=$2 line=$3 split head
  split=$(split_of "$package" "$commit")
  head=$(on_mirror "$package" "refs/heads/$line")
  holds "$package" "$split" "$line" "$head" || { echo "::error::$package: the mirror's $line does not hold $split"; return 1; }
}

one_open() {
  local package=$1 commit=$2 line=$3 split head
  split=$(split_of "$package" "$commit")
  head=$(on_mirror "$package" "refs/heads/$line")
  if [ -z "$head" ]; then
    retry git push --quiet "$(address "$package")" "$split:refs/heads/$line" || { echo "::error::$package: the mirror refused $split"; return 1; }
    echo "$package: $line opened at $split"
  elif ! holds "$package" "$split" "$line" "$head"; then
    echo "::error::$package: the mirror has a branch $line without $split; a person looks"
    return 1
  fi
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

export -f retry address split_of on_mirror holds one_exist one_split one_hold one_open one_plan one_tag

# Run one of the functions above for every package of a commit, some side by side; fails if any did, after all have run.
every() {
  local function=$1 commit=$2
  shift
  git ls-tree -d --name-only "$commit:packages" \
    | xargs -P "$(getconf _NPROCESSORS_ONLN)" -I{} bash -euo pipefail -c "$function"' "$@"' "$function" {} "$@"
}

case "${1:-}" in
  exist) every one_exist HEAD ;;
  split) every one_split "$2" "$3" ;;
  hold) every one_hold "$2" "$3" ;;
  open) every one_open "$2" "$3" ;;
  plan) every one_plan "${@:2}" ;;
  tag)
    plan=$(every one_plan "${@:2}") || { echo "::error::nothing was tagged"; exit 1; }
    awk '$2 == "-"' <<< "$plan"
    awk '$2 != "-"' <<< "$plan" | xargs -P 4 -L 1 bash -euo pipefail -c 'one_tag "$2" "$1" "$3"' tag "$3"
    ;;
  *) sed -n '3,10p' "$0"; exit 2 ;;
esac
