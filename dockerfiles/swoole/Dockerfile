ARG SWOOLE_VERSION=4.8
ARG PHP_VERSION=7.4

FROM phpswoole/swoole:${SWOOLE_VERSION}-php${PHP_VERSION}-alpine

# Newer phpswoole/swoole images (Swoole 5.1 and later) ship some of these extensions already, and
# installing one twice fails the build, so only the missing ones are installed.
RUN set -ex && \
    apk update && \
    apk add --no-cache --virtual .build-deps $PHPIZE_DEPS && \
    if ! php -m | grep -qix redis; then \
        pecl update-channels && \
        pecl install redis-stable && \
        docker-php-ext-enable redis; \
    fi && \
    for extension in mysqli pdo_mysql pcntl; do \
        php -m | grep -qix "$extension" || docker-php-ext-install "$extension"; \
    done && \
    apk del .build-deps && \
    rm -rf /var/cache/apk/*
