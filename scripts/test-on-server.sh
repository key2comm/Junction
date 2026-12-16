#!/usr/bin/env bash
# Dev helper: run the Laravel test suite and frontend checks on a server that
# has PHP/Node (useful from devices without them installed locally).
#   scripts/test-on-server.sh [ssh-host] [-- extra `php artisan test` args]
#
# Uses a scratch copy in ~/softswitch-ci and a separate PostgreSQL database
# (softswitch_test, owned by the SSH user, peer auth over the local socket);
# never touches the deployed app or its database.
set -euo pipefail
host="${1:-theswitch}"; shift || true
[ "${1:-}" = "--" ] && shift
cd "$(git rev-parse --show-toplevel)"
# Send the working tree (including uncommitted changes) of web/ only.
tar --exclude=./vendor --exclude=./node_modules --exclude=./public/build -C web -cf - . \
	| ssh "$host" 'mkdir -p ~/softswitch-ci/web && cd ~/softswitch-ci/web && find . -mindepth 1 -maxdepth 1 ! -name vendor ! -name node_modules -exec rm -rf {} + && tar -xf -'
# The deploy scripts some tests run (the capture guard).
tar -C deploy -cf - sbin | ssh "$host" 'mkdir -p ~/softswitch-ci/deploy && cd ~/softswitch-ci/deploy && rm -rf sbin && tar -xf -'
ssh "$host" "set -e
	me=\$(id -un)
	sudo -u postgres psql -qAtX -c \"SELECT 1 FROM pg_roles WHERE rolname='\$me'\" | grep -q 1 || sudo -u postgres createuser \"\$me\"
	sudo -u postgres psql -qAtX -c \"SELECT 1 FROM pg_database WHERE datname='softswitch_test'\" | grep -q 1 || sudo -u postgres createdb -O \"\$me\" softswitch_test
	export DB_CONNECTION=pgsql DB_HOST=/var/run/postgresql DB_PORT=5432 DB_DATABASE=softswitch_test DB_USERNAME=\$me DB_PASSWORD=
	cd ~/softswitch-ci/web
	composer install --no-interaction --no-progress --quiet
	[ -f .env ] || { cp .env.example .env; php artisan key:generate -q; }
	npm ci --no-audit --no-fund --loglevel=error >/dev/null
	failed=0
	echo '--- frontend build'; if npm run build --silent >/dev/null; then echo ok; else failed=1; fi
	echo '--- type check'; if npm run types:check --silent; then echo ok; else failed=1; fi
	echo '--- tests (PostgreSQL)'; php artisan test --compact $* || failed=1
	[ \$failed = 0 ] && echo 'ALL CHECKS PASSED' || { echo 'CHECKS FAILED'; exit 1; }"
