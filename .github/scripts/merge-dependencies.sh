#!/usr/bin/env bash
#
# Merge into `next` every Dependabot pull request that passed, all in one push, so that the pipeline runs once.
#
#   merge-dependencies.sh [--dry-run]
#
# A pull request is merged when it is Dependabot's, holds only Dependabot's commits, raises no major, and its head has a
# successful `result`. Any other stays open and stops nothing; the freshness report names it.
set -euo pipefail

export GH_REPO=${GH_REPO:-phpdot/monorepo}
dry=${1:-}

export GIT_AUTHOR_NAME="Omar Hamdan" GIT_AUTHOR_EMAIL="omar@phpdot.com"
export GIT_COMMITTER_NAME=$GIT_AUTHOR_NAME GIT_COMMITTER_EMAIL=$GIT_AUTHOR_EMAIL

merged=0

while IFS=$'\t' read -r number head title; do
  [ -n "$number" ] || continue
  commits=$(gh api --paginate "repos/$GH_REPO/pulls/$number/commits")

  if [ "$(jq -s 'add | all(.author.login == "dependabot[bot]" and .commit.verification.verified)' <<< "$commits")" != true ]; then
    echo "#$number: left open, it holds a commit that is not Dependabot's"
  elif [ "$(jq -s 'add | any(.commit.message | contains("update-type: version-update:semver-major"))' <<< "$commits")" != false ]; then
    echo "#$number: left open, it raises a major"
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
done < <(gh pr list --state open --base next --author app/dependabot --limit 100 --json number,headRefOid,title \
  --jq '.[] | [.number, .headRefOid, .title] | @tsv')

if [ "$merged" -gt 0 ]; then
  git push origin HEAD:refs/heads/next
fi
