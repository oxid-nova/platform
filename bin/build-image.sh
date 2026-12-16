#!/usr/bin/env sh
# Builds the platform runtime image from composer.json and composer.lock of this package.
#
#   ./bin/build-image.sh       the last line of the output is the image name: oxid-nova/platform:<kernel>-d<domain>
#
# The image tag names the kernel version and the version of the domain packages in composer.lock. A runtime
# without a domain package has the domain part "d0" (provisional, sprint 03).
# The base image is built from the "docker" folder of the kernel at the commit that composer.lock names.
# Set KERNEL_DOCKER_CONTEXT to a local folder (../kernel/docker) to try a base image that is not committed.
# COMPOSER_AUTH, when it is set, is given to the build as a secret; it is not stored in the image.
set -eu

cd "$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"

# "true" in place of the gate: the wrapper builds the tools image if it is missing and installs the packages.
GATE=true ./bin/pre-commit-check.sh >&2

lock_value() {
    docker run --rm --user "$(id -u):$(id -g)" --volume "$PWD:/package:ro" --workdir /package \
        oxid-nova/quality-tools:tools-2-php8.4 php -r '
            $packages = json_decode((string) file_get_contents("composer.lock"), true)["packages"];
            $versions = array_column($packages, "version", "name");
            $domain = array_unique(array_filter(
                $versions,
                static fn (string $name): bool => str_starts_with($name, "oxid-nova/domain-"),
                ARRAY_FILTER_USE_KEY,
            ));
            if (count($domain) > 1) {
                fwrite(STDERR, "The domain packages in composer.lock do not have one version.\n");
                exit(1);
            }
            $kernel = $versions["oxid-nova/kernel"];
            echo match ($argv[1]) {
                "kernel" => $kernel,
                "reference" => array_column($packages, "source", "name")["oxid-nova/kernel"]["reference"],
                "tag" => $kernel . "-d" . (array_values($domain)[0] ?? "0"),
            };
        ' "$1"
}

KERNEL_BASE="oxid-nova/kernel-base:$(lock_value kernel)"
IMAGE="oxid-nova/platform:$(lock_value tag)"
CONTEXT="${KERNEL_DOCKER_CONTEXT:-https://github.com/oxid-nova/kernel.git#$(lock_value reference):docker}"

docker build --tag "$KERNEL_BASE" "$CONTEXT" >&2

if [ -n "${COMPOSER_AUTH:-}" ]; then
    set -- --secret id=composer_auth,env=COMPOSER_AUTH
fi
docker build "$@" --build-arg "KERNEL_BASE=${KERNEL_BASE}" --tag "$IMAGE" . >&2

echo "$IMAGE"
