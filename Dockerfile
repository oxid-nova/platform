# syntax=docker/dockerfile:1
# The platform runtime image (architecture, section 8.1): the kernel base image plus the packages that
# composer.lock of this package names. Build it with bin/build-image.sh, which also builds the base image.
ARG KERNEL_BASE
FROM ${KERNEL_BASE}

COPY --chown=platform:platform composer.json composer.lock ./

# The image is immutable: the packages are installed and the service container is compiled here, not at start.
# The container compiles without a database; it reads DATABASE_URL at run time.
RUN --mount=type=secret,id=composer_auth,env=COMPOSER_AUTH,uid=10001 \
    composer install --no-dev --no-progress --classmap-authoritative \
    && composer clear-cache \
    && vendor/bin/kernel cache:warmup
