# oxid-nova/platform

The platform runtime image: the thin composer.json that names the kernel and the domain packages, the build file and the deployment templates.

## The runtime image

```sh
./bin/build-image.sh                  # builds oxid-nova/platform:<kernel>-d<domain>; prints the image name
./bin/container-test.sh               # builds the image and tests the container on MySQL and on PostgreSQL;
                                      # must end with "Status: CONTAINER OK"
./bin/container-test.sh postgresql    # one engine: mysql or postgresql
```

The image tag names the kernel version and the version of the domain packages in `composer.lock`. An upgrade
is a new image tag. `bin/build-image.sh` builds the base image `kernel-base` from the `docker` folder of the
kernel at the commit that `composer.lock` names; set `KERNEL_DOCKER_CONTEXT=../kernel/docker` to try a base
image that is not committed.

Run it for development (not for production: see the comment in `deploy/compose.yaml`):

```sh
cp deploy/.env.dist deploy/.env       # then set each value; deploy/.env is ignored by git
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql up --wait
curl http://127.0.0.1:8080/v1/health
docker compose --env-file deploy/.env --file deploy/compose.yaml --profile mysql down
```

The profile `postgresql` starts the runtime with PostgreSQL. The container runs as user 10001 with a read-only
root file system. It applies the migrations before the web server starts; a failed migration stops the start.

| Variable of the image | Default | Meaning |
| --------------------- | ------- | ------- |
| `DATABASE_URL` | none, required | `mysql://…` (MySQL 8.4 or later) or `postgresql://…` (PostgreSQL 16 or later) |
| `FRANKENPHP_LOOP_MAX` | `500` | A worker restarts after this number of requests |
| `PHP_MEMORY_LIMIT` | `256M` | Memory limit of each worker |
| `PLATFORM_WORKER_COUNT` | `0` | Number of workers; `0` = two for each CPU core |

The three worker values are provisional until the load test.

## Development

Docker is the only tool that the host needs.

```sh
./bin/pre-commit-check.sh --full          # all gates; must end with "Status: COMMITABLE" before every commit
./bin/pre-commit-check.sh --gate=unit     # one gate: phpcs, phpstan, phpmd, suppressions, dead-code,
                                          # boundaries, gitleaks, unit, integration
```

The engineering rules are in `docs/_engeneering_requirements.md` of the repository `oxid-nova/docs`.
