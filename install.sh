#!/usr/bin/env bash
# Softswitch installer.
#
#   sudo ./install.sh                 # run all steps
#   sudo ./install.sh --steps 20,30   # run selected steps only
#   sudo ./install.sh --yes           # non-interactive (skip firewall confirmation wait)
#
# Settings live in /etc/softswitch/softswitch.conf (created from
# softswitch.conf.example on first run). Re-running is safe: every step is
# idempotent, so edit the config and run again to apply changes.
set -Eeuo pipefail

SS_ROOT="$(cd "$(dirname "$(readlink -f "$0")")" && pwd)"
export SS_ROOT
# shellcheck source=installer/lib.sh
. "$SS_ROOT/installer/lib.sh"

SS_CONFIG=/etc/softswitch/softswitch.conf
SS_ONLY_STEPS=""
SS_ASSUME_YES=0

while [ $# -gt 0 ]; do
	case "$1" in
		--config) SS_CONFIG="$2"; shift 2 ;;
		--steps)  SS_ONLY_STEPS="$2"; shift 2 ;;
		--yes|-y) SS_ASSUME_YES=1; shift ;;
		-h|--help) sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		*) die "unknown option: $1" ;;
	esac
done
export SS_ASSUME_YES

[ "$(id -u)" -eq 0 ] || die "run as root: sudo $0"
detect_os

if [ ! -f "$SS_CONFIG" ]; then
	install -d -m 0750 "$(dirname "$SS_CONFIG")"
	install -m 0640 "$SS_ROOT/softswitch.conf.example" "$SS_CONFIG"
	log "Created $SS_CONFIG from defaults (edit it and re-run to change settings)"
fi
# The release key update.sh checks releases against: saved on the first
# install and never replaced by an update (a new key needs an admin to put it here).
if [ ! -s /etc/softswitch/release-signers ] && [ -s "$SS_ROOT/release-signers" ]; then
	install -m 0644 "$SS_ROOT/release-signers" /etc/softswitch/release-signers
fi
# shellcheck disable=SC1090
. "$SS_CONFIG"
# A media node: the main server's settings and shared secrets (it writes this
# file; copy it here from the main server). They take precedence.
SS_MEDIA_NODE_CONF=/etc/softswitch/media-node.conf
if [ -f "$SS_MEDIA_NODE_CONF" ]; then
	# shellcheck disable=SC1090
	. "$SS_MEDIA_NODE_CONF"
fi
resolve_defaults
show_settings

for step in "$SS_ROOT"/installer/steps/[0-9][0-9]-*.sh; do
	num="$(basename "$step" | cut -c1-2)"
	if [ -n "$SS_ONLY_STEPS" ] && [[ ",$SS_ONLY_STEPS," != *",$num,"* ]]; then
		continue
	fi
	log "Step $(basename "$step" .sh)"
	# Run the step in a subshell that stops at the first failing command and names
	# it, so a step never stops without saying why. (Not "( … ) || die": that
	# would switch off set -e inside the step.)
	set +e
	(
		set -e
		trap 'rc=$?; printf "\033[1;31mERROR:\033[0m %s failed (exit %s) at %s line %s\n" "$BASH_COMMAND" "$rc" "${BASH_SOURCE[0]#"$SS_ROOT"/}" "$LINENO" >&2; trap - ERR' ERR
		. "$step"
	)
	rc=$?
	set -e
	[ "$rc" -eq 0 ] || die "Step $(basename "$step" .sh) did not finish. Fix the error above, then run: sudo $0"
done

log "Done."

# Which code is installed, so update.sh knows whether a downloaded update was
# applied (only after a full run of a git checkout).
if [ -z "$SS_ONLY_STEPS" ] && [ -d "$SS_ROOT/.git" ]; then
	git -c safe.directory="$SS_ROOT" -C "$SS_ROOT" rev-parse HEAD > /etc/softswitch/installed-commit 2>/dev/null \
		|| rm -f /etc/softswitch/installed-commit
fi

# The admin login, on screen at the very end so it isn't lost in the scrollback.
# It's the initial password: once it's been changed in the UI, this one no longer works.
admin_pw="$(sed -n 's/^ADMIN_INITIAL_PASSWORD=//p' /etc/softswitch/secrets 2>/dev/null | awk 'NR==1')"
if [ -n "${SS_UPDATED_FROM:-}" ]; then
	# From update.sh: the server is already set up, so no login details.
	now="$(cat "$SS_ROOT/web/VERSION" 2>/dev/null)"
	if [ "$now" = "$SS_UPDATED_FROM" ]; then msg="Junction $now is updated to the latest code."
	else msg="Junction is updated to $now (was $SS_UPDATED_FROM)."; fi
	printf '\n\033[1;32m%s\033[0m\n' "$msg"
	info "Admin UI:  https://$SS_HOSTNAME"
	printf '\n'
elif [ "$SS_HA_ROLE" = standby ]; then
	printf '\n\033[1;32m%s\033[0m\n' "Junction $(cat "$SS_ROOT/web/VERSION" 2>/dev/null) is installed as the backup of $SS_HA_PEER."
	info "Admin UI:  https://$SS_PUBLIC_IP (sign in with your main server's admin login)"
	info "Status:    sudo softswitch-ha status"
	printf '\n'
elif [ -n "$admin_pw" ]; then
	printf '\n\033[1;32m%s\033[0m\n' "Junction $(cat "$SS_ROOT/web/VERSION" 2>/dev/null) is installed."
	info "Admin UI:  https://$SS_HOSTNAME"
	info "Login:     ${SS_ADMIN_EMAIL:-admin@$SS_HOSTNAME}"
	info "Password:  $admin_pw"
	info "(The initial password. Change it after you sign in: My account → Security.)"
	printf '\n'
fi

# High availability: what the backup server needs.
if [ "$SS_HA_ROLE" = primary ]; then
	info "High availability: this is the main server. To set up the backup ($SS_HA_PEER),"
	info "install Junction there with these in /etc/softswitch/softswitch.conf:"
	info "    SS_HA_ROLE=\"standby\""
	info "    SS_HA_PEER=\"<this server's IP, as the backup reaches it>\""
	info "    SS_HA_PASSWORD=\"$(sed -n 's/^REPL_PASSWORD=//p' /etc/softswitch/secrets | awk 'NR==1')\""
	info "    SS_HOSTNAME=\"$SS_HOSTNAME\""
	printf '\n'
fi
