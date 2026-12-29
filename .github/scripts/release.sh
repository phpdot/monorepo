#!/usr/bin/env bash
#
# Release the head of a line, or say what stops it.
#
#   release.sh <X.Y.Z> [--dry-run]
#
# The version says the line: `0.9.0` is the head of `main`, `0.8.1` the head of `0.8`.
#
# The commit is held by a draft of the GitHub release, written before the first tag. A run that stopped half way is run
# again with the same version and goes on with that commit, even when the line has moved since. The draft is published
# after the last tag.
#
# The first version of a line opens it: the branch `0.8` on every mirror and here, `next-0.8` here, and the following
# line on `next`. Last comes what the next release needs, so an opening that stopped is seen and finished first.
set -euo pipefail

cd "$(dirname "$0")/../.."
version=$1
dry=${2:-}
tag=v$version
export GH_REPO=phpdot/monorepo
origin=origin
if [ -n "${TOKEN:-}" ]; then
  export GH_TOKEN=$TOKEN
  origin=https://x-access-token:$TOKEN@github.com/$GH_REPO.git
fi
export GIT_AUTHOR_NAME="Omar Hamdan" GIT_AUTHOR_EMAIL="omar@phpdot.com"
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL

SPLITS=$(mktemp -d)
export SPLITS
trap 'rm -rf "$SPLITS"' EXIT

stop() {
  echo "::error::$*"
  exit 1
}

line_of() {
  git show "$1:composer.json" | jq -r '.extra["branch-alias"]["dev-main"] // "" | rtrimstr(".x-dev")'
}

[[ $version =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] || stop "'$version' is not a version like 0.8.0"
line=${version%.*}
patch=${version##*.}

git fetch --quiet --tags origin '+refs/heads/*:refs/remotes/origin/*'

if [ "$patch" = 0 ]; then
  branch=main
else
  branch=$line
  git rev-parse --verify --quiet "refs/remotes/origin/$line" > /dev/null || stop "there is no line $line: the release of $line.0 opens it"
  supported=$(.github/scripts/supported-lines.sh)
  grep -qxF "$line" <<< "$supported" || stop "$line is not supported any more; supported are" $supported
  [ "$(line_of origin/next)" != "$line" ] || stop "the line after $line is not open: run the release of $line.0 again, which finishes it"
fi

held=$(gh api --paginate "repos/$GH_REPO/releases" | jq -rs --arg tag "$tag" 'add | map(select(.tag_name == $tag)) | first // empty | .target_commitish')

if [ -n "$held" ]; then
  commit=$(git rev-parse --verify --quiet "$held^{commit}") || stop "the release $tag names '$held', which is not a commit here"
  echo "going on with $tag at $commit"
else
  commit=$(git rev-parse "origin/$branch")
  ! git rev-parse --verify --quiet "refs/tags/$tag" > /dev/null || stop "$tag exists already"
fi

git merge-base --is-ancestor "$commit" "origin/$branch" || stop "$commit is not on $branch"
[ "$(line_of "$commit")" = "$line" ] || stop "$version is not on the line of $branch, $(line_of "$commit")"

last=$(git tag --list "v$line.*" | { grep -vxF "$tag" || true; } | sort -V | tail -1)
expected=$([ -z "$last" ] && echo 0 || echo $((${last##*.} + 1)))
[ "$patch" = "$expected" ] || stop "the next version on $line is $line.$expected, not $version"

passed=$(GH_TOKEN=${CHECKS_TOKEN:-${GH_TOKEN:-}} gh api "repos/$GH_REPO/commits/$commit/check-runs?check_name=result&filter=latest" \
  --jq '[.check_runs[] | select(.app.slug == "github-actions")] | any(.conclusion == "success")')
[ "$passed" = true ] || stop "$commit has no successful 'result': it did not pass the pipeline"

.github/scripts/mirrors.sh hold "$commit" "$branch" || stop "not every mirror is at this commit; let the pipeline's split finish, then run this again"

versions=$({ git tag --list 'v[0-9]*'; echo "$tag"; } | sort -uV)
# A patch says what its line got since its last version, also when a lower line has released the same fix; the first
# version of a line says what no version before it has.
before=$([ "$patch" != 0 ] && echo "$last" || awk -v tag="$tag" '$0 == tag { exit } { print }' <<< "$versions")
# shellcheck disable=SC2086
notes=$(git log --no-merges --reverse --format='- %s' "$commit" --not $before)

if [ "$dry" = --dry-run ]; then
  .github/scripts/mirrors.sh plan "$commit" "$tag" "$last"
  printf '%s would be released at %s, the head of %s, with these notes:\n%s\n' "$tag" "$commit" "$branch" "$notes"
  exit 0
fi

if [ -z "$held" ]; then
  gh release create "$tag" --draft --target "$commit" --title "$tag" --notes-file - <<< "$notes"
fi

.github/scripts/mirrors.sh tag "$commit" "$tag" "$last"

if ! git rev-parse --verify --quiet "refs/tags/$tag" > /dev/null; then
  git push --quiet "$origin" "$commit:refs/tags/$tag"
fi

latest=$([ "$(tail -1 <<< "$versions")" = "$tag" ] && echo true || echo false)
gh release edit "$tag" --draft=false --latest="$latest"

if [ "$patch" = 0 ]; then
  .github/scripts/mirrors.sh open "$commit" "$line"

  for opened in "$line" "next-$line"; do
    if ! git rev-parse --verify --quiet "refs/remotes/origin/$opened" > /dev/null; then
      git push --quiet "$origin" "$commit:refs/heads/$opened"
    elif ! git merge-base --is-ancestor "$commit" "origin/$opened"; then
      stop "there is a branch $opened without $commit; a person looks"
    fi
  done

  next=${line%.*}.$((${line#*.} + 1))
  if [ "$(line_of origin/next)" = "$line" ]; then
    git checkout --quiet --detach origin/next
    bin/line "$next"
    git commit --quiet --all -m "Open the $next line: dev-main is $next.x-dev and every phpdot constraint follows"
    git push --quiet "$origin" HEAD:refs/heads/next
  fi
fi
