#!/bin/zsh
#
# Run wp-cli against the LocalWP development site.
#
#   tests/wp.sh plugin list
#   tests/wp.sh eval-file wp-content/plugins/ticket-marketplace/tests/integration-check.php
#
# Local's own PHP-FPM configuration is not used by a bare CLI invocation, which
# causes two problems this script works around:
#
#   1. wp-config.php sets DB_HOST=localhost, so PHP looks for a MySQL socket at
#      its compiled-in default path. Local puts the socket somewhere else and
#      normally supplies it via the FPM ini, so it has to be passed explicitly
#      or WordPress cannot connect at all.
#   2. The bundled wp-cli.phar is not clean under PHP 8.5 and floods the output
#      with deprecation notices. Those are suppressed; real errors are not.
#
# Override SITE_NAME or MYSQL_SOCK if the site is renamed or several are running.
#
set -e

SITE_NAME="${SITE_NAME:-tickets-marketplace-wp}"
LOCAL_SUPPORT="$HOME/Library/Application Support/Local"
SITE_ROOT="$HOME/Local Sites/$SITE_NAME/app/public"
WPCLI="/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar"

if [[ ! -d "$SITE_ROOT" ]]; then
	print -u2 "No site at $SITE_ROOT. Set SITE_NAME to the LocalWP site name."
	exit 1
fi

# Pick the newest installed PHP unless one is pinned.
if [[ -z "$PHP_BIN" ]]; then
	PHP_BIN=$(print -l "$LOCAL_SUPPORT"/lightning-services/php-*/bin/darwin/bin/php(N) | sort -V | tail -1)
fi

if [[ ! -x "$PHP_BIN" ]]; then
	print -u2 "No Local PHP binary found. Set PHP_BIN explicitly."
	exit 1
fi

# Locate the socket from the running mysqld, which is authoritative, rather
# than guessing the run directory. Requires the site to be started in Local.
if [[ -z "$MYSQL_SOCK" ]]; then
	# Match on the binary path, not just "mysqld": a bare grep over the process
	# table also matches this script's own command line.
	# Capture through to the config filename rather than to the next space:
	# Local's paths contain "Application Support", so a space-delimited match
	# truncates halfway through.
	MY_CNF=$(pgrep -fl 'bin/mysqld' 2>/dev/null \
		| sed -n 's|.*--defaults-file=\(.*my\.cnf\).*|\1|p' \
		| head -1) || true

	if [[ -n "$MY_CNF" && -f "$MY_CNF" ]]; then
		MYSQL_SOCK=$(grep -m1 -E '^[[:space:]]*socket' "$MY_CNF" | sed 's/.*=[[:space:]]*//') || true
	fi
fi

if [[ -z "$MYSQL_SOCK" ]]; then
	print -u2 "Could not find the MySQL socket. Is the site started in Local?"
	exit 1
fi

MYSQL_BIN=$(print -l "$LOCAL_SUPPORT"/lightning-services/mysql-*/bin/darwin/bin(N) | sort -V | tail -1)
export PATH="${MYSQL_BIN:-}:$PATH"
export MYSQL_UNIX_PORT="$MYSQL_SOCK"

cd "$SITE_ROOT"

exec "$PHP_BIN" \
	-d auto_prepend_file= \
	-d error_reporting="E_ALL & ~E_DEPRECATED & ~E_WARNING" \
	-d mysqli.default_socket="$MYSQL_SOCK" \
	-d pdo_mysql.default_socket="$MYSQL_SOCK" \
	"$WPCLI" --skip-packages "$@"
