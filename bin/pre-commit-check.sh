#!/usr/bin/env sh
# The quality gate of this package. It runs the shared gate of oxid-nova/quality inside the tools image,
# so that every developer and CI use the same PHP, Composer and gitleaks.
#
#   ./bin/pre-commit-check.sh --full          all gates; ends with "Status: COMMITABLE"
#   ./bin/pre-commit-check.sh --gate=phpcs    one gate
#
# This file is the same in every oxid-nova package. Change it in oxid-nova/quality (template/bin), not here.
set -eu

TOOLS_REF="tools-3"
PHP_VERSION="${PHP_VERSION:-8.4}"
IMAGE="oxid-nova/quality-tools:${TOOLS_REF}-php${PHP_VERSION}"
GATE="${GATE:-vendor/bin/pre-commit-check}"

PACKAGE_ROOT="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
WORKSPACE="$(dirname "$PACKAGE_ROOT")"

if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    docker build --build-arg "PHP_VERSION=${PHP_VERSION}" --tag "$IMAGE" \
        "https://github.com/oxid-nova/quality.git#${TOOLS_REF}:docker"
fi

# The workspace (the parent folder) is mounted, so that Composer path repositories to sibling packages resolve.
exec docker run --rm --network host --user "$(id -u):$(id -g)" \
    --env DATABASE_URL --env AMQP_URL --env COMPOSER --env COMPOSER_AUTH \
    --volume "${WORKSPACE}:/workspace" --workdir "/workspace/$(basename "$PACKAGE_ROOT")" \
    "$IMAGE" sh -c 'composer install --quiet && exec "$0" "$@"' "$GATE" "$@"
