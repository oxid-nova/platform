#!/usr/bin/env sh
# Builds the runtime image and tests the running container on each database engine and each transport of
# the event bus.
#
#   ./bin/container-test.sh                  MySQL and PostgreSQL, each with the database transport and RabbitMQ
#   ./bin/container-test.sh mysql            one engine: mysql or postgresql
#   ./bin/container-test.sh mysql amqp       one engine and one transport: doctrine or amqp
#
# It ends with "Status: CONTAINER OK" or with "Status: CONTAINER FAILED (...)".
# The PHPUnit suites "Container", "Delivery" and "Benchmark" test the public API of the container, with
# certificates of a development certificate authority that lives for this run. This script tests what HTTP
# cannot show: the user, the read-only file system, the start order, the listeners, the worker restarts,
# the signing key, the stop.
#
# Before the transports of an engine, the script proves the rolling update and the rollback (architecture
# document, section 15.2): the image of the release PREVIOUS_RELEASE and the new image work on one database
# at the same time, the new node is removed again, and then each container gets the new image (suite "Upgrade").
# With RabbitMQ the broker listens with TLS only, and two relay workers and two delivery workers run.
#
# The suite "Delivery" tests the platform together with the example merchant application
# "oxid-nova/merchant-server" (tier 3): its own image, its own database, the merchant SDK. The image is built
# from the release that MERCHANT_SERVER_REF names. Set MERCHANT_SERVER_CONTEXT to a local folder
# (../merchant-server) to try an application that is not committed.
# The benchmark keeps the event receiver "tests/Support/receiver": it accepts each event at once, so that
# the benchmark measures the platform and not the work of a merchant application.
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
# The release before this one, for the rolling update. Set it to the newest release tag after each release.
PREVIOUS_RELEASE=0.7.0
PREVIOUS_IMAGE="$(./bin/build-image.sh "$PREVIOUS_RELEASE")"
if [ "$IMAGE" = "$PREVIOUS_IMAGE" ]; then
    echo "The image of this package and the image of the release $PREVIOUS_RELEASE have one name." >&2
    exit 1
fi

# The example merchant application. COMPOSER_AUTH, when it is set, is a build secret; it is not stored in
# the image.
MERCHANT_SERVER_REF=sprint-11-user
MERCHANT_IMAGE=oxid-nova/merchant-server:container-test
if [ -n "${COMPOSER_AUTH:-}" ]; then
    set -- --secret id=composer_auth,env=COMPOSER_AUTH
else
    set --
fi
docker build "$@" --tag "$MERCHANT_IMAGE" \
    "${MERCHANT_SERVER_CONTEXT:-https://github.com/oxid-nova/merchant-server.git#$MERCHANT_SERVER_REF}" >&2
WORK="$(mktemp -d)"
# Each benchmark writes its result into this folder: one file for each engine and transport.
BENCHMARK_RESULTS="${BENCHMARK_RESULTS:-$PWD/build/benchmarks}"
mkdir -p "$BENCHMARK_RESULTS"
LOG="$WORK/log"
# The folder of the event receiver of the benchmark. It is empty until a run starts the receiver.
RECEIVER_LOG="$WORK/receiver-none"
mkdir -p "$RECEIVER_LOG"
FAILED=""

# "stranger" is signed by the certificate authority, but no client owns it. "intruder" comes from a
# different certificate authority.
# "receiver" is the server certificate of the event receiver of the benchmark. "merchant-server" is the
# server certificate of the example merchant application, and "state-log" the client certificate of its module.
# "rabbitmq" is the server certificate of the broker. "auditor" is the client that exports the audit log.
./bin/dev-certificates.sh "$WORK/certificates" operator reader stranger module bench-module host:receiver \
    state-log host:merchant-server host:rabbitmq auditor >/dev/null
./bin/dev-certificates.sh "$WORK/certificates/other-ca" intruder >/dev/null

# The compose file reads these. The passwords, the secret key and the certificates live only for this run.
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
PLATFORM_SECRET_KEY="$(od -An -N32 -tx1 /dev/urandom | tr -d ' \n')"
export PLATFORM_SECRET_KEY
RECEIVER=nova-container-test-receiver
MERCHANT=nova-container-test-merchant-server
MERCHANT_DB=nova-container-test-merchant-db
PORT_MERCHANT=18445
MERCHANT_DB_PASSWORD="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"

# The key of a client certificate is readable for the owner only. The user of the merchant application
# container differs from the user of the host, so that container gets copies that live for this run.
MERCHANT_TLS="$WORK/merchant-tls"
mkdir -p "$MERCHANT_TLS"
for file in ca.pem operator.pem operator.key state-log.pem state-log.key merchant-server.pem merchant-server.key; do
    cp "$WORK/certificates/$file" "$MERCHANT_TLS/$file"
done
chmod 755 "$MERCHANT_TLS" && chmod 644 "$MERCHANT_TLS"/*

# select_transport <doctrine|amqp>: the transport DSN of the runtime and the compose profile of the broker.
select_transport() {
    TRANSPORT="$1"
    BROKER_PROFILE=""
    WORKERS=""
    export MESSENGER_TRANSPORT_DSN="doctrine://default"
    if [ "$TRANSPORT" = "amqp" ]; then
        BROKER_PROFILE="amqp-$ENGINE"
        # Two workers of each kind: the workers of one kind must not do the work of an event two times.
        WORKERS="--scale relay-$ENGINE=2 --scale deliver-$ENGINE=2"
        broker="rabbitmq:5671/%2f?cacert=/run/platform/tls/ca.pem"
        export MESSENGER_TRANSPORT_DSN="amqps://nova:${PLATFORM_AMQP_PASSWORD}@${broker}"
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
    docker rm --force --volumes nova-container-test-without-mtls "$NODE_B" "$RECEIVER" "$MERCHANT" \
        "$MERCHANT_DB" >/dev/null 2>&1 || true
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
        benches="KernelOverheadBench|AuthOverheadBench|OutboxThroughputBench|DeliveryLagBench|Catalog[A-Za-z]+Bench|User[A-Za-z]+Bench"
        grep -E "^ *($benches|workers|events|seeded [a-z]+):" "$LOG.out" || true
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
        {
            compose logs --no-color 2>/dev/null
            docker logs "$NODE_B" 2>&1
            docker logs "$RECEIVER" 2>&1
            docker logs "$MERCHANT" 2>&1
        } \
            | grep -iE "exception|critical|\.ERROR" | tail -n 8 | cut -c1-600 | sed 's/^/       log: /' || true
    fi
}

# The URL names the host "localhost": the web server refuses a request whose host is not in the TLS handshake.
phpunit_suite() {
    docker run --rm --network host --user "$(id -u):$(id -g)" \
        --env "PLATFORM_URL=https://localhost:${PLATFORM_PORT}" \
        --env "PLATFORM_URL_NODE_B=https://localhost:${PORT_NODE_B}" --env PLATFORM_CERTIFICATES=/certificates \
        --env "PLATFORM_TRANSPORT=${TRANSPORT}" --env PLATFORM_RECEIVER_LOG=/receiver-log \
        --env "PLATFORM_ENGINE=${ENGINE}" --env PLATFORM_BENCHMARK_RESULTS=/benchmarks \
        --env "PLATFORM_BENCHMARK_COMPARE=${BENCHMARK_COMPARE:-0}" --volume "$BENCHMARK_RESULTS:/benchmarks" \
        --env "PLATFORM_MERCHANT_URL=https://merchant-server:${PORT_MERCHANT}" \
        --volume "$PLATFORM_CERTIFICATES:/certificates:ro" --volume "$RECEIVER_LOG:/receiver-log:ro" \
        --volume "$(dirname "$PWD"):/workspace" --workdir "/workspace/$(basename "$PWD")" \
        oxid-nova/quality-tools:tools-3-php8.4 vendor/bin/phpunit --fail-on-empty-test-suite --testsuite "$@"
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

# A start with the development override, an instance ID and a secret key: what is left to fail is the
# named option.
development_start_fails() {
    expected="$1"
    shift
    start_fails "$expected" --env PLATFORM_DEV_API_WITHOUT_MTLS=1 --env PLATFORM_INSTANCE_ID=container-test \
        --env PLATFORM_SECRET_KEY "$@"
}

# The event receiver of the benchmark: the web server of the platform image with the files of
# "tests/Support/receiver", as the host "receiver" in the network of the runtime. It writes its log into a
# folder of this run, which the benchmark reads.
receiver_starts() {
    RECEIVER_LOG="$WORK/receiver-$ENGINE-$TRANSPORT"
    mkdir -p "$RECEIVER_LOG" && chmod 777 "$RECEIVER_LOG"
    docker run --detach --name "$RECEIVER" --network nova-container-test_default --network-alias receiver \
        --read-only --tmpfs /tmp --security-opt no-new-privileges:true --entrypoint frankenphp \
        --volume "$PLATFORM_CERTIFICATES:/tls:ro" --volume "$PWD/tests/Support/receiver:/receiver:ro" \
        --volume "$RECEIVER_LOG:/log" "$IMAGE" run --config /receiver/Caddyfile --adapter caddyfile >/dev/null
    attempts=0
    until test "$(application_status receiver server /)" = "404"; do
        attempts=$((attempts + 1))
        test "$attempts" -lt 30 || return 1
        sleep 1
    done
}

# application_status <host> <certificate name or "none"> <path>: the status of a request from the runtime
# container to a merchant application, with that client certificate; 000 when the connection fails.
application_status() {
    runtime php -r '
        $tls = ["cafile" => "/run/platform/tls/ca.pem"];
        if ($argv[2] !== "none") {
            $tls += ["local_cert" => "/run/platform/tls/$argv[2].pem", "local_pk" => "/run/platform/tls/$argv[2].key"];
        }
        $context = stream_context_create(["ssl" => $tls, "http" => ["ignore_errors" => true, "timeout" => 3]]);
        @file_get_contents("https://$argv[1]:8443$argv[3]", false, $context);
        echo explode(" ", $http_response_header[0] ?? "- 000")[1];
    ' "$1" "$2" "$3"
}

# The proof that the receiver is a real test of mutual TLS: without a certificate there is no connection.
receiver_refuses_a_client_without_a_certificate() {
    test "$(application_status receiver none /)" = "000" && test "$(application_status receiver server /)" = "404"
}

# The image of the merchant application has the merchant SDK as its only platform package (architecture
# document, Appendix A.6 rule 1), and its process is not root.
merchant_image_has_no_platform_package() {
    docker run --rm "$MERCHANT_IMAGE" ls vendor/oxid-nova vendor/acme
    test "$(docker run --rm "$MERCHANT_IMAGE" ls vendor/oxid-nova)" = "merchant-sdk" \
        && test "$(docker run --rm "$MERCHANT_IMAGE" id -u)" != "0"
}

# merchant_sdk_registers: the command of the merchant SDK in the image of the merchant application, with the
# client of the operator (scope "plugins:write"). It reads the modules of the application from Composer.
merchant_sdk_registers() {
    docker run --rm --network nova-container-test_default --volume "$MERCHANT_TLS:/run/merchant/tls:ro" \
        --env "PLATFORM_API_URL=https://runtime-$ENGINE:8443" --env PLATFORM_CLIENT_ID=operator \
        --env PLATFORM_CLIENT_CERTIFICATE=/run/merchant/tls/operator.pem \
        --env PLATFORM_CLIENT_KEY=/run/merchant/tls/operator.key \
        --env PLATFORM_CA_CERTIFICATE=/run/merchant/tls/ca.pem \
        --env MERCHANT_BASE_URL=https://merchant-server:8443 \
        "$MERCHANT_IMAGE" vendor/bin/merchant-sdk platform:register
}

merchant_module_is_registered_one_time() {
    merchant_sdk_registers | tee "$LOG" && grep -q "^acme/state-log: registered " "$LOG" \
        && merchant_sdk_registers | tee "$LOG" && grep -q "^acme/state-log: unchanged " "$LOG"
}

# The operator creates the API client of the module, reads the signing key of its plugin and gives it to the
# merchant application as a file. The key is a secret: it goes into the file and not into the output of this
# script.
module_gets_its_client_and_its_signing_key() {
    MERCHANT_KEYS="$WORK/merchant-keys-$ENGINE-$TRANSPORT"
    mkdir -p "$MERCHANT_KEYS" && chmod 755 "$MERCHANT_KEYS"
    runtime vendor/bin/kernel client:create state-log /run/platform/tls/state-log.pem \
        --scope=plugins:read --scope=catalog:read --scope=customers:read --plugin=acme/state-log \
        && runtime vendor/bin/kernel plugin:signing-key acme/state-log | grep -E '^[0-9a-f]{64}$' \
            >"$MERCHANT_KEYS/acme.state-log.key" \
        && chmod 644 "$MERCHANT_KEYS/acme.state-log.key" \
        && test "$(wc -l <"$MERCHANT_KEYS/acme.state-log.key")" = "1" \
        && ! runtime vendor/bin/kernel plugin:signing-key acme/unknown >/dev/null 2>&1
}

# The merchant application in its own container with its own PostgreSQL database, as the host
# "merchant-server" in the network of the runtime. Its port for the test suites is on the host.
merchant_application_becomes_ready() {
    docker run --detach --name "$MERCHANT_DB" --network nova-container-test_default --network-alias merchant-db \
        --env POSTGRES_USER=merchant --env "POSTGRES_PASSWORD=$MERCHANT_DB_PASSWORD" --env POSTGRES_DB=merchant \
        postgres:16 >/dev/null
    attempts=0
    until docker exec "$MERCHANT_DB" pg_isready --username merchant --dbname merchant --host 127.0.0.1 \
        >/dev/null 2>&1; do
        attempts=$((attempts + 1))
        test "$attempts" -lt 60 || return 1
        sleep 1
    done
    docker run --detach --name "$MERCHANT" --network nova-container-test_default --network-alias merchant-server \
        --publish "127.0.0.1:${PORT_MERCHANT}:8443" --read-only --tmpfs /tmp \
        --security-opt no-new-privileges:true \
        --volume "$MERCHANT_TLS:/run/merchant/tls:ro" --volume "$MERCHANT_KEYS:/run/merchant/signing-keys:ro" \
        --env "PLATFORM_API_URL=https://runtime-$ENGINE:8443" --env PLATFORM_CLIENT_ID=state-log \
        --env PLATFORM_CLIENT_CERTIFICATE=/run/merchant/tls/state-log.pem \
        --env PLATFORM_CLIENT_KEY=/run/merchant/tls/state-log.key \
        --env PLATFORM_CA_CERTIFICATE=/run/merchant/tls/ca.pem \
        --env "MERCHANT_DATABASE_URL=postgresql://merchant:${MERCHANT_DB_PASSWORD}@merchant-db:5432/merchant" \
        --env MERCHANT_SIGNING_KEYS=/run/merchant/signing-keys \
        --env MERCHANT_TLS_CERTIFICATE=/run/merchant/tls/merchant-server.pem \
        --env MERCHANT_TLS_KEY=/run/merchant/tls/merchant-server.key \
        --env MERCHANT_TLS_CLIENT_CA=/run/merchant/tls/ca.pem \
        "$MERCHANT_IMAGE" >/dev/null
    attempts=0
    until test "$(docker inspect --format '{{.State.Health.Status}}' "$MERCHANT")" = "healthy"; do
        attempts=$((attempts + 1))
        test "$attempts" -lt 60 || return 1
        sleep 1
    done
}

# Mutual TLS of the merchant application: the platform gets an answer with its certificate, and a client
# without a certificate gets no connection.
merchant_application_refuses_a_client_without_a_certificate() {
    test "$(application_status merchant-server none /health)" = "000" \
        && test "$(application_status merchant-server server /health)" = "200"
}

# What the merchant application wrote for the reader of the proof: its start and each failure.
merchant_application_has_no_failure() {
    docker logs "$MERCHANT" >"$LOG" 2>&1
    ! grep -E "merchant-server (error|critical)|PHP (Fatal|Warning)|Uncaught" "$LOG"
}

operator_client_is_created() {
    runtime vendor/bin/kernel client:create operator /run/platform/tls/operator.pem \
        --scope=plugins:read --scope=plugins:write --scope=catalog:read --scope=customers:read
}

clients_are_created() {
    operator_client_is_created \
        && runtime vendor/bin/kernel client:create auditor /run/platform/tls/auditor.pem --scope=audit:read \
        && runtime vendor/bin/kernel client:create reader /run/platform/tls/reader.pem \
            --scope=plugins:read --scope=catalog:read --scope=customers:read --scope=orders:read \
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
        compose exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql --user=nova \
            --default-character-set=utf8mb4 --skip-column-names nova'
        return
    fi
    compose exec -T postgresql psql --username=nova --dbname=nova --tuples-only --no-align --set=ON_ERROR_STOP=1
}

bench_data_is_seeded() { sql <"tests/Benchmark/seed.$ENGINE.sql"; }

# The catalog has no write path yet: the script writes the rows that the container suite reads.
test_catalog_is_written() { sql <tests/Container/catalog.sql; }

catalog_bench_data_is_seeded() { sql <"tests/CatalogBenchmark/seed.$ENGINE.sql"; }

# No operation registers a user yet: the script writes the rows that the container suite reads.
test_users_are_written() { sql <tests/Container/users.sql; }

user_bench_data_is_seeded() { sql <"tests/UserBenchmark/seed.$ENGINE.sql"; }

# The module interface on the seeded users, in the runtime container: the script reads users by their
# e-mail address and registers users, and fails above a budget.
user_module_is_inside_its_budgets() { runtime php <tests/UserBenchmark/module-bench.php; }

# The suites changed the state of plugins. Each change is an event, and the workers took each one out of
# the place of its transport: the Messenger table (each row processed), or the outbox table (each row
# sent) and then the queue of the broker (empty). The workers can still be at work on the last events: the
# script waits for not more than 10 seconds (the queue lag of trigger T-1).
events_left_the_transport() {
    table="kernel_messages WHERE delivered_at IS"
    if [ "$TRANSPORT" = "amqp" ]; then table="kernel_outbox WHERE sent_at IS"; fi
    for attempt in 1 2 3 4 5 6 7 8 9 10; do
        waiting="$(echo "SELECT COUNT(*) FROM $table NULL;" | sql)"
        queued=0
        if [ "$TRANSPORT" = "amqp" ]; then
            queued="$(compose exec -T rabbitmq rabbitmqctl --quiet --no-table-headers list_queues messages \
                | tr -d '[:space:]')"
        fi
        if [ "$waiting" = "0" ] && [ "$queued" = "0" ]; then break; fi
        sleep 1
    done
    processed="$(echo "SELECT COUNT(*) FROM $table NOT NULL;" | sql)"
    other="kernel_outbox"
    if [ "$TRANSPORT" = "amqp" ]; then other="kernel_messages"; fi
    echo "events: $processed processed and $waiting waiting in the table of the transport, $queued in the broker"
    test "$processed" -gt 0 && test "$waiting" = "0" && test "$queued" = "0" \
        && test "$(echo "SELECT COUNT(*) FROM $other;" | sql)" = "0"
}

# worker_stops_without_an_error <relay|deliver>: each container of the worker ends with exit code 0, also a
# container that ended before the stop.
worker_stops_without_an_error() {
    containers="$(compose ps --all --quiet "$1-$ENGINE")"
    test -n "$containers" || return 1
    compose stop "$1-$ENGINE" || return 1
    for container in $containers; do
        test "$(docker inspect --format '{{.State.ExitCode}}' "$container")" = "0" || return 1
    done
}

# Development keys (requirements review after sprint 05, finding F-15): the key of a client and the key of
# the certificate authority are readable for the owner only. A container reads the key of the runtime and
# the key of a host certificate with another user.
key_files_have_the_modes_of_their_use() {
    modes="$(cd "$PLATFORM_CERTIFICATES" && stat -c '%a %n' ca.key operator.key auditor.key server.key rabbitmq.key)"
    echo "$modes"
    test "$modes" = "$(printf '600 ca.key\n600 operator.key\n600 auditor.key\n644 server.key\n644 rabbitmq.key')"
}

# The image holds no private key and no certificate of the deployment: they come in at run time.
image_holds_no_key() {
    found="$(docker run --rm --entrypoint sh "$IMAGE" -c \
        "find /app /etc/caddy /run -name '*.key' -o -name '*.pem' -o -name '*.p12' 2>/dev/null \
            | grep -v /vendor/ || true")"
    echo "key files in the image: ${found:-none}"
    test -z "$found"
}

# The broker has no listener without TLS, and the workers of each kind run two times.
broker_listens_with_tls_only() {
    runtime php -r '
        $isOpen = static fn (int $port): bool => @fsockopen("rabbitmq", $port, $code, $text, 2) !== false;
        exit(!$isOpen(5672) && $isOpen(5671) ? 0 : 1);
    '
}

two_workers_of_each_kind_run() {
    relays="$(compose ps --quiet --status running "relay-$ENGINE" | wc -l)"
    deliverers="$(compose ps --quiet --status running "deliver-$ENGINE" | wc -l)"
    echo "workers: $relays relay, $deliverers delivery"
    test "$relays" = "2" && test "$deliverers" = "2"
}

# Two relay workers do not send one event two times, and two delivery workers do not read one event two
# times: no plugin has two deliveries of one event. The check runs after the benchmark, whose plugins stay
# (the deliveries of an uninstalled plugin are removed; a done delivery is kept for 24 hours).
no_event_is_relayed_two_times() {
    deliveries="$(echo "SELECT COUNT(*) FROM kernel_deliveries;" | sql)"
    twice="$(echo "SELECT COUNT(*) FROM (SELECT event_id FROM kernel_deliveries GROUP BY event_id, plugin_id
        HAVING COUNT(*) > 1) AS repeated;" | sql)"
    echo "events: $deliveries deliveries, $twice of them two times for one plugin"
    test "$deliveries" -gt 0 && test "$twice" = "0"
}

# client_request <client> <token|status>: asks for a token of the client, from the host. "token" prints the
# access token; "status" prints the status of the token request.
client_request() {
    docker run --rm --network host --user "$(id -u):$(id -g)" --volume "$PLATFORM_CERTIFICATES:/certificates:ro" \
        oxid-nova/quality-tools:tools-3-php8.4 php -r '
            $request = curl_init("https://localhost:" . $argv[3] . "/v1/oauth/token");
            curl_setopt_array($request, [
                CURLOPT_CAINFO => "/certificates/ca.pem",
                CURLOPT_SSLCERT => "/certificates/$argv[1].pem",
                CURLOPT_SSLKEY => "/certificates/$argv[1].key",
                CURLOPT_POSTFIELDS => "grant_type=client_credentials&client_id=$argv[1]",
                CURLOPT_RETURNTRANSFER => true,
            ]);
            $body = json_decode((string) curl_exec($request), true);
            echo $argv[2] === "token" ? ($body["access_token"] ?? "") : curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        ' "$1" "$2" "$PLATFORM_PORT"
}

# plugin_list_status <client>: the status of "GET /v1/plugins" with the token in ACCESS_TOKEN.
plugin_list_status() {
    docker run --rm --network host --user "$(id -u):$(id -g)" --volume "$PLATFORM_CERTIFICATES:/certificates:ro" \
        --env ACCESS_TOKEN oxid-nova/quality-tools:tools-3-php8.4 php -r '
            $request = curl_init("https://localhost:" . $argv[2] . "/v1/plugins");
            curl_setopt_array($request, [
                CURLOPT_CAINFO => "/certificates/ca.pem",
                CURLOPT_SSLCERT => "/certificates/$argv[1].pem",
                CURLOPT_SSLKEY => "/certificates/$argv[1].key",
                CURLOPT_HTTPHEADER => ["Authorization: Bearer " . getenv("ACCESS_TOKEN")],
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($request);
            echo curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        ' "$1" "$PLATFORM_PORT"
}

# The operator manages a client in the running container: a token that the client has is refused after
# "client:disable", the client gets no new token, and the audit log has the changes.
operator_disables_a_client() {
    ACCESS_TOKEN="$(client_request reader token)"
    export ACCESS_TOKEN
    test -n "$ACCESS_TOKEN" && test "$(plugin_list_status reader)" = "200" \
        && runtime vendor/bin/kernel client:disable reader \
        && test "$(plugin_list_status reader)" = "401" \
        && test "$(client_request reader status)" = "401" && test "$(client_request operator status)" = "200" \
        && runtime vendor/bin/kernel client:revoke-tokens reader \
        && runtime vendor/bin/kernel audit:export >"$LOG.audit" \
        && test "$(grep -c '"client_id":"reader","token_id":null,"operation":"client:disable"' "$LOG.audit")" = "1" \
        && test "$(grep -c '"operation":"client:revoke-tokens"' "$LOG.audit")" = "1"
    result="$?"
    unset ACCESS_TOKEN
    return "$result"
}

# Rolling update and rollback (architecture document, section 15.2): the node of the previous release and a
# node of the new image work on one database; the new node is removed; then each container gets the new image.
previous_release_becomes_ready() {
    export PLATFORM_IMAGE="$PREVIOUS_IMAGE"
    compose up --detach --wait --wait-timeout 180
    started="$?"
    export PLATFORM_IMAGE="$IMAGE"
    test "$started" = "0" && operator_client_is_created
}

new_node_joins_the_previous_release() {
    second_node_becomes_ready \
        && docker logs "$NODE_B" 2>&1 | grep -E "[1-9][0-9]* migrations? applied"
}

new_node_is_removed() {
    docker rm --force --volumes "$NODE_B" >/dev/null
}

each_container_gets_the_new_image() {
    compose up --detach --wait --wait-timeout 180 \
        && test "$(docker inspect --format '{{.Config.Image}}' "$(compose ps --quiet "runtime-$ENGINE")")" = "$IMAGE" \
        && test "$(docker inspect --format '{{.Config.Image}}' "$(compose ps --quiet "deliver-$ENGINE")")" = "$IMAGE"
}

rolling_update() {
    select_transport doctrine
    RUN="$ENGINE, update from $PREVIOUS_RELEASE"
    echo "== $RUN"
    check "$RUN: runtime of the previous release becomes ready" previous_release_becomes_ready
    check "$RUN: previous release takes a plugin" phpunit_suite Upgrade --filter testPreviousReleaseTakesAPlugin
    check "$RUN: node of the new image joins and applies its migrations" new_node_joins_the_previous_release
    check "$RUN: both releases work on one database" phpunit_suite Upgrade --filter testBothReleasesWorkOnOneDatabase
    check "$RUN: rollback, the new node is removed" new_node_is_removed
    check "$RUN: previous release works after the rollback" \
        phpunit_suite Upgrade --filter testPreviousReleaseWorksAfterTheRollback
    check "$RUN: each container gets the new image" each_container_gets_the_new_image
    check "$RUN: new release works with the data of the previous one" \
        phpunit_suite Upgrade --filter testNewReleaseWorksWithTheDataOfThePreviousOne
    compose down --volumes --remove-orphans >/dev/null 2>&1
}

migrations_end_before_the_first_worker_starts() {
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    migrated="$(grep -n "migrations\{0,1\} applied" "$LOG" | head -n 1 | cut -d: -f1)"
    started="$(grep -n "worker started" "$LOG" | head -n 1 | cut -d: -f1)"
    test -n "$migrated" && test -n "$started" && test "$migrated" -lt "$started"
}

# The container runs with the default worker settings: two workers for each CPU core, a restart after each
# 500 requests. A run with the catalog and user benchmarks sends about 9,000 requests, so not more than
# twenty workers restart.
# A boot for each request would give thousands.
kernel_boots_one_time_for_each_worker_start() {
    workers="$(($(runtime nproc) * 2))"
    compose logs --no-color --no-log-prefix "runtime-$ENGINE" >"$LOG" 2>&1
    boots="$(grep -c "worker started" "$LOG")"
    echo "workers: $workers, kernel boots: $boots"
    test "$boots" -ge "$workers" && test "$boots" -le "$((workers + 20))"
}

stops_without_an_error() {
    container="$(compose ps --quiet "runtime-$ENGINE")"
    compose stop "runtime-$ENGINE" && test "$(docker inspect --format '{{.State.ExitCode}}' "$container")" = "0"
}

NO_DATABASE="mysql://nova:none@127.0.0.1:9/nova"
echo "Image: $IMAGE (previous release: $PREVIOUS_IMAGE)"
check "key files have the modes of their use" key_files_have_the_modes_of_their_use
check "image holds no key and no certificate" image_holds_no_key
check "process user is not root" runs_as_platform_user
check "merchant application has the merchant SDK as its only platform package" merchant_image_has_no_platform_package
check "no mutual TLS and no override: the start stops" start_fails "needs mutual TLS" --env "DATABASE_URL=$NO_DATABASE"
check "no instance ID: the start stops before the migrations" \
    start_fails "PLATFORM_INSTANCE_ID" --env PLATFORM_DEV_API_WITHOUT_MTLS=1 --env "DATABASE_URL=$NO_DATABASE"
check "no secret key: the start stops before the migrations" \
    start_fails "PLATFORM_SECRET_KEY" --env PLATFORM_DEV_API_WITHOUT_MTLS=1 \
    --env PLATFORM_INSTANCE_ID=container-test --env "DATABASE_URL=$NO_DATABASE"
check "unsupported transport: the start stops before the migrations" \
    development_start_fails "UnsupportedTransport" --env "DATABASE_URL=$NO_DATABASE" \
    --env MESSENGER_TRANSPORT_DSN=redis://cache:6379
check "no database: the start stops before the web server" \
    development_start_fails "kernel:migrate" --env "DATABASE_URL=$NO_DATABASE"
check "unsupported engine: the start stops before the web server" \
    development_start_fails "UnsupportedDatabase" --env "DATABASE_URL=mariadb://nova:none@127.0.0.1:9/nova"

for ENGINE in $ENGINES; do
    DATABASE="$ENGINE"
    rolling_update
    for TRANSPORT in $TRANSPORTS; do
        select_transport "$TRANSPORT"
        RUN="$ENGINE, $TRANSPORT"
        echo "== $RUN"
        # WORKERS holds separate options: no quotes.
        check "$RUN: runtime becomes ready" compose up --detach --wait --wait-timeout 180 $WORKERS
        check "$RUN: operator creates the clients" clients_are_created
        check "$RUN: second node becomes ready" second_node_becomes_ready
        if [ "$TRANSPORT" = "amqp" ]; then
            check "$RUN: broker listens with TLS only" broker_listens_with_tls_only
            check "$RUN: two relay workers and two delivery workers run" two_workers_of_each_kind_run
        fi
        check "$RUN: root file system is read-only" root_file_system_is_read_only
        check "$RUN: health listener serves health only" health_listener_serves_health_only
        check "$RUN: health listener is closed for the network" health_listener_is_closed_for_the_network
        check "$RUN: event receiver of the benchmark becomes ready" receiver_starts
        check "$RUN: event receiver refuses a client without a certificate" \
            receiver_refuses_a_client_without_a_certificate
        check "$RUN: test catalog is written" test_catalog_is_written
        check "$RUN: test users are written" test_users_are_written
        check "$RUN: container suite" phpunit_suite Container
        check "$RUN: merchant SDK registers the module; a second run changes nothing" \
            merchant_module_is_registered_one_time
        check "$RUN: operator creates the client of the module and reads its signing key one time" \
            module_gets_its_client_and_its_signing_key
        check "$RUN: merchant application becomes ready" merchant_application_becomes_ready
        check "$RUN: merchant application refuses a client without a certificate" \
            merchant_application_refuses_a_client_without_a_certificate
        check "$RUN: delivery suite" phpunit_suite Delivery
        check "$RUN: merchant application wrote no failure" merchant_application_has_no_failure
        check "$RUN: events of the state changes left the transport" events_left_the_transport
        check "$RUN: 10,000 clients, 1,000 plugins and 100,000 events for the benchmark" bench_data_is_seeded
        check "$RUN: benchmark" phpunit_suite Benchmark
        # The read of the catalog does not use the event bus: one run for each engine.
        if [ "$TRANSPORT" = "doctrine" ]; then
            check "$RUN: 2,000,000 products and 20,000 categories for the benchmark" catalog_bench_data_is_seeded
            check "$RUN: catalog benchmark" phpunit_suite CatalogBenchmark
            check "$RUN: 5,000,000 users, 10,000,000 addresses and 1,000 groups for the benchmark" \
                user_bench_data_is_seeded
            check "$RUN: user benchmark" phpunit_suite UserBenchmark
            check "$RUN: user module is inside its budgets" user_module_is_inside_its_budgets
        fi
        if [ "$TRANSPORT" = "amqp" ]; then
            check "$RUN: no event has two deliveries for one plugin" no_event_is_relayed_two_times
        fi
        check "$RUN: operator disables a client; the audit log has the changes" operator_disables_a_client
        check "$RUN: migrations end before the first worker starts" migrations_end_before_the_first_worker_starts
        check "$RUN: kernel boots one time for each worker start" kernel_boots_one_time_for_each_worker_start
        check "$RUN: development override keeps authentication" override_starts_without_mtls_and_keeps_authentication
        if [ "$TRANSPORT" = "amqp" ]; then
            check "$RUN: relay worker stops without an error" worker_stops_without_an_error relay
        fi
        check "$RUN: delivery worker stops without an error" worker_stops_without_an_error deliver
        check "$RUN: graceful stop" stops_without_an_error
        docker rm --force --volumes "$NODE_B" "$RECEIVER" "$MERCHANT" "$MERCHANT_DB" >/dev/null 2>&1 || true
        compose down --volumes --remove-orphans >/dev/null 2>&1
    done
done

if [ -n "$FAILED" ]; then
    echo "Status: CONTAINER FAILED ($(echo "$FAILED" | sed 's/^ //'))"
    exit 1
fi
echo "Status: CONTAINER OK"
