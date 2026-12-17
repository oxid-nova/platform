#!/usr/bin/env sh
# Builds the runtime image and tests the running container on each database engine and each transport of
# the event bus.
#
#   ./bin/container-test.sh                  MySQL and PostgreSQL, each with the database transport and RabbitMQ
#   ./bin/container-test.sh mysql            one engine: mysql or postgresql
#   ./bin/container-test.sh mysql amqp       one engine and one transport: doctrine or amqp
#
# It ends with "Status: CONTAINER OK" or with "Status: CONTAINER FAILED (...)".
# The PHPUnit suites "Container" and "Benchmark" test the public API of the container, with certificates of
# a development certificate authority that lives for this run. This script tests what HTTP cannot show: the
# user, the read-only file system, the start order, the listeners, the worker restarts, the stop.
set -eu

cd "$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"

case "${1:-all}" in
    all) ENGINES="mysql postgresql" ;;
    mysql | postgresql) ENGINES="$1" ;;
    *) echo "Usage: $0 [mysql|postgresql] [doctrine|amqp]" >&2; exit 2 ;;
esac
case "${2:-all}" in
    all) TRANSPORTS="doctrine amqp" ;;
    doctrine | amqp) TRANSPORTS="$2" ;;
    *) echo "Usage: $0 [mysql|postgresql] [doctrine|amqp]" >&2; exit 2 ;;
esac

IMAGE="$(./bin/build-image.sh)"
WORK="$(mktemp -d)"
LOG="$WORK/log"
FAILED=""

# "stranger" is signed by the certificate authority, but no client owns it. "intruder" comes from a
# different certificate authority.
./bin/dev-certificates.sh "$WORK/certificates" operator reader stranger module bench-module >/dev/null
./bin/dev-certificates.sh "$WORK/certificates/other-ca" intruder >/dev/null

# The compose file reads these. The passwords and the certificates live only for this run.
export PLATFORM_IMAGE="$IMAGE"
export PLATFORM_INSTANCE_ID=container-test
export PLATFORM_PORT=18443
PORT_NODE_B=18444
NODE_B=nova-container-test-node-b
export PLATFORM_CERTIFICATES="$WORK/certificates"
PLATFORM_DB_PASSWORD="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
export PLATFORM_DB_PASSWORD
PLATFORM_AMQP_PASSWORD="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
export PLATFORM_AMQP_PASSWORD

# select_transport <doctrine|amqp>: the transport DSN of the runtime and the compose profile of the broker.
select_transport() {
    TRANSPORT="$1"
    BROKER_PROFILE=""
    export MESSENGER_TRANSPORT_DSN="doctrine://default"
    if [ "$TRANSPORT" = "amqp" ]; then
        BROKER_PROFILE="amqp-$ENGINE"
        export MESSENGER_TRANSPORT_DSN="amqp://nova:${PLATFORM_AMQP_PASSWORD}@rabbitmq:5672/%2f"
    fi
}

compose() {
    docker compose --project-name nova-container-test --file deploy/compose.yaml --profile "$ENGINE" \
        ${BROKER_PROFILE:+--profile "$BROKER_PROFILE"} "$@"
}

runtime() {
    compose exec -T "runtime-$ENGINE" "$@"
}

cleanup() {
    docker rm --force nova-container-test-without-mtls "$NODE_B" >/dev/null 2>&1 || true
    for ENGINE in $ENGINES; do
        select_transport amqp
        compose down --volumes --remove-orphans >/dev/null 2>&1 || true
    done
    rm -rf "$WORK"
}
trap cleanup EXIT

# check <name> <command...>: the command must succeed.
check() {
    name="$1"
    shift
    if "$@" >"$LOG.out" 2>&1; then
        echo "[PASS] $name"
        grep -E "^ *(KernelOverheadBench|AuthOverheadBench|OutboxThroughputBench|workers|events|seeded [a-z]+):" \
            "$LOG.out" || true
        return 0
    fi
    echo "[FAIL] $name"
    sed 's/^/       /' "$LOG.out" | tail -n 40
    failures_of_the_runtime
    FAILED="$FAILED $(echo "$name" | tr ' ' '_')"
}

# The failures that the runtime containers wrote to their logs, for the reader of a failed check.
failures_of_the_runtime() {
    if [ -n "${ENGINE:-}" ]; then
        { compose logs --no-color 2>/dev/null; docker logs "$NODE_B" 2>&1; } \
            | grep -iE "exception|critical|\.ERROR" | tail -n 8 | cut -c1-600 | sed 's/^/       log: /' || true
    fi
}

# The URL names the host "localhost": the web server refuses a request whose host is not in the TLS handshake.
phpunit_suite() {
    docker run --rm --network host --user "$(id -u):$(id -g)" \
        --env "PLATFORM_URL=https://localhost:${PLATFORM_PORT}" \
        --env "PLATFORM_URL_NODE_B=https://localhost:${PORT_NODE_B}" --env PLATFORM_CERTIFICATES=/certificates \
        --env "PLATFORM_TRANSPORT=${TRANSPORT}" \
        --volume "$PLATFORM_CERTIFICATES:/certificates:ro" \
        --volume "$(dirname "$PWD"):/workspace" --workdir "/workspace/$(basename "$PWD")" \
        oxid-nova/quality-tools:tools-3-php8.4 vendor/bin/phpunit --testsuite "$1"
}

runs_as_platform_user() { test "$(docker run --rm "$IMAGE" id -u)" = "10001"; }

# start_fails <text that the output must hold> <docker run options...>: the start must end with an error
# before the web server starts.
start_fails() {
    expected="$1"
    shift
    if docker run --rm "$@" "$IMAGE" >"$LOG" 2>&1; then
        return 1
    fi
    cat "$LOG"
    grep -q "$expected" "$LOG" && ! grep -q "worker started" "$LOG"
}

# A start with the development override and an instance ID: what is left to fail is the named option.
development_start_fails() {
    expected="$1"
    shift
    start_fails "$expected" --env PLATFORM_DEV_API_WITHOUT_MTLS=1 --env PLATFORM_INSTANCE_ID=container-test "$@"
}

clients_are_created() {
    runtime vendor/bin/kernel client:create operator /run/platform/tls/operator.pem \
        --scope=plugins:read --scope=plugins:write \
        && runtime vendor/bin/kernel client:create reader /run/platform/tls/reader.pem \
            --scope=plugins:read --scope=catalog:read \
        && runtime vendor/bin/kernel client:create module /run/platform/tls/module.pem \
            --scope=plugins:read --plugin=acme/lifecycle \
        && runtime vendor/bin/kernel client:create bench-module /run/platform/tls/bench-module.pem \
            --scope=plugins:read --plugin=bench/plugin-1
}

# A second platform node: the same image on the same database, with its own API port on the host.
second_node_becomes_ready() {
    compose run --detach --name "$NODE_B" --publish "127.0.0.1:${PORT_NODE_B}:8443" "runtime-$ENGINE" >/dev/null
    attempts=0
    until docker exec "$NODE_B" platform-healthcheck ready 2>/dev/null; do
        attempts=$((attempts + 1))
        test "$attempts" -lt 60 || return 1
        sleep 1
    done
}

root_file_system_is_read_only() {
    ! runtime touch /app/probe && runtime touch /tmp/probe
}

# http_status <url>: the status of a GET request from inside the runtime container.
http_status() {
    runtime php -r '@file_get_contents($argv[1]); echo explode(" ", $http_response_header[0] ?? "- 000")[1];' "$1"
}

health_listener_serves_health_only() {
    test "$(http_status http://127.0.0.1:8080/v1/health)" = "200" \
        && test "$(http_status http://127.0.0.1:8080/v1/plugins)" = "404"
}

# The database container is in the same network. It must reach the API listener and not the health listener.
health_listener_is_closed_for_the_network() {
    compose exec -T "$DATABASE" bash -c "(exec 3<>/dev/tcp/runtime-$ENGINE/8443)" \
        && ! compose exec -T "$DATABASE" bash -c "(exec 3<>/dev/tcp/runtime-$ENGINE/8080)"
}

# With the development override the API answers on plain HTTP, and gives no way around authentication.
override_starts_without_mtls_and_keeps_authentication() {
    compose run --detach --name nova-container-test-without-mtls \
        --env PLATFORM_DEV_API_WITHOUT_MTLS=1 --env PLATFORM_TLS_CERTIFICATE= --env PLATFORM_TLS_KEY= \
        --env PLATFORM_TLS_CLIENT_CA= "runtime-$ENGINE" >/dev/null
    attempts=0
    until docker exec nova-container-test-without-mtls platform-healthcheck live 2>/dev/null; do
        attempts=$((attempts + 1))
        test "$attempts" -lt 30 || return 1
        sleep 1
    done
    status="$(docker exec nova-container-test-without-mtls php -r \
        '@file_get_contents("http://127.0.0.1:8080/v1/plugins"); echo explode(" ", $http_response_header[0])[1];')"
    docker rm --force nova-container-test-without-mtls >/dev/null
    echo "status of GET /v1/plugins without mutual TLS: $status"
    test "$status" = "401"
}

# sql: runs the statements of the standard input in the database of the runtime; one value for each line.
sql() {
    if [ "$ENGINE" = "mysql" ]; then
        compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql --user=nova --skip-column-names nova'
        return
    fi
    compose exec -T postgresql psql --username=nova --dbname=nova --tuples-only --no-align --set=ON_ERROR_STOP=1
}

bench_data_is_seeded() { sql <"tests/Benchmark/seed.$ENGINE.sql"; }

# The container suite changed the state of plugins. Each change is an event in the place of the transport:
# the Messenger table, or the outbox table (each row sent) and then the queue of the broker.
events_are_in_the_transport() {
    if [ "$TRANSPORT" = "doctrine" ]; then
        waiting="$(echo "SELECT COUNT(*) FROM kernel_messages WHERE body LIKE '%plugin.state_changed%';" | sql)"
        echo "events: $waiting in the Messenger table, 0 in the outbox table"
        test "$waiting" -gt 0 && test "$(echo "SELECT COUNT(*) FROM kernel_outbox;" | sql)" = "0"
        return
    fi
    # The relay worker can still be at work on the last events: the unsent rows are counted first, and
    # for not more than 10 seconds (the queue lag of trigger T-1).
    for attempt in 1 2 3 4 5 6 7 8 9 10; do
        unsent="$(echo "SELECT COUNT(*) FROM kernel_outbox WHERE sent_at IS NULL;" | sql)"
        if [ "$unsent" = "0" ]; then break; fi
        sleep 1
    done
    sent="$(echo "SELECT COUNT(*) FROM kernel_outbox WHERE sent_at IS NOT NULL;" | sql)"
    queued="$(compose exec -T rabbitmq rabbitmqctl --quiet --no-table-headers list_queues messages | tr -d '[:space:]')"
    echo "events: $sent sent and $unsent unsent in the outbox table, $queued in the queue of the broker"
    test "$sent" -gt 0 && test "$unsent" = "0" && test "$queued" = "$sent" \
        && test "$(echo "SELECT COUNT(*) FROM kernel_messages;" | sql)" = "0"
}

relay_stops_without_an_error() {
    container="$(compose ps --quiet "relay-$ENGINE")"
    compose stop "relay-$ENGINE" && test "$(docker inspect --format '{{.State.ExitCode}}' "$container")" = "0"
}

migrations_end_before_the_first_worker_starts() {
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    migrated="$(grep -n "migrations\{0,1\} applied" "$LOG" | head -n 1 | cut -d: -f1)"
    started="$(grep -n "worker started" "$LOG" | head -n 1 | cut -d: -f1)"
    test -n "$migrated" && test -n "$started" && test "$migrated" -lt "$started"
}

# The container runs with the default worker settings: two workers for each CPU core, a restart after each
# 500 requests. This run sends about 6,500 requests, so not more than fourteen workers restart.
# A boot for each request would give thousands.
kernel_boots_one_time_for_each_worker_start() {
    workers="$(($(runtime nproc) * 2))"
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    boots="$(grep -c "worker started" "$LOG")"
    echo "workers: $workers, kernel boots: $boots"
    test "$boots" -ge "$workers" && test "$boots" -le "$((workers + 14))"
}

stops_without_an_error() {
    container="$(compose ps --quiet "runtime-$ENGINE")"
    compose stop "runtime-$ENGINE" && test "$(docker inspect --format '{{.State.ExitCode}}' "$container")" = "0"
}

NO_DATABASE="mysql://nova:none@127.0.0.1:9/nova"
echo "Image: $IMAGE"
check "process user is not root" runs_as_platform_user
check "no mutual TLS and no override: the start stops" start_fails "needs mutual TLS" --env "DATABASE_URL=$NO_DATABASE"
check "no instance ID: the start stops before the migrations" \
    start_fails "PLATFORM_INSTANCE_ID" --env PLATFORM_DEV_API_WITHOUT_MTLS=1 --env "DATABASE_URL=$NO_DATABASE"
check "unsupported transport: the start stops before the migrations" \
    development_start_fails "UnsupportedTransport" --env "DATABASE_URL=$NO_DATABASE" \
    --env MESSENGER_TRANSPORT_DSN=redis://cache:6379
check "no database: the start stops before the web server" \
    development_start_fails "kernel:migrate" --env "DATABASE_URL=$NO_DATABASE"
check "unsupported engine: the start stops before the web server" \
    development_start_fails "UnsupportedDatabase" --env "DATABASE_URL=mariadb://nova:none@127.0.0.1:9/nova"

for ENGINE in $ENGINES; do
    DATABASE="$ENGINE"
    for TRANSPORT in $TRANSPORTS; do
        select_transport "$TRANSPORT"
        RUN="$ENGINE, $TRANSPORT"
        echo "== $RUN"
        check "$RUN: runtime becomes ready" compose up --detach --wait --wait-timeout 180
        check "$RUN: operator creates the clients" clients_are_created
        check "$RUN: second node becomes ready" second_node_becomes_ready
        check "$RUN: root file system is read-only" root_file_system_is_read_only
        check "$RUN: health listener serves health only" health_listener_serves_health_only
        check "$RUN: health listener is closed for the network" health_listener_is_closed_for_the_network
        check "$RUN: container suite" phpunit_suite Container
        check "$RUN: events of the state changes are in the transport" events_are_in_the_transport
        check "$RUN: 10,000 clients, 1,000 plugins and 100,000 events for the benchmark" bench_data_is_seeded
        check "$RUN: benchmark" phpunit_suite Benchmark
        check "$RUN: migrations end before the first worker starts" migrations_end_before_the_first_worker_starts
        check "$RUN: kernel boots one time for each worker start" kernel_boots_one_time_for_each_worker_start
        check "$RUN: development override keeps authentication" override_starts_without_mtls_and_keeps_authentication
        if [ "$TRANSPORT" = "amqp" ]; then
            check "$RUN: relay worker stops without an error" relay_stops_without_an_error
        fi
        check "$RUN: graceful stop" stops_without_an_error
        docker rm --force "$NODE_B" >/dev/null 2>&1 || true
        compose down --volumes --remove-orphans >/dev/null 2>&1
    done
done

if [ -n "$FAILED" ]; then
    echo "Status: CONTAINER FAILED ($(echo "$FAILED" | sed 's/^ //'))"
    exit 1
fi
echo "Status: CONTAINER OK"
