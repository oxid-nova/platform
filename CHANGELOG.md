# Changelog

All changes of `oxid-nova/platform` that ship. Versions follow semantic versioning.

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
