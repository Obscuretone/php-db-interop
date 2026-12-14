#!/bin/sh
set -eu

if [ "$#" -lt 1 ] || [ "$#" -gt 2 ] || [ ! -x "$1/initdb" ] || [ ! -x "$1/pg_ctl" ] \
    || { [ "$#" -eq 2 ] && [ "$2" != '--database-only' ]; }; then
    printf 'Usage: %s /path/to/postgresql/bin [--database-only]\n' "$0" >&2
    exit 2
fi

postgres_bin=$(cd "$1" && pwd -P)
fixture_dir=$(CDPATH='' cd "$(dirname "$0")" && pwd -P)
cluster=$(mktemp -d /tmp/phpdb-pg.XXXXXXXX)

cleanup() {
    status=$?
    trap - 0
    if [ -f "$cluster/data/postmaster.pid" ]; then
        if ! "$postgres_bin/pg_ctl" -D "$cluster/data" -m fast -w -t 15 stop >/dev/null; then
            printf 'Could not stop PostgreSQL. Retained fixture files under %s\n' "$cluster" >&2
            exit 1
        fi
    fi
    rm -rf -- "$cluster"
    exit "$status"
}
trap cleanup 0
trap 'exit 130' INT
trap 'exit 143' TERM

touch "$cluster/.fixture"

"$postgres_bin/initdb" -D "$cluster/data" --username=phpdb_fixture --auth=trust \
    --no-locale --encoding=UTF8 --no-sync >"$cluster/init.log" 2>&1 || {
    cat "$cluster/init.log" >&2
    exit 1
}

# No TCP listener. The socket lives in the private directory made by mktemp.
"$postgres_bin/pg_ctl" -D "$cluster/data" -l "$cluster/server.log" -w -t 15 \
    -o "-c listen_addresses= -c unix_socket_directories=$cluster -c unix_socket_permissions=0700 -p 55432 -c shared_buffers=8MB -c max_connections=10" \
    start >"$cluster/start.log" 2>&1 || {
    cat "$cluster/start.log" "$cluster/server.log" >&2
    exit 1
}

php "$fixture_dir/database.php" "$cluster"
if [ "$#" -eq 2 ]; then
    exit 0
fi

php "$fixture_dir/postgres-transaction.php" "$cluster"
php "$fixture_dir/command-tags.php" "$cluster"
php "$fixture_dir/publishing.php" "$cluster"
php "$fixture_dir/indexing.php" "$cluster"
php "$fixture_dir/hosted-publishing.php" "$cluster"
php "$fixture_dir/unknown.php" "$cluster"
php "$fixture_dir/concurrent-retry.php" "$cluster"
php "$fixture_dir/run-completion.php" "$cluster"
