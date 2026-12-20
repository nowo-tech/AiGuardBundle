# FrankenPHP + PHP 8.5 for the AI Guard Bundle demo (Symfony 8)
FROM dunglas/frankenphp:1-php8.5-alpine

RUN apk add --no-cache git unzip bash

# apcu: the rate-limit counters of the challenge and the appeal form live in an APCu pool, which drops expired items
# (single node; use Redis on several). Enabled on the CLI too so console commands can build the services.
RUN install-php-extensions zip intl sodium pdo_mysql apcu && \
	echo 'apc.enable_cli=1' > "$PHP_INI_DIR/conf.d/zz-apcu-cli.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /app && \
	git config --global --add safe.directory /var/ai-guard-bundle

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/app/vendor/bin:${PATH}"
ENV SERVER_NAME=:80

COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/frankenphp/Caddyfile.dev /etc/frankenphp/Caddyfile.dev
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
