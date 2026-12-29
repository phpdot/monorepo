#!/usr/bin/env bash
#
# Merge into `next` every Dependabot pull request that passed, all in one push, so that the pipeline runs once.
#
#   merge-dependencies.sh [--dry-run]
#
# A pull request is merged when it is Dependabot's, holds only commits Dependabot made through GitHub, raises no major,
# and its head has a successful `result`. Any other stays open and stops nothing; the freshness report names it.
#
# An action or an image has no constraint to stop a major, so each of its updates has to say that it is a minor or a
# patch. Composer updates stay within the constraints of composer.json.
set -euo pipefail

export GH_REPO=${GH_REPO:-phpdot/monorepo}
dry=${1:-}

export GIT_AUTHOR_NAME="Omar Hamdan" GIT_AUTHOR_EMAIL="omar@phpdot.com"
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL

merged=0

# Whether every commit was written by Dependabot and signed by GitHub, and the last one is the head that passed.
readonly ITS_OWN='add | length > 0 and .[-1].sha == $head and all(
  .author.login == "dependabot[bot]" and .committer.login == "web-flow" and .commit.verification.verified)'

# Whether no update is a major; outside Composer, whether each one also says what it is. Dependabot names no size for
# a tag such as v1.35.1: there the two versions it names say it, and an update that names neither is not merged.
readonly NO_MAJOR='
  def same_major($name): [split("\n")[]
    | select(startswith("Updates `\($name)` from ") or startswith("Bumps \($name) from ") or startswith("Bumps [\($name)]("))
    | capture(" from v?(?<old>[0-9]+)\\.[^ ]* to v?(?<new>[0-9]+)\\.")] | length > 0 and all(.old == .new);
  [add[].commit.message | . as $message | split("- dependency-name: ")[1:][]
    | split("\n")[0] as $name
    | if contains("update-type: ") then test("update-type: version-update:semver-(minor|patch)") else $message | same_major($name) end] as $small
  | (any(add[]; .commit.message | contains("version-update:semver-major")) | not) and ($composer or (($small | length) > 0 and ($small | all)))'

while IFS=$'\t' read -r number head branch title; do
  [ -n "$number" ] || continue
  commits=$(gh api --paginate "repos/$GH_REPO/pulls/$number/commits")

  composer=$([[ $branch == dependabot/composer/* ]] && echo true || echo false)

  if [ "$(jq -s --arg head "$head" "$ITS_OWN" <<< "$commits")" != true ]; then
    echo "#$number: left open, it holds a commit that is not Dependabot's"
  elif [ "$(jq -s --argjson composer "$composer" "$NO_MAJOR" <<< "$commits")" != true ]; then
    echo "#$number: left open, it raises a major, or does not say that it does not"
  elif [ "$(gh api "repos/$GH_REPO/commits/$head/check-runs?check_name=result&filter=latest" \
      --jq '[.check_runs[] | select(.app.slug == "github-actions")] | length > 0 and all(.conclusion == "success")')" != true ]; then
    echo "#$number: left open, its pipeline has not passed"
  elif [ "$dry" = --dry-run ]; then
    echo "#$number: would be merged: $title"
  else
    git fetch --quiet origin "refs/pull/$number/head"
    if git merge --quiet --no-ff -m "$title (#$number)" "$head"; then
      echo "#$number: merged"
      merged=$((merged + 1))
    else
      git merge --abort
      echo "#$number: left open, it conflicts with next; Dependabot rebases it"
    fi
  fi
done < <(gh pr list --state open --base next --author app/dependabot --limit 100 --json number,headRefOid,headRefName,title \
  --jq '.[] | [.number, .headRefOid, .headRefName, .title] | @tsv')

if [ "$merged" -gt 0 ]; then
  git push origin HEAD:refs/heads/next
fi
