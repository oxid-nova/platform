# oxid-nova/platform

The platform runtime image: the thin composer.json that names the kernel and the domain packages, the build file and the deployment templates.

## The runtime image

```sh
./bin/build-image.sh                  # builds oxid-nova/platform:<kernel>-d<domain>; prints the image name
./bin/container-test.sh               # builds the image and tests the container on MySQL and on PostgreSQL,
                                      # together with the example merchant application;
                                      # must end with "Status: CONTAINER OK"
./bin/container-test.sh postgresql    # one engine: mysql or postgresql
MERCHANT_SERVER_CONTEXT=../merchant-server ./bin/container-test.sh    # with a local merchant application
```

The container test builds a second image: the example merchant application `oxid-nova/merchant-server`
(tier 3; the release that `MERCHANT_SERVER_REF` in the script names). It runs in its own container with its
own PostgreSQL database and uses the merchant SDK only. The test registers its module with
`vendor/bin/merchant-sdk platform:register`, gives it an API client and its signing key, and then proves
through the log of the application that the events arrive signed and in order, and that the module can
call the public API.

The image tag names the kernel version and the version of the domain packages in `composer.lock`. An upgrade
is a new image tag. `bin/build-image.sh` builds the base image `kernel-base` from the `docker` folder of the
kernel at the commit that `composer.lock` names; set `KERNEL_DOCKER_CONTEXT=../kernel/docker` to try a base
image that is not committed.

Run it for development (not for production: see the comment in `deploy/compose.yaml`):

```sh
./bin/dev-certificates.sh deploy/certificates operator    # development CA, runtime and client certificates
cp deploy/.env.dist deploy/.env                           # then set each value; deploy/.env is ignored by git
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql up --wait
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql exec runtime-mysql \
    vendor/bin/kernel client:create operator /run/platform/tls/operator.pem --scope=plugins:read --scope=plugins:write
```

The profile `postgresql` starts the runtime with PostgreSQL (the service is then `runtime-postgresql`).
The API listens on `https://localhost:8443` with mutual TLS. Use the host name `localhost`, not `127.0.0.1`:
the web server refuses a request whose host is not in the TLS handshake.

```sh
TLS="--cacert deploy/certificates/ca.pem --cert deploy/certificates/operator.pem --key deploy/certificates/operator.key"
curl $TLS https://localhost:8443/v1/health
curl $TLS -d grant_type=client_credentials -d client_id=operator https://localhost:8443/v1/oauth/token
curl $TLS -H "Authorization: Bearer <access_token>" https://localhost:8443/v1/plugins
```

A plugin is enabled, disabled and uninstalled on the live system, with no restart:

```sh
curl $TLS -H "Authorization: Bearer <access_token>" -X POST https://localhost:8443/v1/plugins/<id>/enable
curl $TLS -H "Authorization: Bearer <access_token>" -X POST https://localhost:8443/v1/plugins/<id>/disable
curl $TLS -H "Authorization: Bearer <access_token>" -X DELETE https://localhost:8443/v1/plugins/<id>
```

The client of a merchant module is created with `client:create … --plugin=<plugin name>`. It gets a token, and
its tokens are valid, only while the plugin is enabled. Uninstall removes the client.

Each state change of a plugin records the event `plugin.state_changed@1` in the transaction of the change.
The default transport of the event bus is the database of the runtime. For RabbitMQ set
`MESSENGER_TRANSPORT_DSN` and `PLATFORM_AMQP_PASSWORD` in `deploy/.env` and add the profile of the broker and
the relay worker (the same image with the start command `vendor/bin/kernel outbox:relay`):

```sh
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql --profile amqp-mysql up --wait
curl $TLS https://localhost:8443/v1/health    # "queue": transport, lag_seconds, rate_per_minute
```

**Delivery of the events.** The delivery worker (the same image with the start command
`vendor/bin/kernel events:deliver`, service `deliver-mysql` or `deliver-postgresql`) sends each event to each
enabled plugin that subscribes to it: a signed HTTPS POST to `base_url` + `events_endpoint` of the plugin. It
runs with each transport. A plugin names the path at its registration, and its events in the manifest:

```sh
curl $TLS -H "Authorization: Bearer <access_token>" -H "Content-Type: application/json" \
    -d '{"name": "acme/erp", "version": "1.0.0", "base_url": "https://merchant.internal:8443",
         "events_endpoint": "/events", "manifest": {"api": "v1", "events": ["plugin.state_changed@1"]}}' \
    https://localhost:8443/v1/plugins
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql exec runtime-mysql \
    vendor/bin/kernel plugin:signing-key acme/erp    # a new signing key; it is shown one time
curl $TLS https://localhost:8443/v1/health           # "delivery": lag_seconds, dead_events
```

The merchant application checks the header `X-Platform-Signature` of each request: `sha256=` and the
HMAC-SHA256 of the body with the signing key. The platform presents the certificate of the runtime as client
certificate, and accepts a server certificate that `PLATFORM_TLS_CLIENT_CA` signed. The certificate of the
runtime must therefore permit the use as a client certificate (extended key usage `clientAuth`), and
`base_url` must start with `https://`. `./bin/dev-certificates.sh <folder> host:<name>` makes a development
server certificate for a merchant application with that host name. A merchant application in PHP uses
`oxid-nova/merchant-sdk` for the check of the signature. The README of the kernel has the rules
for retries, dead events (`events:dead`, `events:retry`) and the plugin states.

The container runs as user 10001 with a read-only root file system. It applies the migrations before the web
server starts; a failed migration stops the start. Without the TLS files it does not start.

| Variable of the image | Default | Meaning |
| --------------------- | ------- | ------- |
| `DATABASE_URL` | none, required | `mysql://…` (MySQL 8.4 or later) or `postgresql://…` (PostgreSQL 16 or later) |
| `PLATFORM_INSTANCE_ID` | none, required | Identifier of the installation, 1 to 64 characters of letters, digits, `.`, `_`, `-`; the `source` of each event |
| `PLATFORM_SECRET_KEY` | none, required | 64 hexadecimal characters in lower case (`openssl rand -hex 32`). The signing keys of the plugins are encrypted with it. A secret; the same value for each container of the installation; do not change it |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default` | Transport of the event bus: the database of the runtime, or `amqp://…` / `amqps://…` for RabbitMQ |
| `PLATFORM_TLS_CERTIFICATE`, `PLATFORM_TLS_KEY` | none, required | Certificate and key of the runtime (files); also the client certificate of the delivery worker |
| `PLATFORM_TLS_CLIENT_CA` | none, required | Certificate authority that signs the client certificates, and the server certificates of the merchant applications (file) |
| `PLATFORM_TOKEN_LIFETIME` | `3600` | Seconds until an access token expires |
| `PLATFORM_DEV_API_WITHOUT_MTLS` | not set | `1`: start without the TLS files, API on plain HTTP port 8080. Development only; only operations without security answer |
| `FRANKENPHP_LOOP_MAX` | `500` | A worker restarts after this number of requests |
| `PHP_MEMORY_LIMIT` | `256M` | Memory limit of each worker |
| `PLATFORM_WORKER_COUNT` | `0` | Number of workers; `0` = two for each CPU core |

The three worker values and the token lifetime are provisional.

## Upgrade and rollback

The procedure of the architecture document, section 15.2, for an installation with more than one runtime
container. `bin/container-test.sh` proves it for each release with the release before it (`PREVIOUS_RELEASE`).

1. Read the changelog of the new release (`CHANGELOG.md` here and in `oxid-nova/kernel`).
2. Change the image tag (`PLATFORM_IMAGE`) and start **one** container with the new image. It applies the
   migrations at its start, before its web server answers. The containers of the release before continue to
   answer: a migration does not remove or rename what that release reads or writes.
3. Wait until the health check of the new container shows "healthy". Then replace each other runtime
   container and each worker container (`events:deliver`, `outbox:relay`).
4. Make sure that `GET /v1/health` shows "healthy" on each container.

Rollback: if the health check of the new container fails, or the error rate increases, remove the containers
with the new image and set the tag of the release before. The database stays as it is: the release before
works with the migrated database. Do not go back more than one release.

While a container of the release before runs, do not use a command that is new in the release: that
container does not know its effect. Example: release 0.5 accepts a client that `client:disable` of release
0.6 disabled.

Limits of the proof: one release back, the database transport, no load during the update.

## Development

Docker is the only tool that the host needs.

```sh
./bin/pre-commit-check.sh --full          # all gates; must end with "Status: COMMITABLE" before every commit
./bin/pre-commit-check.sh --gate=unit     # one gate: phpcs, phpstan, phpmd, suppressions, dead-code,
                                          # boundaries, gitleaks, unit, integration
```

The engineering rules are in `docs/_engeneering_requirements.md` of the repository `oxid-nova/docs`.
