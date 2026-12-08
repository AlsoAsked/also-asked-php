# The PHP CI image (plan section 3): an official Docker Library image pinned by digest, with ext-sockets, ext-intl
# (for the tools), git, unzip and Python 3 for the conformance mock server. ci/run.sh passes the pinned base image.
# The apt-get and docker-php-ext-install layer isn't covered by the digest pin, so jobs using this image hold no secrets.
ARG PHP_IMAGE
ARG COMPOSER_IMAGE=public.ecr.aws/docker/library/composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365

FROM ${COMPOSER_IMAGE} AS composer

FROM ${PHP_IMAGE}

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip python3 libicu-dev libonig-dev; \
    docker-php-ext-install -j"$(nproc)" intl sockets mbstring; \
    rm -rf /var/lib/apt/lists/*; \
    git config --system --add safe.directory '*'; \
    php -m | grep -qx intl; \
    php -m | grep -qx sockets; \
    php -m | grep -qx mbstring

ARG WITH_PCOV=0
# pcov, for the coverage image only. pcov 1.0.12 is its last release; if it fails to build on a new PHP, build Xdebug 3.5
# here instead and run the tests with XDEBUG_MODE=coverage (plan section 3).
RUN set -eux; \
    if [ "$WITH_PCOV" = 1 ]; then \
      pecl install pcov; \
      docker-php-ext-enable pcov; \
      php -m | grep -qx pcov; \
    fi

COPY --from=composer /usr/bin/composer /usr/bin/composer
