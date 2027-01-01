#!/usr/bin/env bash
# Which commit of bcc-trust and bcc-search a bcc-core pull request is tested
# with. Used by .github/workflows/dependents.yml; tested by
# plugin-versions.test.sh next to it.
#
# Without a partner it is each plugin's main. A bcc-core change that can't be
# green without a change in a plugin names that pull request on a line of its
# own in the pull request's text, with the full commit:
#
#   Tested with: bcc-trust #1233 @ 8965735e544c298b3f02f461ce7621f3012f8932
#
# Then the plugin is tested as main with that commit merged in. Any line with
# "Tested with:" and a plugin or a number must have exactly this form and name an
# open pull request into main of that plugin at exactly that commit. Otherwise the
# run fails: it must never quietly fall back to main.
#
# In:  PR_BODY (may be empty), GITHUB_OUTPUT, GH_TOKEN
# Out: trust, trust_partner, search, search_partner (partner: SHA or empty)
set -euo pipefail

OWNER=simontx1983
SHA='[0-9a-f]{40}'

# To stderr: main_of() runs inside $( ), which would swallow the message.
stop() { echo "::error::$1" >&2; exit 1; }

main_of() {
  local sha
  sha="$(git ls-remote "https://github.com/$OWNER/$1.git" refs/heads/main | cut -f1)"
  [[ "$sha" =~ ^$SHA$ ]] || stop "could not read the main commit of $1"
  echo "$sha"
}

# For information only: a plugin whose own main is red makes this run red too.
last_main_run() {
  gh api "repos/$OWNER/$1/actions/workflows/ci.yml/runs?branch=main&event=push&status=completed&per_page=1" \
    --jq '.workflow_runs[0] | .conclusion + " (" + .html_url + ")"' 2>/dev/null || echo unknown
}

declare -A PARTNER=([bcc-trust]='' [bcc-search]='')
declare -A NUMBER=([bcc-trust]='' [bcc-search]='')

while IFS= read -r line; do
  line="${line%$'\r'}"
  shopt -s nocasematch
  if [[ ! "$line" =~ Tested[[:space:]]+with[*_]*:.*(bcc-|\#[0-9]) ]]; then
    shopt -u nocasematch
    continue
  fi
  shopt -u nocasematch
  if [[ ! "$line" =~ ^Tested\ with:\ (bcc-trust|bcc-search)\ \#([0-9]+)\ @\ ($SHA)$ ]]; then
    stop "the 'Tested with' line must read exactly: Tested with: bcc-trust #<number> @ <full commit>"
  fi
  plugin="${BASH_REMATCH[1]}" number="${BASH_REMATCH[2]}" sha="${BASH_REMATCH[3]}"
  [ -z "${PARTNER[$plugin]}" ] || stop "$plugin is named twice"

  is="$(gh api "repos/$OWNER/$plugin/pulls/$number" \
    --jq '[.state, .base.ref, .head.repo.full_name, .head.sha] | join(" ")')" \
    || stop "could not read $plugin #$number"
  [ "$is" = "open main $OWNER/$plugin $sha" ] \
    || stop "$plugin #$number must be open, go into main, come from our own repository and stand at $sha; it is: $is"
  PARTNER[$plugin]="$sha" NUMBER[$plugin]="$number"
done <<< "${PR_BODY:-}"

{
  echo "### Which plugins this bcc-core is tested with"
  for plugin in bcc-trust bcc-search; do
    main="$(main_of "$plugin")"
    key="${plugin#bcc-}"
    echo "$key=$main" >> "$GITHUB_OUTPUT"
    echo "${key}_partner=${PARTNER[$plugin]}" >> "$GITHUB_OUTPUT"
    if [ -n "${PARTNER[$plugin]}" ]; then
      echo "- **$plugin: main $main WITH its pull request #${NUMBER[$plugin]} (${PARTNER[$plugin]}) merged in.** Green only together with it."
    else
      echo "- $plugin: main $main"
    fi
    echo "  - last finished run of that main: $(last_main_run "$plugin")"
  done
} | tee -a "${GITHUB_STEP_SUMMARY:-/dev/null}"
