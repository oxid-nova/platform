# Changelog

All changes of `oxid-nova/platform` that ship. Versions follow semantic versioning.

## 0.8.0 — unreleased

The runtime image has the second domain module: users (`oxid-nova/domain-user` 0.2.0) next to the catalog
(`oxid-nova/domain-catalog` 0.2.0), on kernel 0.8.0. The image is `oxid-nova/platform:0.8.0-d0.2.0`.

- **New:** `GET /v1/customers/{customerId}` (scope `customers:read`). No operation creates a user yet: the
  storefront API is a later sprint.
- **Changed:** the kernel checks the path and query parameters of a request against the contract. A parameter
  that the contract refuses is a 400 that names it. `GET /v1/audit-log` answers 400, not 422, for a `limit`,
  `since` or `cursor` that is not valid.
- Seven new tables `user_*`. A node of 0.7.0 does not read them: rolling update and rollback work.
- Container tests of the operation against the contract and through the merchant application
  (`merchant-server` 0.3.0 reads a customer with the SDK).
- `UserReadBench` on 5,000,000 users, 10,000,000 addresses and 1,000 groups (`tests/UserBenchmark`, one run for
  each engine). Budgets, provisional: one customer by ID p95 20 ms through the API; in the database a user by
  e-mail address p95 5 ms and a registration with its Argon2id hash p95 250 ms (`module-bench.php`, measured
  in the runtime container).
- `PREVIOUS_RELEASE` of the container test is 0.7.0.

## 0.7.0 — 2026-12-21

The runtime image has the first domain module: the catalog (`oxid-nova/domain-catalog` 0.1.0) on kernel 0.7.0.
The image is `oxid-nova/platform:0.7.0-d0.1.0`, and `GET /v1/health` names `domain_version`.

- **New:** `GET /v1/products`, `GET /v1/products/{sku}` and `GET /v1/categories` (scope `catalog:read`).
  The catalog has no write path yet: the bulk import is the next sprint.
- Seven new tables `catalog_*`. A node of 0.6.0 does not read them: rolling update and rollback work.
- Container tests of the three operations against the contract, on two nodes, and through the merchant
  application (`merchant-server` 0.2.0 reads a product with the SDK).
- `CatalogReadBench` on 2,000,000 products and 20,000 categories (`tests/CatalogBenchmark`, one run for each
  engine). Budgets, provisional: one product by SKU p95 20 ms; a page of 100 products p95 50 ms.
- `PREVIOUS_RELEASE` of the container test is 0.6.0.

## 0.6.0 — 2026-12-18

The runtime image has kernel 0.6.0 (hardening: client management, audit export, cleanup, idempotent state
changes, disable guard, request body limit of 1 MiB). See the changelog of `oxid-nova/kernel`.

- **Changed:** the development broker of `deploy/compose.yaml` listens with TLS only (port 5671,
  `deploy/rabbitmq/rabbitmq.conf`). The transport address is
  `amqps://nova:<password>@rabbitmq:5671/%2f?cacert=/run/platform/tls/ca.pem`, and the certificates need
  `host:rabbitmq` (`./bin/dev-certificates.sh deploy/certificates operator host:rabbitmq`). The relay worker
  gets the certificate folder.
- **Changed:** `bin/dev-certificates.sh` makes the key of a client certificate readable for the owner only
  (before: for each user). The key of the runtime and the key of a host certificate stay readable for the
  container user.
- `bin/build-image.sh <release tag>` builds the image of a release.
- `bin/container-test.sh` proves the rolling update and the rollback with the release before
  (`PREVIOUS_RELEASE`), runs two relay workers and two delivery workers with RabbitMQ, and checks the request
  body limit, one effect for two equal requests, the disable guard, the audit export and the client commands.
- Each benchmark writes its result into `build/benchmarks`. With `BENCHMARK_COMPARE=1` (CI) a result of more
  than 125 % of the recorded value in `tests/Benchmark/recorded` fails; a result above the budget fails always.
- README: the upgrade and rollback procedure.

## 0.5.1 — 2026-12-18

No change of the runtime image. The container tests prove the platform together with a tier-3 application.

- `bin/container-test.sh` builds the example merchant application `oxid-nova/merchant-server` (release
  `MERCHANT_SERVER_REF` of the script; `MERCHANT_SERVER_CONTEXT=../merchant-server` for a local folder) and
  runs it in its own container with its own PostgreSQL database. The merchant SDK registers the module
  `acme/state-log` (`vendor/bin/merchant-sdk platform:register`, a second run changes nothing).
- The suite `Delivery` tests registration, delivery, signature check and an API call of the module through
  the log of the merchant application, and the uninstall of the module.
- The event receiver `tests/Support/receiver` stays for the benchmark only (it accepts each event at once);
  its path `/verified` is removed.

## 0.5.0 — 2026-12-18

- Kernel 0.5.0: delivery of the events to the merchant applications, as a signed HTTPS POST with the
  certificate of the runtime as client certificate, on each transport.
- **New required variable `PLATFORM_SECRET_KEY`** in `deploy/.env` (64 hexadecimal characters in lower case,
  `openssl rand -hex 32`). The runtime does not start without it.
- `deploy/compose.yaml`: the new services `deliver-mysql` and `deliver-postgresql` (the runtime image with the
  start command `vendor/bin/kernel events:deliver`) start with the profile of their engine. **An installation
  must run the delivery worker**, also with the database transport.
- `bin/dev-certificates.sh`: the certificate of the runtime is also a client certificate (extended key usage
  `clientAuth`). **A runtime certificate without that usage cannot deliver events** to a merchant application
  that checks it. A name of the form `host:<name>` makes a server certificate for a merchant application.
- `bin/container-test.sh` starts a merchant application for the tests, which accepts a connection only with a
  certificate of the certificate authority. New checks: no secret key, the signing key is shown one time, the
  events left the transport, the delivery worker stops without an error. New PHPUnit suite `Delivery`.
- Container tests: a plugin gets its events signed and in order; a disabled plugin gets its kept events after
  the enable; a registration with events and no path, with an unknown event, or with `http://` answers 422;
  `delivery` in `GET /v1/health`; the queue lag goes back to 0 on each transport.
- Benchmark `DeliveryLagBench`: 300 events in one minute to 10 subscribed plugins; 95 of 100 requests have a
  delivery lag of not more than 10 seconds (start value of trigger T-1, provisional). `OutboxThroughputBench`
  now judges the queue lag on both transports.

## 0.4.0 — 2026-12-17

- Kernel 0.4.0: event bus with outbox, the first event `plugin.state_changed@1`, queue metrics in
  `GET /v1/health`, the RabbitMQ transport with the relay worker.
- **New required variable `PLATFORM_INSTANCE_ID`** in `deploy/.env`. The runtime does not start without it.
- `deploy/compose.yaml`: the profiles `amqp-mysql` and `amqp-postgresql` start RabbitMQ 4 and the relay worker
  (the runtime image with the start command `vendor/bin/kernel outbox:relay`). New variables
  `MESSENGER_TRANSPORT_DSN`, `PLATFORM_AMQP_PASSWORD` and `PLATFORM_TOKEN_LIFETIME`.
- `bin/container-test.sh` runs each engine with the database transport and with RabbitMQ, and reads the events
  from the transport. New start checks: no instance ID, unsupported transport.
- Container tests: the queue metrics on both transports; two nodes cannot uninstall the two last handlers of a
  closed hook at the same time; a plugin name of more than 190 characters answers 422.
- Benchmark `OutboxThroughputBench`: 300 events in not more than 60 seconds; with RabbitMQ a queue lag of not
  more than 10 seconds (start values of the triggers T-1 and T-2, provisional). The benchmark data holds
  100,000 events in the table of each transport.
- `.env.dist` and `deploy/.env.dist` name every variable; a test compares them with their readers.
- The package uses the tools image `tools-3`.

## 0.3.0 — 2026-12-17

- Kernel 0.3.0: enable, disable and uninstall of a plugin on a live system; the credentials of a merchant
  module follow the state of its plugin.
- Container tests: a second platform node on the same database. The lifecycle flow runs through both nodes:
  a change through one node is effective at the other node with its next request; two nodes that enable a
  plugin at the same time make one change (200 and 409).
- Benchmark `AuthOverheadBench`: the registry now also holds 1,000 enabled plugins, and the caller is the client
  of a plugin. The budget stays 5 ms.

## 0.2.0 — 2026-12-17

- Kernel 0.2.0: mutual TLS, access tokens, scopes, plugin registry, audit log.
- `bin/dev-certificates.sh`: makes a development certificate authority, the certificate of the runtime and
  client certificates. Development and tests only.
- `deploy/compose.yaml`: the API is on port 8443 with mutual TLS; the certificate folder is mounted read-only.
  New variable `PLATFORM_CERTIFICATES`.
- Container tests: TLS handshake refusals, the API flow with real certificates, the health listener, the
  development override, a request header that tries to give the fingerprint of another client.
- Benchmark `AuthOverheadBench`: authentication adds not more than 5 ms at the 95th percentile, with 10,000
  clients in the registry (provisional budget).

## 0.1.0 — 2026-12-16

- `composer.json` requires `oxid-nova/kernel`. No domain package yet.
- `Dockerfile`: the runtime image, built on the image `kernel-base` of the kernel. The packages are installed
  and the service container is compiled at build time.
- `bin/build-image.sh`: builds the base image and the runtime image `oxid-nova/platform:<kernel>-d<domain>`.
  A runtime without a domain package has the domain part `d0` (provisional).
- `deploy/compose.yaml`: development deployment with one profile for MySQL and one for PostgreSQL. Read-only
  root file system, readiness check, graceful shutdown.
- `bin/container-test.sh`: tests the running container on both engines (PHPUnit suites `Container` and
  `Benchmark`, and checks of the user, the file system, the start order, the worker restarts and the stop).
- Benchmark `KernelOverheadBench`: p95 of `GET /v1/health` not more than 20 ms (provisional budget).
- CI workflow `Container`: runs `bin/container-test.sh`. The image is not pushed to a registry.
