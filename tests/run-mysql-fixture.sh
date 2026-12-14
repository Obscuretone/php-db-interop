#!/bin/sh
set -eu

if [ "$#" -ne 1 ] || [ ! -x "$1/mysqld" ] || [ "$(id -u)" -eq 0 ]; then
    printf 'Usage: run as a regular user with /path/to/mysql/bin as the argument\n' >&2
    exit 2
fi
mysql_bin=$(cd "$1" && pwd -P)
fixture_dir=$(CDPATH='' cd "$(dirname "$0")" && pwd -P)
umask 077
cluster=$(mktemp -d /tmp/phpdb-my.XXXXXXXX)
pid=

cleanup() {
    status=$?
    trap - 0
    if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
        kill -TERM "$pid"
        wait "$pid" || {
            printf 'Check the test server before removing %s\n' "$cluster" >&2
            exit 1
        }
    fi
    rm -rf -- "$cluster"
    exit "$status"
}
trap cleanup 0
trap 'exit 130' INT
trap 'exit 143' TERM
touch "$cluster/.fixture"
mkdir "$cluster/data"

# Ignore machine defaults. No TCP listener, no X Plugin, private socket only.
set -- "$mysql_bin/mysqld" --no-defaults --basedir="$mysql_bin/.." \
    --datadir="$cluster/data" --socket="$cluster/mysql.sock" --pid-file="$cluster/server.pid" \
    --log-error="$cluster/server.log" --tmpdir="$cluster" --secure-file-priv=NULL \
    --skip-networking --mysqlx=OFF --skip-log-bin --performance-schema=OFF \
    --innodb-buffer-pool-size=32M --innodb-redo-log-capacity=16M --max-connections=10
"$@" --initialize-insecure || {
    cat "$cluster/server.log" >&2
    exit 1
}
"$@" &
pid=$!
i=0
while ! { [ -S "$cluster/mysql.sock" ] && [ -f "$cluster/server.pid" ]; }; do
    if ! kill -0 "$pid" 2>/dev/null || [ "$i" -ge 300 ]; then
        cat "$cluster/server.log" >&2
        exit 1
    fi
    i=$((i + 1))
    sleep 0.1
done

php "$fixture_dir/database.php" --mysql "$cluster"
