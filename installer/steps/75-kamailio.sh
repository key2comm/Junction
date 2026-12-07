# Kamailio, the SIP edge for carrier traffic. Carriers (customers and vendors)
# only ever talk to Kamailio on the public carrier port; FreeSWITCH's carrier
# profile listens on loopback behind it (step 60) and sends everything through
# it. Kamailio hides FreeSWITCH (topos) and passes the caller's address on.
# SS_KAMAILIO=no turns it off: carriers then reach FreeSWITCH directly.
#
# Kamailio is only restarted when its configuration changes. Calls in progress
# survive a restart (their topology-hiding state is in PostgreSQL); calls being
# set up at that moment fail and are retried by the carrier.

# A media node sits behind the main server's Kamailio and has none of its own.
if media_node; then
	if systemctl cat kamailio.service >/dev/null 2>&1; then
		systemctl disable -q --now kamailio || true
	fi
	info "Media node: behind the main server's Kamailio ($SS_MAIN_SERVER)"
	return 0
fi

if [ "$SS_KAMAILIO" != yes ]; then
	if systemctl cat kamailio.service >/dev/null 2>&1; then
		systemctl disable -q --now kamailio || true
	fi
	info "Kamailio is off (SS_KAMAILIO=no): carriers reach FreeSWITCH directly"
	return 0
fi

render "$SS_ROOT/deploy/kamailio/kamailio.repo" /etc/yum.repos.d/kamailio-junction.repo 0644
pkg_install kamailio kamailio-postgresql kamailio-tls

# --- Database: topology-hiding state, in schema "kamailio" of the softswitch
# database. A backup server gets it (role, password, tables) by replication.
export SS_KAM_DB_PASSWORD="$(secret KAM_DB_PASSWORD)"
kam_psql() { runuser -u postgres -- psql -v ON_ERROR_STOP=1 -qAtX "$@"; }
if [ "$(kam_psql -c 'SELECT pg_is_in_recovery()')" != t ]; then
	if [ -z "$(kam_psql -c "SELECT 1 FROM pg_roles WHERE rolname = '$SS_KAM_DB_USER'")" ]; then
		kam_psql -c "CREATE ROLE \"$SS_KAM_DB_USER\" LOGIN"
	fi
	kam_psql <<-SQL
		SET password_encryption = 'scram-sha-256';
		ALTER ROLE "$SS_KAM_DB_USER" PASSWORD '$SS_KAM_DB_PASSWORD' CONNECTION LIMIT 50;
		GRANT CONNECT ON DATABASE "$SS_DB_NAME" TO "$SS_KAM_DB_USER";
	SQL
	kam_psql -d "$SS_DB_NAME" <<-SQL
		CREATE SCHEMA IF NOT EXISTS kamailio AUTHORIZATION "$SS_KAM_DB_USER";
		ALTER ROLE "$SS_KAM_DB_USER" IN DATABASE "$SS_DB_NAME" SET search_path = kamailio;
	SQL
	# Kamailio's own table definitions, created as its role (so it owns them).
	for table in version topos_d; do
		if [ -z "$(kam_psql -d "$SS_DB_NAME" -c "SELECT 1 FROM pg_tables WHERE schemaname = 'kamailio' AND tablename = '$table'")" ]; then
			case "$table" in version) sql=standard ;; topos_d) sql=topos ;; esac
			kam_psql -d "$SS_DB_NAME" -c "SET ROLE \"$SS_KAM_DB_USER\"" -c "SET search_path = kamailio" \
				-f "/usr/share/kamailio/postgres/$sql-create.sql" >/dev/null
		fi
	done
fi

# --- Certificate for the TLS socket. TLS is only used to call customer
# PBX/Devices over TLS (the firewall keeps the port closed to inbound
# connections), so a long-lived self-signed certificate is enough.
install -d -o root -g kamailio -m 0750 /etc/kamailio/tls
if [ ! -s /etc/kamailio/tls/edge.pem ]; then
	tmp="$(mktemp -d)"
	openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 \
		-subj "/CN=$SS_HOSTNAME" -keyout "$tmp/key.pem" -out "$tmp/cert.pem" >/dev/null 2>&1 \
		|| die "could not create Kamailio's TLS certificate"
	cat "$tmp/key.pem" "$tmp/cert.pem" > "$tmp/edge.pem"
	install -o root -g kamailio -m 0640 "$tmp/edge.pem" /etc/kamailio/tls/edge.pem
	rm -rf -- "$tmp"
fi

# --- Configuration: checked before it replaces the running one.
# A dialog whose end Kamailio never saw stops counting against the limits
# after the longest call allowed (plus 10 minutes).
export SS_EDGE_DIALOG_TIMEOUT="$(( ${SS_MAX_CALL_DURATION:-14400} + 600 ))"
files="kamailio.cfg tls.cfg dispatcher.list"
staged="$(mktemp -d)"
for f in $files; do
	render "$SS_ROOT/deploy/kamailio/$f" "$staged/$f" 0640
done
# Media nodes join dispatcher set 1, reached from this server's private address.
for node in $SS_MEDIA_NODES; do
	printf '1 sip:%s:%s 0 0 socket=udp:%s:%s;name=node-%s\n' \
		"$node" "$SS_FS_CARRIER_PORT" "$SS_PRIVATE_IP" "$SS_EDGE_PORT" "$node" >> "$staged/dispatcher.list"
done
if ! out="$(kamailio -c -f "$staged/kamailio.cfg" 2>&1)"; then
	rm -rf -- "$staged"
	printf '%s\n' "$out" | tail -20 >&2
	die "the Kamailio configuration doesn't pass its check (kamailio -c); the running one was kept"
fi
changed=0
nodes_changed=0
for f in $files; do
	if ! cmp -s "$staged/$f" "/etc/kamailio/$f"; then
		install -o root -g kamailio -m 0640 "$staged/$f" "/etc/kamailio/$f"
		# Only the node list: reloaded in place (a restart forgets the channel counts).
		if [ "$f" = dispatcher.list ]; then nodes_changed=1; else changed=1; fi
	fi
done
rm -rf -- "$staged"

# A backup server's Kamailio starts when it's promoted (softswitch-ha promote), like FreeSWITCH.
if ha_standby; then
	systemctl disable -q --now kamailio 2>/dev/null || true
	info "Kamailio installed; it starts when this backup is promoted"
	return 0
fi

systemctl enable -q kamailio
if [ "$changed" = 1 ] || ! systemctl is-active -q kamailio; then
	systemctl restart kamailio
elif [ "$nodes_changed" = 1 ]; then
	kamcmd dispatcher.reload >/dev/null || systemctl restart kamailio
	info "Kamailio: FreeSWITCH node list reloaded"
fi
for _ in $(seq 1 10); do
	systemctl is-active -q kamailio && break
	sleep 1
done
systemctl is-active -q kamailio || die "Kamailio did not start: see journalctl -u kamailio"
info "Kamailio: carriers on $SS_PUBLIC_IP:$SS_CARRIER_PORT, FreeSWITCH behind it on 127.0.0.1:$SS_FS_CARRIER_PORT"
[ -z "$SS_MEDIA_NODES" ] || info "Kamailio: media nodes $SS_MEDIA_NODES, reached from $SS_PRIVATE_IP:$SS_EDGE_PORT"
