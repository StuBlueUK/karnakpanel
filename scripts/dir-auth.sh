#!/usr/bin/env bash
# dir-auth.sh <domain> [apply] [--no-reload] [--no-verify]
# Directory passwords: render HTTP Basic Auth for the folders stored in
# dir_auth/dir_auth_users into this site's OLS vhost.
#   - one realm definition per protected folder (vhost level — nesting it in a
#     context is silently ignored and denies everything)
#   - htpasswd files $VH/htpasswd-dp<id>, SHA-256 crypt, nobody-readable
#   - subfolder contexts, or realm+authName on the existing `context /` for
#     the whole site (plus a /.well-known exemption so ACME keeps working)
# The block is marked DIRAUTH-START/END; vhost-add.sh carries it byte-verbatim
# across re-renders, so a rewrite/SSL refresh never silently unprotects a site.
# Basic Auth is only rendered on a site with a usable certificate AND the
# managed HTTP->HTTPS redirect — plain HTTP would leak the password.
# Idempotent: re-running rebuilds exactly what the database says.
set -euo pipefail
D="${1:?}"; shift || true
[[ "$D" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ && "$D" != *..* ]] || { echo "bad domain"; exit 1; }
NORELOAD=0; VERIFY=1
for a in "$@"; do
  case "$a" in
    apply) ;;
    --no-reload) NORELOAD=1 ;;
    --no-verify) VERIFY=0 ;;
    *) echo "unknown arg: $a"; exit 1 ;;
  esac
done
P="$(cat /root/.skypanel-dbpass 2>/dev/null || echo "")"
[[ -n "$P" ]] || { echo "no panel db pass"; exit 1; }
mquery() { MYSQL_PWD="$P" mysql -uskypanel skypanel -N -B --raw -e "$1"; }
ROW="$(mquery "SELECT d.docroot FROM domains d WHERE d.domain='$D';" 2>/dev/null || true)"
[[ -n "$ROW" ]] || { echo "domain not in panel"; exit 1; }
DOC="${ROW%%$'\n'*}"
[[ -d "$DOC" && ! -L "$DOC" ]] || { echo "REFUSED: docroot is missing or a symlink ($DOC)"; exit 1; }

DIRS="$(mquery "SELECT a.id, a.path, a.label FROM dir_auth a JOIN domains d ON d.id=a.domain_id WHERE d.domain='$D' ORDER BY a.id;")" \
  || { echo "REFUSED: cannot read dir_auth (migration 069 not applied?)"; exit 1; }

VH="/usr/local/lsws/conf/vhosts/$D"
F="$VH/vhost.conf"
[[ -f "$F" && ! -L "$F" ]] || { echo "no vhost.conf for $D"; exit 1; }
grep -q '^context / {' "$F" || { echo "REFUSED: no 'context / {' in $F"; exit 1; }

# Basic Auth puts the password on every request: over plain HTTP that is
# effectively plaintext. New protection is only rendered when the vhost has a
# usable TLS cert AND the managed HTTP->HTTPS redirect (ssl-issue.sh /
# vhost-headers.sh write it). An EXISTING block may still be updated (login
# add/remove) so the database and htpasswd never drift; removal is always
# allowed. With no certificate at all the panel tells the user to issue SSL.
HTTPS_OK=1
if [[ -n "$DIRS" ]]; then
  K="$(awk '/^vhssl[[:space:]]*\{/,/^\}/' "$F" | awk '$1=="keyFile"{print $2; exit}')"
  C="$(awk '/^vhssl[[:space:]]*\{/,/^\}/' "$F" | awk '$1=="certFile"{print $2; exit}')"
  if [[ -z "$K" || -z "$C" || ! -f "$K" || ! -f "$C" ]] || ! grep -q '# karnakpanel-force-https BEGIN' "$F"; then
    HTTPS_OK=0
    if grep -q '^# DIRAUTH-START' "$F"; then
      echo "WARN: $D has no usable HTTPS — updating the existing protection; issue SSL to stop password leakage" >&2
    else
      echo "REFUSED: directory passwords need HTTPS — issue a certificate for $D first"
      exit 1
    fi
  fi
fi

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
BLOCK="$TMP/block"; ROOT="$TMP/root"; : > "$BLOCK"; : > "$ROOT"
CHECK=()

# --- render one folder -----------------------------------------------------
render() {
  local id="$1" path="$2" label="$3" realm ht users n un hs target real
  local label_re='^[A-Za-z0-9 ._-]+$'
  realm="dp$id"
  ht="$TMP/htpasswd-$realm"
  [[ -n "$label" ]] || label="Protected area"
  [[ "$label" =~ $label_re ]] || { echo "REFUSED: bad label on folder $id"; exit 1; }
  if [[ "$path" != "/" ]]; then
    [[ "$path" =~ ^/[A-Za-z0-9._~/-]{1,189}$ && "$path" != *//* ]] || { echo "REFUSED: bad path on folder $id"; exit 1; }
    [[ ! "$path" =~ (^|/)\.\.?(/|$) ]] || { echo "REFUSED: dot segment in $path"; exit 1; }
    target="$DOC${path}"
    real="$(realpath -e -- "$target" 2>/dev/null || true)"
    [[ -n "$real" && -d "$real" ]] || { echo "REFUSED: $D$path is not a folder"; exit 1; }
    [[ "$real" == "$DOC" || "$real" == "$DOC/"* ]] || { echo "REFUSED: $D$path resolves outside the site root"; exit 1; }
  fi

  users="$(mquery "SELECT username, pass_hash FROM dir_auth_users WHERE auth_id=$id ORDER BY username;")" \
    || { echo "REFUSED: cannot read logins for folder $id"; exit 1; }
  n=0
  if [[ -n "$users" ]]; then
    : > "$ht"
    while IFS=$'\t' read -r un hs; do
      [[ -n "$un" && -n "$hs" ]] || continue
      [[ "$un" =~ ^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$ ]] || { echo "REFUSED: bad login name on folder $id"; exit 1; }
      [[ "$hs" =~ ^\$5\$rounds=5000\$[a-zA-Z0-9./]{1,16}\$[a-zA-Z0-9./]{43}$ ]] || { echo "REFUSED: bad password hash on folder $id"; exit 1; }
      printf '%s:%s\n' "$un" "$hs" >> "$ht"
      n=$((n+1))
    done <<< "$users"
  fi
  if (( n == 0 )); then
    rm -f "$ht"   # a folder with no logins would lock everyone out — do not render it
    echo "WARN: $D$path has no logins — skipped"
    return 0
  fi
  chmod 644 "$ht"; chown root:root "$ht" 2>/dev/null || true
  CHECK+=("$path")

  if [[ "$path" == "/" ]]; then
    {
      printf '  # DIRAUTH-ROOT-START (KarnakPanel directory passwords — dir-auth.sh manages)\n'
      printf '  realm                   %s\n' "$realm"
      printf '  authName                "%s"\n' "$label"
      printf '  # DIRAUTH-ROOT-END\n'
    } >> "$ROOT"
    # the realm definition itself is vhost level (nesting it is ignored)
    {
      printf 'realm %s {\n' "$realm"
      printf '  userDB {\n'
      printf '    cacheTimeout          60\n'
      printf '    maxCacheSize          200\n'
      printf '    location              $VH_ROOT/htpasswd-%s\n' "$realm"
      printf '  }\n'
      printf '}\n\n'
    } >> "$BLOCK"
    # ACME must stay reachable with the whole site locked
    {
      printf 'context /.well-known {\n'
      printf '  location                $DOC_ROOT/.well-known/\n'
      printf '  allowBrowse             1\n'
      printf '}\n\n'
    } >> "$BLOCK"
  else
    {
      printf 'realm %s {\n' "$realm"
      printf '  userDB {\n'
      printf '    cacheTimeout          60\n'
      printf '    maxCacheSize          200\n'
      printf '    location              $VH_ROOT/htpasswd-%s\n' "$realm"
      printf '  }\n'
      printf '}\n\n'
      printf 'context %s {\n' "$path"
      printf '  location                $DOC_ROOT%s/\n' "$path"
      printf '  allowBrowse             1\n'
      printf '  indexFiles              index.php, index.html\n'
      printf '  authName                "%s"\n' "$label"
      printf '  realm                   %s\n' "$realm"
      printf '}\n\n'
    } >> "$BLOCK"
  fi
}

# fresh htpasswd files: drop any this domain no longer owns (only after every
# row validated — a failure above must leave the live files untouched)
while IFS=$'\t' read -r id path label; do
  [[ -n "$id" ]] || continue
  [[ "$id" =~ ^[0-9]+$ ]] || { echo "REFUSED: bad row id"; exit 1; }
  render "$id" "$path" "$label"
done <<< "$DIRS"
rm -f "$VH"/htpasswd-dp*
if compgen -G "$TMP/htpasswd-dp*" >/dev/null; then
  mv -f "$TMP"/htpasswd-dp* "$VH"/
fi

cp -a "$F" "$F.pre-dirauth"
# strip the previous managed parts (block + root lines)
awk '
  /^# DIRAUTH-START/        {blk=1; next}
  /^# DIRAUTH-END/          {blk=0; next}
  /^  # DIRAUTH-ROOT-START/  {rot=1; next}
  /^  # DIRAUTH-ROOT-END/    {rot=0; next}
  !blk && !rot {print}
' "$F" > "$F.tmp" && cat "$F.tmp" > "$F" && rm -f "$F.tmp"

if [[ -s "$ROOT" ]]; then
  awk 'NR==FNR{b=b $0 "\n"; next} {print} /^context \/ \{/ && !done{printf "%s", b; done=1}' "$ROOT" "$F" > "$F.tmp" \
    && cat "$F.tmp" > "$F" && rm -f "$F.tmp"
  grep -q '^  # DIRAUTH-ROOT-START' "$F" || { cp -a "$F.pre-dirauth" "$F"; rm -f "$F.pre-dirauth"; echo "insert failed — previous config kept"; exit 1; }
fi
if [[ -s "$BLOCK" ]]; then
  {
    printf '\n# DIRAUTH-START (KarnakPanel directory passwords — dir-auth.sh manages)\n'
    cat "$BLOCK"
    printf '# DIRAUTH-END\n'
  } >> "$F"
fi
[[ "$(grep -c '^# DIRAUTH-START' "$F" || true)" == "$(grep -c '^# DIRAUTH-END' "$F" || true)" ]] \
  || { cp -a "$F.pre-dirauth" "$F"; rm -f "$F.pre-dirauth"; echo "marker mismatch — previous config kept"; exit 1; }

if [[ "$NORELOAD" == "0" ]]; then
  /usr/local/lsws/bin/lswsctrl reload >/dev/null 2>&1 || systemctl reload lsws >/dev/null 2>&1 || true
fi

# Verify the lock actually engages (only when OLS is running here and we
# reloaded). A protected URL that still answers without a login is a failure:
# put the previous config back rather than claim success.
if [[ "$NORELOAD" == "0" && "$VERIFY" == "1" && "$HTTPS_OK" == "1" && ${#CHECK[@]} -gt 0 ]] && pgrep -x lshttpd >/dev/null 2>&1; then
  sleep 2
  RESTORE=0
  for path in "${CHECK[@]}"; do
    code="$(curl -skL --max-redirs 3 --max-time 8 -o /dev/null -w '%{http_code}' "https://127.0.0.1${path}" -H "Host: $D" 2>/dev/null || echo 000)"
    if [[ "$code" != "401" ]]; then
      echo "REFUSED: $D$path did not ask for a password (HTTP ${code:-000})"
      RESTORE=1
      break
    fi
  done
  if [[ "$RESTORE" == "1" ]]; then
    cp -a "$F.pre-dirauth" "$F"
    /usr/local/lsws/bin/lswsctrl reload >/dev/null 2>&1 || true
    rm -f "$F.pre-dirauth"
    exit 1
  fi
fi
rm -f "$F.pre-dirauth"
echo "directory passwords applied for $D (${#CHECK[@]} protected folder(s))"
