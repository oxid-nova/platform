#!/usr/bin/env sh
# Builds the runtime image and tests the running container on each database engine.
#
#   ./bin/container-test.sh               MySQL, then PostgreSQL
#   ./bin/container-test.sh mysql         one engine: mysql or postgresql
#
# It ends with "Status: CONTAINER OK" or with "Status: CONTAINER FAILED (...)".
# The PHPUnit suites "Container" and "Benchmark" test the public API of the container. This script tests
# what HTTP cannot show: the user, the read-only file system, the start order, the worker restarts, the stop.
set -eu

cd "$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"

case "${1:-all}" in
    all) ENGINES="mysql postgresql" ;;
    mysql | postgresql) ENGINES="$1" ;;
    *) echo "Usage: $0 [mysql|postgresql]" >&2; exit 2 ;;
esac

IMAGE="$(./bin/build-image.sh)"
LOG="$(mktemp)"
FAILED=""

# The compose file reads these. The password lives only for this run.
export PLATFORM_IMAGE="$IMAGE"
export PLATFORM_PORT=18080
PLATFORM_DB_PASSWORD="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
export PLATFORM_DB_PASSWORD

compose() {
    docker compose --project-name nova-container-test --file deploy/compose.yaml --profile "$ENGINE" "$@"
}

cleanup() {
    for ENGINE in $ENGINES; do
        compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    done
    rm -f "$LOG"
}
trap cleanup EXIT

# check <name> <command...>: the command must succeed.
check() {
    name="$1"
    shift
    if "$@" >"$LOG.out" 2>&1; then
        echo "[PASS] $name"
        grep -E "^(KernelOverheadBench|workers):" "$LOG.out" || true
        return 0
    fi
    echo "[FAIL] $name"
    sed 's/^/       /' "$LOG.out" | tail -n 40
    FAILED="$FAILED $(echo "$name" | tr ' ' '_')"
}

phpunit_suite() {
    docker run --rm --network host --user "$(id -u):$(id -g)" \
        --env "PLATFORM_URL=http://127.0.0.1:${PLATFORM_PORT}" \
        --volume "$(dirname "$PWD"):/workspace" --workdir "/workspace/$(basename "$PWD")" \
        oxid-nova/quality-tools:tools-2-php8.4 vendor/bin/phpunit --testsuite "$1"
}

runs_as_platform_user() { test "$(docker run --rm "$IMAGE" id -u)" = "10001"; }

# The start must end with an error before the web server starts.
start_fails_with() {
    if docker run --rm --env "DATABASE_URL=$1" "$IMAGE" >"$LOG" 2>&1; then
        return 1
    fi
    ! grep -q "worker started" "$LOG"
}

root_file_system_is_read_only() {
    ! compose exec -T "runtime-$ENGINE" touch /app/probe && compose exec -T "runtime-$ENGINE" touch /tmp/probe
}

migrations_end_before_the_first_worker_starts() {
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    migrated="$(grep -n "migrations\{0,1\} applied" "$LOG" | head -n 1 | cut -d: -f1)"
    started="$(grep -n "worker started" "$LOG" | head -n 1 | cut -d: -f1)"
    test -n "$migrated" && test -n "$started" && test "$migrated" -lt "$started"
}

# The container runs with the default worker settings: two workers for each CPU core, a restart after each
# 500 requests. This run sends about 1,300 requests, so not more than three workers restart.
# A boot for each request would give more than a thousand.
kernel_boots_one_time_for_each_worker_start() {
    workers="$(($(compose exec -T "runtime-$ENGINE" nproc) * 2))"
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    boots="$(grep -c "worker started" "$LOG")"
    echo "workers: $workers, kernel boots: $boots"
    test "$boots" -ge "$workers" && test "$boots" -le "$((workers + 3))"
}

stops_without_an_error() {
    container="$(compose ps --quiet "runtime-$ENGINE")"
    compose stop "runtime-$ENGINE" && test "$(docker inspect --format '{{.State.ExitCode}}' "$container")" = "0"
}

echo "Image: $IMAGE"
check "process user is not root" runs_as_platform_user
check "no database: the start stops before the web server" start_fails_with "mysql://nova:none@127.0.0.1:9/nova"
check "unsupported engine: the start stops before the web server" start_fails_with "mariadb://nova:none@127.0.0.1:9/nova"

for ENGINE in $ENGINES; do
    echo "== $ENGINE"
    check "$ENGINE: runtime becomes ready" compose up --detach --wait --wait-timeout 180
    check "$ENGINE: root file system is read-only" root_file_system_is_read_only
    check "$ENGINE: container suite" phpunit_suite Container
    check "$ENGINE: benchmark" phpunit_suite Benchmark
    check "$ENGINE: migrations end before the first worker starts" migrations_end_before_the_first_worker_starts
    check "$ENGINE: kernel boots one time for each worker start" kernel_boots_one_time_for_each_worker_start
    check "$ENGINE: graceful stop" stops_without_an_error
    compose down --volumes --remove-orphans >/dev/null 2>&1
done
rm -f "$LOG.out"

if [ -n "$FAILED" ]; then
    echo "Status: CONTAINER FAILED ($(echo "$FAILED" | sed 's/^ //'))"
    exit 1
fi
echo "Status: CONTAINER OK"
