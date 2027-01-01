#!/usr/bin/env bash
# Tests plugin-versions.sh without the network: `git` and `gh` are stand-ins.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -r "$TMP"' EXIT

A=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa   # bcc-trust main
B=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb   # bcc-search main
P=cccccccccccccccccccccccccccccccccccccccc   # head of the partner

cat > "$TMP/git" <<STUB
#!/usr/bin/env bash
[ -n "\${NO_MAIN:-}" ] && exit 0
case "\$2" in
  *bcc-trust.git)  printf '$A\trefs/heads/main\n' ;;
  *bcc-search.git) printf '$B\trefs/heads/main\n' ;;
esac
STUB
cat > "$TMP/gh" <<'STUB'
#!/usr/bin/env bash
case "$2" in
  */pulls/*)
    [ -n "${NO_PULL:-}" ] && exit 1
    # GitHub's answer, read with the script's own --jq expression.
    read -r state base repo sha <<< "$PULL"
    printf '{"state":"%s","base":{"ref":"%s","sha":"-","repo":{"full_name":"-"}},"head":{"ref":"-","sha":"%s","repo":{"full_name":"%s"}}}' \
      "$state" "$base" "$sha" "$repo" | jq -r "$4"
    ;;
  *) echo "success (link)" ;;
esac
STUB
chmod +x "$TMP/git" "$TMP/gh"

failed=0
# name | expected exit | expected output lines (or a part of the message) | text
check() {
  local name="$1" want="$2" expect="$3" body="$4" rc=0 out
  : > "$TMP/out"
  out="$(PATH="$TMP:$PATH" PR_BODY="$body" GITHUB_OUTPUT="$TMP/out" GITHUB_STEP_SUMMARY=/dev/null \
    bash "$HERE/plugin-versions.sh" 2>&1)" || rc=$?
  if [ "$want" = ok ]; then
    [ "$rc" -eq 0 ] && [ "$(tr '\n' ' ' < "$TMP/out")" = "$expect " ] && { echo "ok   $name"; return; }
  else
    [ "$rc" -ne 0 ] && [[ "$out" == *"$expect"* ]] && { echo "ok   $name"; return; }
  fi
  failed=1
  echo "FAIL $name (exit $rc)"; echo "$out"; cat "$TMP/out"
}

NONE="trust=$A trust_partner= search=$B search_partner="
export PULL="open main simontx1983/bcc-trust $P"
check 'no text'                      ok  "$NONE" ''
check 'text without the line'        ok  "$NONE" $'Repairs a read.\n\nTested with care.\nTested with: a real database.'
check 'a partner'                    ok  "trust=$A trust_partner=$P search=$B search_partner=" $'One.\r\nTested with: bcc-trust #12 @ '"$P"$'\r\nTwo.'
check 'the short commit'             bad 'must read exactly' "Tested with: bcc-trust #12 @ ${P:0:8}"
check 'only the number'              bad 'must read exactly' 'Tested with: bcc-trust #12'
check 'no plugin named'              bad 'must read exactly' 'Tested with: #12'
check 'another repository'           bad 'must read exactly' "Tested with: bcc-frontend #12 @ $P"
check 'written as a list'            bad 'must read exactly' "- tested with: bcc-trust #12 @ $P"
check 'as a quote'                   bad 'must read exactly' "> Tested with: bcc-trust #12 @ $P"
check 'in a numbered list'           bad 'must read exactly' "1. **Tested with:** bcc-trust #12 @ $P"
check 'something after it'           bad 'must read exactly' "Tested with: bcc-trust #12 @ $P; id"
check 'named twice'                  bad 'named twice' "Tested with: bcc-trust #12 @ $P"$'\n'"Tested with: bcc-trust #12 @ $P"
PULL="closed main simontx1983/bcc-trust $P"     check 'closed'            bad 'must be open' "Tested with: bcc-trust #12 @ $P"
PULL="open other simontx1983/bcc-trust $P"      check 'not into main'     bad 'must be open' "Tested with: bcc-trust #12 @ $P"
PULL="open main someone/bcc-trust $P"           check 'a fork'            bad 'must be open' "Tested with: bcc-trust #12 @ $P"
PULL="open main simontx1983/bcc-trust $A"       check 'moved on since'    bad 'must be open' "Tested with: bcc-trust #12 @ $P"
NO_PULL=1 check 'the partner cannot be read'    bad 'could not read bcc-trust #12' "Tested with: bcc-trust #12 @ $P"
NO_MAIN=1 check 'main cannot be read'           bad 'could not read the main commit' ''

[ "$failed" -eq 0 ] && echo 'ALL GREEN' || { echo 'RED'; exit 1; }
