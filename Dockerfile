# syntax=docker/dockerfile:1.7

FROM --platform=$BUILDPLATFORM node:22-alpine AS admin-assets
WORKDIR /admin
COPY admin-frontend/package.json admin-frontend/package-lock.json ./
RUN npm ci
COPY admin-frontend/ ./
RUN ADMIN_BUILD_OUT_DIR=dist npm run build

FROM --platform=$BUILDPLATFORM golang:1.26-alpine AS entry-probe
ARG TARGETOS
ARG TARGETARCH
RUN apk add --no-cache git ca-certificates
WORKDIR /src
# The helper is maintained in mi-node; pin its source rather than a moving branch.
RUN git init . \
    && git remote add origin https://github.com/Micah123321/mi-node.git \
    && git fetch --depth=1 origin 9f5d4b66cf58463d36a49e4da9fe21c0ee030de8 \
    && git checkout --detach FETCH_HEAD
RUN --mount=type=cache,target=/go/pkg/mod \
    --mount=type=cache,target=/root/.cache/go-build \
    CGO_ENABLED=0 GOOS=$TARGETOS GOARCH=$TARGETARCH \
    go build -trimpath -ldflags='-s -w' -o /out/mi-entry-probe ./cmd/mi-entry-probe

# Pin the existing Swoole/Alpine ABI and rebuild PHP from its verified release.
FROM phpswoole/swoole:php8.2-alpine@sha256:98a3bbe5d35a169125fcf5581ade5a0befc55a3d797177ca66ca185eaf4045c4 AS php-runtime
ENV PHP_VERSION=8.2.35 \
    PHP_SHA256=5737b98601fe5ab1b8c5db0c82ed3158acb9283ed3081ffe2faffb9ac81455e6
COPY .docker/php/check-runtime.php /usr/local/bin/xboard-check-php
COPY .docker/php/smoke-runtime.php /usr/local/bin/xboard-smoke-php
COPY .docker/php/runtime-entrypoint.sh /usr/local/bin/xboard-runtime-entrypoint
COPY .docker/php/upgrade-runtime.sh /usr/local/bin/xboard-upgrade-php
COPY .docker/php/zz-xboard-security.ini /usr/local/etc/php/conf.d/zz-xboard-security.ini
RUN chmod +x /usr/local/bin/xboard-runtime-entrypoint \
    && sh /usr/local/bin/xboard-upgrade-php

FROM php-runtime AS app

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# Install PHP extensions one by one with lower optimization level for ARM64 compatibility
RUN --mount=type=cache,target=/var/cache/apk,sharing=locked \
    CFLAGS="-O0" install-php-extensions pcntl && \
    CFLAGS="-O0 -g0" install-php-extensions bcmath && \
    install-php-extensions zip && \
    install-php-extensions redis && \
    apk add --update-cache --no-progress shadow sqlite mysql-client mysql-dev mariadb-connector-c git patch supervisor redis caddy && \
    addgroup -S -g 1000 www && adduser -S -G www -u 1000 www && \
    (getent group redis || addgroup -S redis) && \
    (getent passwd redis || adduser -S -G redis -H -h /data redis) && \
    mkdir -p /data && \
    chown redis:redis /data

WORKDIR /www

ENV COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock ./

RUN --mount=type=cache,target=/tmp/composer-cache,sharing=locked \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --no-security-blocking \
    --no-scripts \
    --no-autoloader

COPY . /www
COPY --from=admin-assets /admin/dist/ /www/public/assets/admin/
COPY --from=entry-probe --chmod=0755 /out/mi-entry-probe /www/bin/mi-entry-probe

COPY .docker /
COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY .docker/caddy/Caddyfile /etc/caddy/Caddyfile
COPY .docker/php/zz-xboard.ini /usr/local/etc/php/conf.d/zz-xboard.ini

RUN php /usr/local/bin/xboard-smoke-php \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan storage:link
    
ENV ENABLE_WEB=true \
    ENABLE_HORIZON=true \
    ENABLE_REDIS=true \
    ENABLE_SCHEDULE=true \
    ENABLE_WS_SERVER=true \
    ENABLE_CADDY=true

EXPOSE 7001
COPY .docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
ENTRYPOINT ["/usr/local/bin/xboard-runtime-entrypoint", "/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"] 
