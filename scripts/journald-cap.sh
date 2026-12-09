#!/usr/bin/env bash
# journald-cap.sh — bound the system journal so a noisy log cannot fill the
# disk. journald's default is 10% of the filesystem (capped at 4G); a single
# long boot with firewall/scanner noise reached ~740M on a 96G box. 1G is
# roughly six weeks at that rate.
# A drop-in is used, so the packaged journald.conf stays untouched. journald
# is restarted only when the content changes (and the ceiling is enforced at
# that point — a no-op when the journal is already under it).
# Run by host-converge (43), which also runs on fresh installs. IDEMPOTENT.
set -euo pipefail
DIR=/etc/systemd/journald.conf.d
F="$DIR/99-karnakpanel.conf"
WANT='# managed by journald-cap.sh — do not edit here (host-converge rewrites it)
[Journal]
SystemMaxUse=1G'
[[ "$(cat "$F" 2>/dev/null)" == "$WANT" ]] && exit 0

install -d -m 755 "$DIR"
TMP="$(mktemp "$DIR/.99-karnakpanel.XXXXXX")"
printf '%s\n' "$WANT" > "$TMP"
chown root:root "$TMP"; chmod 644 "$TMP"
mv -f "$TMP" "$F"

if ! systemctl restart systemd-journald; then
  echo "journald-cap: journald failed to restart — removing the drop-in"
  rm -f "$F"
  systemctl restart systemd-journald || true
  exit 1
fi
# Enforce the new ceiling now; journalctl prints nothing when already under it.
journalctl --vacuum-size=1G 2>&1 | sed 's/^/journald-cap: /' || true
echo "journald-cap: $F installed (SystemMaxUse=1G)"
