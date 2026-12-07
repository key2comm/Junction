# Build FreeSWITCH and its SignalWire-maintained deps (sofia-sip, spandsp)
# from public source. No SignalWire token is needed.

pkg_install gcc gcc-c++ make autoconf automake libtool pkgconf-pkg-config \
	diffutils patch which file \
	libtiff-devel libjpeg-turbo-devel sqlite-devel libcurl-devel pcre2-devel \
	speex-devel speexdsp-devel ldns-devel libedit-devel openssl-devel \
	lua-devel libsndfile-devel opus-devel libuuid-devel 'pkgconfig(zlib)' libpq-devel \
	cmake jansson-devel libatomic

export PKG_CONFIG_PATH="/usr/local/lib/pkgconfig:/usr/local/lib64/pkgconfig${PKG_CONFIG_PATH:+:$PKG_CONFIG_PATH}"
printf '/usr/local/lib\n/usr/local/lib64\n' > /etc/ld.so.conf.d/softswitch.conf
ldconfig

jobs="$(nproc)"

# Small servers need swap to compile FreeSWITCH.
mem_mb="$(awk '/MemTotal/{print int($2/1024)}' /proc/meminfo)"
if [ "$mem_mb" -lt 3500 ] && [ -z "$(swapon --noheadings)" ]; then
	info "Low memory (${mem_mb} MB): adding 2 GB swap at /swapfile"
	fallocate -l 2G /swapfile 2>/dev/null || dd if=/dev/zero of=/swapfile bs=1M count=2048 status=none
	chmod 600 /swapfile
	mkswap -q /swapfile
	swapon /swapfile
	grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap defaults 0 0' >> /etc/fstab
fi

install -d "$SS_BUILD_DIR"

# fetch REPO REF DIR - shallow clone/checkout a tag (or a full commit id).
fetch() {
	local repo="$1" ref="$2" dir="$SS_BUILD_DIR/$3"
	if [[ "$ref" =~ ^[0-9a-f]{40}$ ]]; then
		[ -d "$dir/.git" ] || git init -q "$dir"
		git -C "$dir" fetch -q --depth 1 "https://github.com/$repo.git" "$ref"
		git -C "$dir" checkout -q -f FETCH_HEAD
	elif [ -d "$dir/.git" ]; then
		git -C "$dir" fetch -q --depth 1 origin tag "$ref"
		git -C "$dir" checkout -q -f "$ref"
	else
		git clone -q --depth 1 --branch "$ref" "https://github.com/$repo.git" "$dir"
	fi
}

# built DIR REF - true if DIR was already built and installed at REF.
built() { [ "$(cat "$SS_BUILD_DIR/$1/.softswitch-built" 2>/dev/null)" = "$2" ]; }
mark_built() { echo "$2" > "$SS_BUILD_DIR/$1/.softswitch-built"; }

# build_lib NAME REPO REF - autotools or CMake build into /usr/local.
# Optional: cflags=... (extra compiler flags), optional=1 (return 1 instead of dying).
build_lib() {
	local name="$1" repo="$2" ref="$3"
	if built "$name" "$ref"; then info "$name $ref already installed"; return; fi
	info "Building $name $ref"
	fetch "$repo" "$ref" "$name"
	(
		cd "$SS_BUILD_DIR/$name"
		if [ -f CMakeLists.txt ] && [ ! -f configure.ac ]; then
			cmake . -DCMAKE_INSTALL_PREFIX=/usr/local -DCMAKE_BUILD_TYPE=Release -DCMAKE_C_FLAGS="${cflags:-}"
		else
			if [ -x ./bootstrap.sh ]; then ./bootstrap.sh; elif [ -x ./autogen.sh ]; then ./autogen.sh; else autoreconf -fi; fi
			CFLAGS="${CFLAGS:--O2 -g} ${cflags:-}" ./configure --prefix=/usr/local --disable-static
		fi
		make -j"$jobs"
		make install
	) > "$SS_BUILD_DIR/$name.log" 2>&1 || { [ -n "${optional:-}" ] && return 1; die "$name build failed; see $SS_BUILD_DIR/$name.log"; }
	ldconfig
	mark_built "$name" "$ref"
}

build_lib spandsp   freeswitch/spandsp   "$SS_SPANDSP_REF"
build_lib sofia-sip freeswitch/sofia-sip "$SS_SOFIA_SIP_REF"

# STIR/SHAKEN is optional: if its libraries don't build, FreeSWITCH is built
# without it (mod_sofia then can't sign or verify calls) and the admin UI says so.
stir="none"
if [ "$SS_STIR_SHAKEN" = yes ]; then
	# libks relies on <openssl/ssl.h> including <openssl/err.h>, which OpenSSL 3.5 (EL10) no longer does;
	# libstirshaken builds with -Werror, uses functions OpenSSL 3 deprecated, and calls
	# ENGINE_cleanup(), a no-op that EL10's OpenSSL (built without engines) no longer has.
	install -d "$SS_BUILD_DIR/compat"
	cat > "$SS_BUILD_DIR/compat/stirshaken-compat.h" <<-'EOF'
		#include <openssl/engine.h>
		#ifndef ENGINE_cleanup
		#define ENGINE_cleanup() do {} while (0)
		#endif
	EOF
	if optional=1 cflags="-include openssl/err.h" build_lib libks signalwire/libks "$SS_LIBKS_REF" \
		&& optional=1 build_lib libjwt benmcollins/libjwt "$SS_LIBJWT_REF" \
		&& optional=1 cflags="-Wno-error -include $SS_BUILD_DIR/compat/stirshaken-compat.h" build_lib libstirshaken signalwire/libstirshaken "$SS_STIRSHAKEN_REF"; then
		stir="${SS_STIRSHAKEN_REF:0:12}"
	else
		warn "STIR/SHAKEN libraries failed to build (logs in $SS_BUILD_DIR); FreeSWITCH is built without STIR/SHAKEN"
	fi
fi

# Bump fs_recipe when the way FreeSWITCH is built changes, so servers rebuild it.
fs_recipe=4
fs_ref="$SS_FREESWITCH_REF+$(sha1sum "$SS_ROOT/deploy/freeswitch/modules.conf" | cut -c1-12)+stir-$stir+r$fs_recipe"
# stirshaken.pc leaves out libks's include directory, which stir_shaken.h needs.
stir_cflags=""
[ "$stir" = none ] || stir_cflags="$(pkg-config --cflags stirshaken libks2)"
if built freeswitch "$fs_ref"; then
	info "FreeSWITCH $SS_FREESWITCH_REF already installed"
else
	info "Building FreeSWITCH $SS_FREESWITCH_REF (this takes a while on small servers; log: $SS_BUILD_DIR/freeswitch.log)"
	fetch signalwire/freeswitch "$SS_FREESWITCH_REF" freeswitch
	(
		cd "$SS_BUILD_DIR/freeswitch"
		./bootstrap.sh -j
		cp "$SS_ROOT/deploy/freeswitch/modules.conf" modules.conf
		./configure --prefix="$SS_FS_PREFIX" --disable-libvpx --disable-libyuv
		# From scratch: objects left by an earlier build don't notice new configure
		# results (e.g. libstirshaken found), so mod_sofia would be relinked without it.
		make clean
		# FreeSWITCH's configure always takes the flags from pkg-config, so override them for make.
		if [ -n "$stir_cflags" ]; then
			make -j"$jobs" STIRSHAKEN_CFLAGS="$stir_cflags"
		else
			make -j"$jobs"
		fi
		make install
		make sounds-install moh-install || echo "WARN: sound download failed"
	) > "$SS_BUILD_DIR/freeswitch.log" 2>&1 || die "FreeSWITCH build failed; see $SS_BUILD_DIR/freeswitch.log"
	mark_built freeswitch "$fs_ref"
	# FreeSWITCH's build goes on past a module that fails to compile, so check.
	if [ "$stir" != none ] && ! ldd "$SS_FS_PREFIX/lib/freeswitch/mod/mod_sofia.so" | grep -q libstirshaken; then
		warn "mod_sofia was built without STIR/SHAKEN (see 'making all mod_sofia' in $SS_BUILD_DIR/freeswitch.log)"
	fi
fi


getent group freeswitch >/dev/null || groupadd --system freeswitch
getent passwd freeswitch >/dev/null || useradd --system -g freeswitch -d "$SS_FS_PREFIX" -s /sbin/nologin freeswitch
chown -R freeswitch:freeswitch "$SS_FS_PREFIX"
chmod -R o-rwx "$SS_FS_PREFIX"

# /usr/bin so it works under sudo (secure_path excludes /usr/local/bin)
rm -f /usr/local/bin/fs_cli /usr/local/bin/freeswitch
ln -sf "$SS_FS_PREFIX/bin/fs_cli" /usr/bin/fs_cli

render "$SS_ROOT/deploy/systemd/freeswitch.service" /etc/systemd/system/freeswitch.service
systemctl daemon-reload
systemctl enable -q freeswitch
info "FreeSWITCH installed at $SS_FS_PREFIX"
