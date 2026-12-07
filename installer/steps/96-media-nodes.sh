# Media nodes (main server, SS_MEDIA_NODES set): writes the file a media node
# needs to join this server, /etc/softswitch/media-node.conf: this server's
# addresses, the call settings both must share, and the secrets FreeSWITCH
# uses here (database role, event socket, call record endpoint).
#
# To add a media node: copy that file to the new server at the same path
# (root only, mode 0600), then run ./install.sh there. It installs FreeSWITCH
# only, pointed at this server. Then add the node's address to SS_MEDIA_NODES
# here and run ./install.sh again.

join=/etc/softswitch/media-node.conf
if media_node || [ -z "$SS_MEDIA_NODES" ]; then
	media_node || rm -f "$join"
	return 0
fi
if ha_standby; then
	return 0
fi

tmp="$(mktemp)"
{
	echo "# Junction media node: settings and secrets from the main server $SS_HOSTNAME."
	echo "# Written by its installer (step 96). Copy it to a media node as $join"
	echo "# (root only, mode 0600) and run ./install.sh there. Keep it secret."
	for v in SS_MAIN_SERVER SS_EDGE_PUBLIC_IP SS_EDGE_PORT SS_FS_CARRIER_PORT SS_CARRIER_TLS_PORT \
		SS_DB_NAME SS_FS_DB_USER SS_INTERNAL_USER \
		SS_MAX_CALL_DURATION SS_PROGRESS_TIMEOUT SS_ANSWER_TIMEOUT \
		SS_FREESWITCH_REF SS_SOFIA_SIP_REF SS_SPANDSP_REF SS_STIR_SHAKEN \
		SS_SHARED_FS_DB_PASSWORD SS_SHARED_ESL_PASSWORD SS_SHARED_INTERNAL_PASSWORD; do
		case "$v" in
			SS_MAIN_SERVER) val="$SS_PRIVATE_IP" ;;
			SS_EDGE_PUBLIC_IP) val="$SS_PUBLIC_IP" ;;
			SS_SHARED_*) val="$(secret "${v#SS_SHARED_}")" ;;
			*) val="${!v}" ;;
		esac
		printf '%s=%q\n' "$v" "$val"
	done
} > "$tmp"
install -m 0600 "$tmp" "$join"
rm -f "$tmp"

info "Media nodes: $SS_MEDIA_NODES"
info "To install a media node: copy $join to it (same path, mode 0600), then run ./install.sh there."
