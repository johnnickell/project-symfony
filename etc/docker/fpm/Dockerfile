# Git 2.56.1 fixes the November 2026 Git security advisories. Debian's older
# packages are still affected; build the verified upstream release on the same
# base as the runtime so its HTTPS helper uses compatible shared libraries.
FROM php:8.5.14-fpm-bookworm@sha256:8d7da055fe7a7992630ce226c5b8845000a465c602a5170cbe0064345a9109d1 AS git-build
RUN apt-get update \
    && apt-get install --no-install-recommends --yes \
        build-essential ca-certificates curl libcurl4-openssl-dev libexpat1-dev \
        libpcre2-dev libssl-dev perl xz-utils zlib1g-dev \
    && curl --fail --silent --show-error --location \
        https://www.kernel.org/pub/software/scm/git/git-2.56.1.tar.xz --output /tmp/git.tar.xz \
    && echo 'f0b0bf89264b9bd2e1c640363e7529643989da76281600473c50745cd34a607f  /tmp/git.tar.xz' | sha256sum --check --strict \
    && tar --extract --xz --file /tmp/git.tar.xz --directory /tmp \
    && make -C /tmp/git-2.56.1 -j2 prefix=/usr/local \
        NO_RUST=YesPlease NO_GETTEXT=YesPlease NO_TCLTK=YesPlease USE_LIBPCRE2=YesPlease all \
    && make -C /tmp/git-2.56.1 prefix=/usr/local \
        NO_RUST=YesPlease NO_GETTEXT=YesPlease NO_TCLTK=YesPlease USE_LIBPCRE2=YesPlease \
        DESTDIR=/opt/git install

FROM php:8.5.14-fpm-bookworm@sha256:8d7da055fe7a7992630ce226c5b8845000a465c602a5170cbe0064345a9109d1

COPY --from=git-build /opt/git/usr/local/ /usr/local/

RUN php -r 'if (PHP_VERSION !== "8.5.14") { fwrite(STDERR, "Expected pinned PHP 8.5.14; refusing this base image\n"); exit(1); }'

WORKDIR /app

ENV XDEBUG_MODE=coverage \
    COMPOSER_CACHE_DIR=/app/var/cache/composer \
    COMPOSER_ROOT_VERSION=dev-develop

RUN apt-get update \
    && apt-get install --no-install-recommends --yes ca-certificates curl libexpat1 libfcgi-bin libpcre2-8-0 openssh-client perl zlib1g unzip libicu-dev libpq-dev libzip-dev \
    && docker-php-ext-configure intl \
    && docker-php-ext-install intl pcntl pdo_pgsql zip \
    && pecl install xdebug-3.5.3 \
    && docker-php-ext-enable xdebug \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/bin/composer

ARG APP_UID=1000
ARG APP_GID=1000
ARG APP_MANAGED_USER

# A managed host GID can already name a group in Debian (macOS staff is 20).
RUN set -eu; \
    if [ -n "${APP_MANAGED_USER:-}" ]; then \
        case "$APP_MANAGED_USER" in *:*) ;; *) exit 1 ;; esac; \
        APP_UID=${APP_MANAGED_USER%:*}; APP_GID=${APP_MANAGED_USER#*:}; \
        set -- --non-unique; \
    else \
        set --; \
    fi; \
    test "$APP_UID" -gt 0 && test "$APP_GID" -gt 0 \
    && groupadd "$@" --gid "$APP_GID" systemuser \
    && useradd --uid "$APP_UID" --create-home --shell /bin/bash --gid systemuser systemuser \
    && git config --system --add safe.directory /app

# Git checkouts may use a restrictive host umask; systemuser must read these files.
COPY --chmod=755 ./entrypoint.sh /entrypoint.sh
COPY --chmod=644 ./www.conf /usr/local/etc/php-fpm.d/www.conf
COPY --chmod=644 ./local.ini /usr/local/etc/php/conf.d/local.ini

# Preserve the distro executable path without retaining its affected Git package.
# A package that reintroduces /usr/bin/git makes this layer fail closed.
RUN ln -s /usr/local/bin/git /usr/bin/git \
    && test "$(git --version)" = 'git version 2.56.1' \
    && test "$(/usr/bin/git --version)" = 'git version 2.56.1' \
    && test "$(readlink /usr/bin/git)" = /usr/local/bin/git \
    && test -x "$(git --exec-path)/git-remote-https"

USER systemuser

EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
