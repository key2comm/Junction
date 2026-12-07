# Shared helpers for install.sh and its steps. Sourced, not executed.
# NOTE: runs with pipefail. Never pipe into a reader that exits early
# (head, grep -q, awk exit): the writer gets SIGPIPE and the installer dies.

log()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
info() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33mWARN:\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }

# Sets SS_OS_ID, SS_EL (major version). Supported: Rocky, Alma, RHEL, CentOS Stream 9/10.
detect_os() {
	[ -r /etc/os-release ] || die "cannot read /etc/os-release"
	. /etc/os-release
	SS_OS_ID="$ID"
	SS_EL="${VERSION_ID%%.*}"
	case "$ID" in
		rocky|almalinux|rhel|centos) ;;
		*) die "unsupported OS '$ID' (supported: Rocky, Alma, RHEL, CentOS Stream 9/10)" ;;
	esac
	case "$SS_EL" in
		9|10) ;;
		*) die "unsupported EL version $VERSION_ID (need 9 or 10)" ;;
	esac
	export SS_OS_ID SS_EL
}

# Fill in empty settings with auto-detected values.
resolve_defaults() {
	: "${SS_HOSTNAME:=}" "${SS_PUBLIC_IP:=}" "${SS_SSH_PORT:=}"
	[ -n "$SS_HOSTNAME" ]  || SS_HOSTNAME="$(hostname -f 2>/dev/null || hostname)"
	[ -n "$SS_PUBLIC_IP" ] || SS_PUBLIC_IP="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '!f{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); f=1}}')"
	[ -n "$SS_SSH_PORT" ]  || SS_SSH_PORT="$(sshd -T 2>/dev/null | awk '$1=="port" && !f{print $2; f=1}')"
	[ -n "$SS_SSH_PORT" ]  || SS_SSH_PORT=22
	: "${SS_PBX_PORT:=5060}" "${SS_PBX_TLS_PORT:=5061}" "${SS_CARRIER_PORT:=5080}" "${SS_SELFTEST_PORT:=5090}"
	: "${SS_PBX_WSS_PORT:=7443}" "${SS_CARRIER_TLS_PORT:=5081}"
	: "${SS_RTP_START:=16384}" "${SS_RTP_END:=32768}"
	: "${SS_CARRIER_IPS:=}" "${SS_HARDEN_SSH:=auto}"
	: "${SS_FREESWITCH_REF:=v1.11.3}" "${SS_SOFIA_SIP_REF:=v1.13.19}" "${SS_SPANDSP_REF:=v3.1.1}"
	# STIR/SHAKEN (Settings → STIR/SHAKEN): libstirshaken and its libraries. SS_STIR_SHAKEN=no skips them.
	: "${SS_STIR_SHAKEN:=yes}" "${SS_LIBKS_REF:=v2.0.11}" "${SS_LIBJWT_REF:=v1.18.4}"
	: "${SS_STIRSHAKEN_REF:=cb6ede40b3ce12ab76e370186a14dc141839ef07}"
	# Kamailio, the SIP edge for carrier traffic (step 75). SS_KAMAILIO=no lets carriers reach FreeSWITCH directly.
	: "${SS_KAMAILIO:=yes}" "${SS_KAMAILIO_SERIES:=6.1}" "${SS_FS_CARRIER_PORT:=5070}" "${SS_EDGE_PORT:=5082}"
	: "${SS_KAM_DB_USER:=softswitch_kamailio}"
	case "$SS_KAMAILIO" in
		yes)
			# FreeSWITCH's carrier profile moves to loopback; everything it sends goes out through Kamailio.
			SS_FS_CARRIER_IP=127.0.0.1
			SS_FS_CARRIER_SIP_PORT="$SS_FS_CARRIER_PORT"
			SS_FS_EDGE_IP=127.0.0.1
			SS_FS_EDGE_PROXY_PARAM="<param name=\"outbound-proxy\" value=\"sip:127.0.0.1:$SS_EDGE_PORT\"/>" ;;
		no)
			SS_FS_CARRIER_IP="$SS_PUBLIC_IP"
			SS_FS_CARRIER_SIP_PORT="$SS_CARRIER_PORT"
			SS_FS_EDGE_IP=""
			SS_FS_EDGE_PROXY_PARAM="<!-- Kamailio is off (SS_KAMAILIO=no): carriers reach this profile directly. -->" ;;
		*) die "SS_KAMAILIO must be yes or no (got '$SS_KAMAILIO')" ;;
	esac
	: "${SS_WEB_ROOT:=/var/www/html}" "${SS_APP_USER:=softswitch}"
	: "${SS_DB_NAME:=softswitch}" "${SS_DB_USER:=softswitch}"
	: "${SS_ADMIN_EMAIL:=admin@$SS_HOSTNAME}"
	: "${SS_FS_DB_USER:=softswitch_fs}" "${SS_INTERNAL_USER:=freeswitch}"
	: "${SS_MAX_CALL_DURATION:=14400}" "${SS_PROGRESS_TIMEOUT:=10}" "${SS_ANSWER_TIMEOUT:=60}"
	: "${SS_MAX_SESSIONS:=1000}" "${SS_MAX_SESSIONS_PER_SECOND:=100}"
	: "${SS_BUILD_DIR:=/usr/local/src/softswitch}"
	: "${SS_FS_PREFIX:=/usr/local/freeswitch}"
	# FreeSWITCH uses an FHS layout under its prefix.
	SS_FS_CONF="$SS_FS_PREFIX/etc/freeswitch"
	SS_FS_LOG="$SS_FS_PREFIX/var/log/freeswitch"
	SS_FS_RUN="$SS_FS_PREFIX/var/run/freeswitch"
	SS_FS_GREETINGS="$SS_FS_PREFIX/var/lib/freeswitch/greetings" # PBX IVR greetings (PbxSync)
	# High availability (softswitch-ha): main server ("primary") and backup ("standby").
	: "${SS_HA_ROLE:=}" "${SS_HA_PEER:=}" "${SS_HA_PASSWORD:=}"
	case "$SS_HA_ROLE" in
		"") SS_HA_FW_RULE="# (no backup server)" ;;
		primary|standby)
			[[ "$SS_HA_PEER" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "SS_HA_PEER must be the other server's IPv4 address (got '$SS_HA_PEER')"
			# The other server's database replication (and nothing else from it).
			SS_HA_FW_RULE="ip saddr $SS_HA_PEER tcp dport 5432 accept" ;;
		*) die "SS_HA_ROLE must be empty, primary or standby (got '$SS_HA_ROLE')" ;;
	esac
	ha_standby() { [ "$SS_HA_ROLE" = standby ]; }

	# Media nodes: more FreeSWITCH servers behind this server's Kamailio. On the
	# main server SS_MEDIA_NODES lists them; on a media node SS_MAIN_SERVER (from
	# /etc/softswitch/media-node.conf, which the main server writes) names the main one.
	: "${SS_MEDIA_NODES:=}" "${SS_MAIN_SERVER:=}" "${SS_PRIVATE_IP:=}"
	local ip_re='^[0-9]{1,3}(\.[0-9]{1,3}){3}$' n
	for n in $SS_MEDIA_NODES; do
		[[ "$n" =~ $ip_re ]] || die "SS_MEDIA_NODES must list IPv4 addresses (got '$n')"
	done
	# The address the main server and its media nodes reach each other on.
	private_ip_towards() { ip -4 route get "$1" 2>/dev/null | awk '!f{for(i=1;i<=NF;i++) if($i=="src"){print $(i+1); f=1}}'; }
	SS_EDGE_PUBLIC_IP="${SS_EDGE_PUBLIC_IP:-$SS_PUBLIC_IP}"
	SS_FS_DB_CONN="hostaddr=127.0.0.1"
	SS_FS_APP_HOST=127.0.0.1
	SS_FS_ESL_IP=127.0.0.1
	SS_FS_ESL_ALLOW="<!-- (this server's own FreeSWITCH: loopback only) -->"
	SS_FS_MEDIA_NODE=false
	SS_NODES_FW_RULE="# (no media nodes)"
	SS_EDGE_NODES_DEFINE="# (no media nodes)"
	SS_NGINX_NODES_LISTEN="# (no media nodes)"
	SS_NGINX_NODES_ALLOW="# (no media nodes)"
	if [ -n "$SS_MAIN_SERVER" ]; then
		[[ "$SS_MAIN_SERVER" =~ $ip_re ]] || die "SS_MAIN_SERVER must be the main server's IPv4 address (got '$SS_MAIN_SERVER')"
		[ -z "$SS_MEDIA_NODES" ] || die "a media node can't have media nodes of its own (SS_MEDIA_NODES)"
		[ -z "$SS_HA_ROLE" ] || die "a media node can't also be a high-availability server (SS_HA_ROLE)"
		[ "$SS_KAMAILIO" = yes ] || die "a media node works behind the main server's Kamailio (SS_KAMAILIO=yes)"
		[ -n "$SS_PRIVATE_IP" ] || SS_PRIVATE_IP="$(private_ip_towards "$SS_MAIN_SERVER")"
		[[ "$SS_PRIVATE_IP" =~ $ip_re ]] || die "could not tell which address reaches $SS_MAIN_SERVER; set SS_PRIVATE_IP"
		# Calls come from the main server's Kamailio to the carrier profile on the
		# private address, and everything the node sends goes out through it.
		SS_FS_CARRIER_IP="$SS_PRIVATE_IP"
		SS_FS_EDGE_IP="$SS_MAIN_SERVER"
		SS_FS_EDGE_PROXY_PARAM="<param name=\"outbound-proxy\" value=\"sip:$SS_MAIN_SERVER:$SS_EDGE_PORT\"/>"
		# The main server's database (over TLS) and call record endpoint.
		SS_FS_DB_CONN="hostaddr=$SS_MAIN_SERVER sslmode=require"
		SS_FS_APP_HOST="$SS_MAIN_SERVER"
		# The main server's scheduler reads calls and health over the event socket.
		SS_FS_ESL_IP=0.0.0.0
		SS_FS_ESL_ALLOW="<node type=\"allow\" cidr=\"$SS_MAIN_SERVER/32\"/>"
		SS_FS_MEDIA_NODE=true
	elif [ -n "$SS_MEDIA_NODES" ]; then
		[ "$SS_KAMAILIO" = yes ] || die "media nodes work behind Kamailio: set SS_KAMAILIO=yes (or empty SS_MEDIA_NODES)"
		set -- $SS_MEDIA_NODES
		[ -n "$SS_PRIVATE_IP" ] || SS_PRIVATE_IP="$(private_ip_towards "$1")"
		[[ "$SS_PRIVATE_IP" =~ $ip_re ]] || die "could not tell which address reaches $1; set SS_PRIVATE_IP"
		local list; list="$(printf '%s, ' $SS_MEDIA_NODES)"; list="{ ${list%, } }"
		# The media nodes reach the database, the call record endpoint and Kamailio's core side.
		SS_NODES_FW_RULE="ip saddr $list tcp dport { 5432, 8008, $SS_EDGE_PORT } accept; ip saddr $list udp dport $SS_EDGE_PORT accept"
		SS_EDGE_NODES_DEFINE="#!define WITH_MEDIA_NODES"
		SS_NGINX_NODES_LISTEN="listen $SS_PRIVATE_IP:8008;"
		SS_NGINX_NODES_ALLOW="allow 127.0.0.1; $(printf 'allow %s; ' $SS_MEDIA_NODES)deny all;"
	fi
	media_node() { [ -n "$SS_MAIN_SERVER" ]; }
	for v in $(compgen -v SS_); do export "${v?}"; done
}

show_settings() {
	info "OS:          $SS_OS_ID $SS_EL"
	info "Hostname:    $SS_HOSTNAME"
	info "Public IP:   $SS_PUBLIC_IP"
	info "SSH port:    $SS_SSH_PORT"
	info "SIP ports:   PBX $SS_PBX_PORT/$SS_PBX_TLS_PORT, carriers $SS_CARRIER_PORT (or $SS_PBX_PORT)"
	if [ "$SS_KAMAILIO" = yes ]; then
		info "SIP edge:    Kamailio on $SS_CARRIER_PORT, FreeSWITCH carrier profile behind it on 127.0.0.1:$SS_FS_CARRIER_PORT"
	else
		info "SIP edge:    none (SS_KAMAILIO=no): carriers reach FreeSWITCH directly"
	fi
	info "RTP range:   $SS_RTP_START-$SS_RTP_END"
	info "Carrier IPs: ${SS_CARRIER_IPS:-(none yet)}"
	if [ -n "$SS_MAIN_SERVER" ]; then
		info "Media node:  FreeSWITCH only, behind the main server $SS_MAIN_SERVER (this server: $SS_PRIVATE_IP)"
	elif [ -n "$SS_MEDIA_NODES" ]; then
		info "Media nodes: $SS_MEDIA_NODES (reaching this server at $SS_PRIVATE_IP)"
	fi
	case "$SS_HA_ROLE" in
		primary) info "HA:          main server; backup at $SS_HA_PEER" ;;
		standby) info "HA:          backup of the main server at $SS_HA_PEER" ;;
	esac
}

# render SRC DST [MODE] - copy a template, replacing @SS_VAR@ with its value.
render() {
	local src="$1" dst="$2" mode="${3:-0644}" tmp v val
	tmp="$(mktemp)"
	cp "$src" "$tmp"
	for v in $(compgen -v SS_); do
		val="${!v}"
		val="${val//\\/\\\\}"; val="${val//|/\\|}"; val="${val//&/\\&}"
		sed -i "s|@${v}@|${val}|g" "$tmp"
	done
	if grep -qE '@SS_[A-Z0-9_]+@' "$tmp"; then
		rm -f "$tmp"
		die "template $src has unknown variables: $(grep -oE '@SS_[A-Z0-9_]+@' "$src" | sort -u | tr '\n' ' ')"
	fi
	install -D -m "$mode" "$tmp" "$dst"
	rm -f "$tmp"
}

# secret NAME - print a persistent random secret, creating it on first use.
# Stored in /etc/softswitch/secrets (root only). Never in the repo.
secret() {
	local name="$1" f=/etc/softswitch/secrets val shared="SS_SHARED_$1"
	# A media node uses the main server's (from media-node.conf): never one of its own.
	if [ -n "${SS_MAIN_SERVER:-}" ]; then
		[ -n "${!shared:-}" ] || die "$name is missing from /etc/softswitch/media-node.conf (copy the file again from the main server)"
		printf '%s' "${!shared}"
		return
	fi
	install -d -m 0750 /etc/softswitch
	[ -f "$f" ] || install -m 0600 /dev/null "$f"
	val="$(sed -n "s/^${name}=//p" "$f" | awk 'NR==1')"
	if [ -z "$val" ]; then
		val="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
		printf '%s=%s\n' "$name" "$val" >> "$f"
	fi
	printf '%s' "$val"
}

# --nobest: when the mirrors are briefly out of step (e.g. baseos has a newer
# libcurl than appstream's libcurl-devel), keep what is installed instead of failing.
pkg_install() { dnf -y -q --nobest install "$@"; }
