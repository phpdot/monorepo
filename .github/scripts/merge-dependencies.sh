#!/usr/bin/env bash
#
# Merge into `next` every Dependabot pull request that passed, all in one push, so that the pipeline runs once.
#
#   merge-dependencies.sh [--dry-run]
#
# A pull request is merged when it is Dependabot's, holds only commits Dependabot made through GitHub, raises no major,
# and its head has a successful `result`. Any other stays open and stops nothing; the freshness report names it.
#
# Dependabot opens a security update on `main`, whatever its configuration says. It is held to the same conditions and
# merged into `next` like the others; `main` gets it from the pipeline.
#
# An update of composer.lock alone stays within the constraints of composer.json. Any other, an action, an image or a
# changed constraint, has nothing to stop a major, so each of its updates has to say that it is a minor or a patch.
#
# The branch of a merged pull request is deleted, unless Dependabot has written to it since: GitHub closes the pull
# request as merged once its head is on the branch it was opened on, and the branch is kept until it has. For a security
# update that is when `main` has moved, so the next run deletes it.
set -euo pipefail

export GH_REPO=${GH_REPO:-phpdot/monorepo}
dry=${1:-}

export GIT_AUTHOR_NAME="Omar Hamdan" GIT_AUTHOR_EMAIL="omar@phpdot.com"
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL

merged=()

# Whether every commit was written by Dependabot and signed by GitHub, and the last one is the head that passed.
readonly ITS_OWN='add | length > 0 and .[-1].sha == $head and all(
  .author.login == "dependabot[bot]" and .committer.login == "web-flow" and .commit.verification.verified)'

# Whether no update is a major; beyond composer.lock, whether each one also says what it is. Dependabot names no size for
# a tag such as v1.35.1: there the two versions it names say it, and an update that names neither is not merged.
readonly NO_MAJOR='
  def same_major($name): [split("\n")[]
    | select(startswith("Updates `\($name)` from ") or startswith("Bumps \($name) from ") or startswith("Bumps [\($name)]("))
    | capture(" from v?(?<old>[0-9]+)\\.[^ ]* to v?(?<new>[0-9]+)\\.")] | length > 0 and all(.old == .new);
  [add[].commit.message | . as $message | split("- dependency-name: ")[1:][]
    | split("\n")[0] as $name
    | if contains("update-type: ") then test("update-type: version-update:semver-(minor|patch)") else $message | same_major($name) end] as $small
  | (any(add[]; .commit.message | contains("version-update:semver-major")) | not) and ($locked or (($small | length) > 0 and ($small | all)))'

delete_branch() {
  local number=$1 branch=$2 head=$3
  if git push --quiet --force-with-lease="refs/heads/$branch:$head" origin ":refs/heads/$branch"; then
    echo "#$number: $branch deleted"
  else
    echo "::warning::#$number: $branch was not deleted; it is gone already, or has a commit since"
  fi
}

if [ "$dry" != --dry-run ]; then
  while IFS=$'\t' read -r number head branch; do
    [ -n "$number" ] && [ -n "$(git ls-remote origin "refs/heads/$branch")" ] || continue
    delete_branch "$number" "$branch" "$head"
  done < <(gh pr list --state merged --base main --author app/dependabot --limit 30 --json number,headRefOid,headRefName \
    --jq '.[] | [.number, .headRefOid, .headRefName] | @tsv')
fi

while IFS=$'\t' read -r number base head branch title; do
  [ -n "$number" ] || continue
  commits=$(gh api --paginate "repos/$GH_REPO/pulls/$number/commits")

  locked=$(gh api --paginate "repos/$GH_REPO/pulls/$number/files" | jq -s 'add | map(.filename) == ["composer.lock"]')

  if [ "$(jq -s --arg head "$head" "$ITS_OWN" <<< "$commits")" != true ]; then
    echo "#$number: left open, it holds a commit that is not Dependabot's"
  elif [ "$(jq -s --argjson locked "$locked" "$NO_MAJOR" <<< "$commits")" != true ]; then
    echo "#$number: left open, it raises a major, or does not say that it does not"
  elif [ "$(gh api "repos/$GH_REPO/commits/$head/check-runs?check_name=result&filter=latest" \
      --jq '[.check_runs[] | select(.app.slug == "github-actions")] | length > 0 and all(.conclusion == "success")')" != true ]; then
    echo "#$number: left open, its pipeline has not passed"
  elif [ "$dry" = --dry-run ]; then
    echo "#$number: would be merged: $title"
  else
    git fetch --quiet origin "refs/pull/$number/head"
    if git merge-base --is-ancestor "$head" HEAD; then
      echo "#$number: is on next already, and reaches $base with it"
    elif git merge --quiet --no-ff -m "$title (#$number)" "$head"; then
      echo "#$number: merged"
      merged+=("$number $base $branch $head")
    else
      git merge --abort
      echo "#$number: left open, it conflicts with next; Dependabot rebases it"
    fi
  fi
done < <(gh pr list --state open --author app/dependabot --limit 100 --json number,baseRefName,headRefOid,headRefName,title \
  --jq '.[] | select(.baseRefName == "next" or .baseRefName == "main") | [.number, .baseRefName, .headRefOid, .headRefName, .title] | @tsv')

[ "${#merged[@]}" -gt 0 ] || exit 0
git push origin HEAD:refs/heads/next

for pull in "${merged[@]}"; do
  read -r number base branch head <<< "$pull"
  if [ "$base" != next ]; then
    echo "#$number: reaches $base with the pipeline of this push; the next run deletes its branch"
    continue
  fi
  for _ in {1..12}; do
    state=$(gh pr view "$number" --json state --jq .state)
    [ "$state" != MERGED ] || break
    sleep 5
  done
  if [ "$state" != MERGED ]; then
    echo "::warning::#$number: GitHub does not say that it is merged; its branch is kept"
  else
    delete_branch "$number" "$branch" "$head"
  fi
done
