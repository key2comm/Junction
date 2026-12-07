# FreeSWITCH configuration: replaces the stock sample config with the
# Softswitch tree from deploy/freeswitch/conf (templates rendered with this
# server's settings and secrets) and installs the routing scripts.
#
# FreeSWITCH is only restarted when the rendered configuration changes, so
# re-running the installer on a live switch doesn't drop calls.

conf="$SS_FS_CONF"
src="$SS_ROOT/deploy/freeswitch/conf"
fs_cli="$SS_FS_PREFIX/bin/fs_cli"
scripts="$SS_FS_PREFIX/share/freeswitch/scripts/softswitch"

# Kamailio turned off (SS_KAMAILIO=no): it must let go of the carrier port
# before FreeSWITCH's carrier profile takes it back.
if [ "$SS_KAMAILIO" = no ]; then
	systemctl disable -q --now kamailio 2>/dev/null || true
fi

# A media node shares these with the main server (media-node.conf).
if media_node; then
	for name in FS_DB_PASSWORD ESL_PASSWORD INTERNAL_PASSWORD; do
		shared="SS_SHARED_$name"
		[ -n "${!shared:-}" ] || die "$name is missing from $SS_MEDIA_NODE_CONF: copy the file again from the main server"
	done
fi
export SS_FS_DB_PASSWORD="$(secret FS_DB_PASSWORD)"
export SS_ESL_PASSWORD="$(secret ESL_PASSWORD)"
export SS_INTERNAL_PASSWORD="$(secret INTERNAL_PASSWORD)"

# Keep the stock sample config once, for reference.
if [ -d "$conf" ] && [ ! -f "$conf/.softswitch" ]; then
	stock="$SS_FS_PREFIX/etc/freeswitch.stock"
	if [ -e "$stock" ]; then
		die "$conf is not a Softswitch config and $stock already exists; move one of them aside"
	fi
	mv "$conf" "$stock"
	info "Stock FreeSWITCH config moved to $stock"
fi

# (Tolerates missing directories: on first install the config doesn't exist yet.)
checksum() {
	{ find "$conf" "$scripts" -type f ! -path "$conf/sip_profiles/carrier/*" ! -path "$conf/directory/pbx/*" ! -path "$conf/acl/*" ! -path "$conf/tls/*" ! -path "$conf/stir_shaken/*" -print0 2>/dev/null || true; } \
		| sort -z | xargs -0 -r sha256sum | sha256sum
}
before="$(checksum)"

# Render every file in the repo tree; remove files the repo no longer has
# (except generated gateway and PBX user files, and certificates).
install -d -m 0750 "$conf"
listing="$(mktemp)"
( cd "$src" && find . -type f | sed 's|^\./||' | sort ) > "$listing"
while read -r rel; do
	render "$src/$rel" "$conf/$rel" 0640
done < "$listing"
( cd "$conf" && find . -type f ! -path './sip_profiles/carrier/*' ! -path './directory/pbx/*' ! -path './acl/*' ! -path './tls/*' ! -path './stir_shaken/*' ! -name .softswitch | sed 's|^\./||' | sort ) \
	| comm -23 - "$listing" | while read -r stale; do rm -f -- "$conf/$stale"; done
rm -f -- "$listing"
touch "$conf/.softswitch"

install -d -m 0750 "$scripts"
install -m 0640 "$SS_ROOT/deploy/freeswitch/scripts/softswitch/"*.lua "$scripts/"

chown -R root:freeswitch "$conf" "$scripts"
find "$conf" "$scripts" -type d -exec chmod 0750 {} +
# Gateway files, PBX users, IVR greetings and STIR/SHAKEN keys are written by the app's queue
# worker (a member of the freeswitch group).
install -d -o freeswitch -g freeswitch -m 2770 "$conf/sip_profiles/carrier" "$conf/sip_profiles/carrier/pbx-port" "$conf/directory/pbx" "$conf/acl" "$conf/stir_shaken" "$SS_FS_GREETINGS"
install -d -o freeswitch -g freeswitch -m 0750 "$SS_FS_LOG/xml_cdr"

# Certificates (tls/ is FreeSWITCH's certs_dir). FreeSWITCH writes its WebRTC
# DTLS certificate here itself. wss.pem serves the WSS port for WebRTC phones,
# reached only by nginx on loopback, so a long-lived self-signed one is fine.
install -d -o freeswitch -g freeswitch -m 0750 "$conf/tls"
if [ ! -s "$conf/tls/wss.pem" ]; then
	wss_key="$(mktemp)"; wss_crt="$(mktemp)"
	openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=softswitch-wss" \
		-keyout "$wss_key" -out "$wss_crt" >/dev/null 2>&1 || die "could not create the WSS certificate"
	cat "$wss_key" "$wss_crt" > "$conf/tls/wss.pem"
	rm -f -- "$wss_key" "$wss_crt"
	info "Created the loopback WSS certificate $conf/tls/wss.pem"
fi
# agent.pem: the carrier profile's TLS identity when it calls customer PBX/Devices
# over TLS. PBXes don't usually check a client certificate, so self-signed is fine.
if [ ! -s "$conf/tls/agent.pem" ]; then
	agent_key="$(mktemp)"; agent_crt="$(mktemp)"
	openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=$SS_HOSTNAME" \
		-keyout "$agent_key" -out "$agent_crt" >/dev/null 2>&1 || die "could not create the SIP TLS certificate"
	cat "$agent_key" "$agent_crt" > "$conf/tls/agent.pem"
	rm -f -- "$agent_key" "$agent_crt"
	info "Created the SIP TLS certificate $conf/tls/agent.pem"
fi
chown -R freeswitch:freeswitch "$conf/tls"
chmod 0600 "$conf/tls/wss.pem" "$conf/tls/agent.pem"

# fs_cli on this host picks up the ESL password automatically (root only).
install -m 0600 /dev/null /etc/fs_cli.conf
printf '[default]\nhost => 127.0.0.1\nport => 8021\npassword => %s\n' "$SS_ESL_PASSWORD" > /etc/fs_cli.conf

after="$(checksum)"

# A backup server doesn't take calls (its database is read-only); FreeSWITCH
# is started when it's made the main server (softswitch-ha promote).
if ha_standby; then
	systemctl disable -q --now freeswitch 2>/dev/null || true
	info "Backup server: FreeSWITCH is configured but stays stopped until this server is made the main one"
	. "$SS_ROOT/installer/steps/30-fail2ban.sh"
	return 0
fi

# A rebuilt FreeSWITCH (step 50) also needs a restart to run the new build.
build_ref="$(cat "$SS_BUILD_DIR/freeswitch/.softswitch-built" 2>/dev/null || true)"
started_ref="$(cat "$SS_BUILD_DIR/freeswitch/.softswitch-started" 2>/dev/null || true)"
if [ "$before" != "$after" ] || [ "$build_ref" != "$started_ref" ] || ! systemctl is-active -q freeswitch; then
	info "FreeSWITCH configuration or build changed; restarting"
	systemctl restart freeswitch
	[ -z "$build_ref" ] || echo "$build_ref" > "$SS_BUILD_DIR/freeswitch/.softswitch-started"
else
	info "FreeSWITCH configuration unchanged"
fi

# On failure, show FreeSWITCH's own complaints, not just "check the log".
fs_failed() {
	warn "$1"
	if [ -f "$SS_FS_LOG/freeswitch.log" ]; then
		info "Last errors in $SS_FS_LOG/freeswitch.log:"
		grep -E '\[(ERR|CRIT|ALERT)\]' "$SS_FS_LOG/freeswitch.log" | tail -15 | sed 's/^/    /' >&2 || true
	fi
	journalctl -u freeswitch -n 10 --no-pager 2>/dev/null | sed 's/^/    /' >&2 || true
	die "$1. Fix the cause above, then run: sudo ./install.sh"
}

# The first start on a new server is slow (FreeSWITCH creates its DTLS certificate
# and internal databases), so wait up to 3 minutes before giving up.
info "Waiting for FreeSWITCH to start"
for _ in $(seq 1 90); do
	"$fs_cli" -x status >/dev/null 2>&1 && break
	sleep 2
done
"$fs_cli" -x status >/dev/null 2>&1 || fs_failed "FreeSWITCH did not start"

# Profiles start a moment after the core answers; give them time.
for profile in carrier internal selftest; do
	running=0
	for _ in $(seq 1 60); do
		if "$fs_cli" -x "sofia status" | awk -v p="$profile" '$1 == p && $2 == "profile" && /RUNNING/ { f = 1 } END { exit !f }'; then
			running=1; break
		fi
		sleep 1
	done
	[ "$running" = 1 ] || fs_failed "SIP profile '$profile' is not running (it may not be able to use $SS_PUBLIC_IP)"
done
info "FreeSWITCH running: $("$fs_cli" -x version | awk 'NR==1')"
info "SIP profiles: carrier on $SS_FS_CARRIER_IP:$SS_FS_CARRIER_SIP_PORT, internal (PBX, and carriers too) on $SS_PUBLIC_IP:$SS_PBX_PORT"

# Now that FreeSWITCH logs exist, turn on its fail2ban jail.
. "$SS_ROOT/installer/steps/30-fail2ban.sh"
