#!/usr/bin/env bash
# vhost-aiblock.sh <domain> <on|off> [--no-reload]
# Refuse known AI-crawler User-Agents (GPTBot, ClaudeBot, Perplexity, CCBot,
# Bytespider — the set the Stats page shows as "AI crawlers"). A rewrite block
# marked AIBLOCK-START/END inside the rules heredoc, just before CUSTOM-START,
# answering 403 — the same managed-block pattern as vhost-noexec.sh, and
# carried byte-verbatim on every vhost re-render (vhost-add.sh).
# This is a blunt instrument on purpose: it stops the crawlers that take
# content for model training while leaving search bots alone. `off` removes
# the block; both directions are idempotent.
set -euo pipefail
D="${1:?}"; ACT="${2:?}"; shift 2
NORELOAD=0
while (( $# )); do
  case "$1" in
    --no-reload) NORELOAD=1; shift ;;
    *) echo "unknown flag: $1"; exit 1 ;;
  esac
done
[[ "$D" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ && "$D" != *..* ]] || { echo "bad domain"; exit 1; }
[[ "$ACT" == on || "$ACT" == off ]] || { echo "want on|off"; exit 1; }
F="/usr/local/lsws/conf/vhosts/$D/vhost.conf"
[[ -f "$F" && ! -L "$F" ]] || { echo "no vhost.conf for $D"; exit 1; }
awk '/^context \/ \{/{c=1} c&&/rules[[:space:]]+<<<END_rules/{f=1} c&&/^\}/{c=0} END{exit !f}' "$F" || { echo "REFUSED: no rewrite rules block in context / of $F"; exit 1; }

cp -a "$F" "$F.pre-aiblock"
# strip any existing block first (idempotent both directions)
awk '/^    # AIBLOCK-START/{skip=1} !skip{print} /^    # AIBLOCK-END/{skip=0}' "$F" > "$F.tmp" && cat "$F.tmp" > "$F" && rm -f "$F.tmp"

if [[ "$ACT" == on ]]; then
  # the UA list matches AccessStats::AI_BOTS (tests pin them equal)
  {
    echo "    # AIBLOCK-START (KarnakPanel: AI crawlers refused — vhost-aiblock.sh off to remove)"
    echo '    RewriteCond %{HTTP_USER_AGENT} (GPTBot|ChatGPT-User|OAI-SearchBot|ClaudeBot|Claude-Web|anthropic-ai|PerplexityBot|Perplexity-User|CCBot|Bytespider) [NC]'
    echo '    RewriteRule ^ - [F,L]'
    echo "    # AIBLOCK-END"
  } > "$F.block"
  if grep -q '^    # CUSTOM-START' "$F"; then
    awk 'NR==FNR{b=b $0 "\n"; next} /^    # CUSTOM-START/ && !done{printf "%s", b; done=1} {print}' "$F.block" "$F" > "$F.tmp"
  else
    # hand-made / system vhost without the CUSTOM markers: top of context / rules
    awk 'NR==FNR{b=b $0 "\n"; next} {print} /^context \/ \{/{c=1} c && !done && /rules[[:space:]]+<<<END_rules/{printf "%s", b; done=1}' "$F.block" "$F" > "$F.tmp"
  fi
  cat "$F.tmp" > "$F" && rm -f "$F.tmp" "$F.block"
  [[ "$(grep -c '^    # AIBLOCK-START' "$F")" == 1 ]] && grep -qF 'RewriteCond %{HTTP_USER_AGENT} (GPTBot' "$F" \
    || { cp -a "$F.pre-aiblock" "$F"; rm -f "$F.pre-aiblock"; echo "insert failed — previous config kept"; exit 1; }
fi
rm -f "$F.pre-aiblock"

# panel state follows the file (also run by hand). Best-effort: pre-migration
# DBs lack the column; $D is regex-validated above.
PASS="$(cat /root/.skypanel-dbpass 2>/dev/null || echo "")"
if [[ -n "$PASS" ]]; then
  ON=0; [[ "$ACT" == on ]] && ON=1
  MYSQL_PWD="$PASS" mysql -uskypanel skypanel -e "UPDATE domains SET ai_block=$ON WHERE domain='$D';" 2>/dev/null || true
fi
if [[ "$NORELOAD" == "0" ]]; then
  /usr/local/lsws/bin/lswsctrl reload 2>/dev/null || systemctl reload lsws 2>/dev/null || true
fi
echo "AI-crawler block $ACT for $D"
