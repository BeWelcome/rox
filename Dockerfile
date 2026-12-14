# the different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/develop/develop-images/multistage-build/#stop-at-a-specific-build-stage
# https://docs.docker.com/compose/compose-file/#target


# https://docs.docker.com/engine/reference/builder/#understand-how-arg-and-from-interact
ARG PHP_VERSION=8.3.37
ARG NGINX_VERSION=1.30.6


# "php" stage
FROM php:${PHP_VERSION}-fpm-alpine3.24 AS bewelcome_php

# persistent / runtime deps
# Upgrade all base packages to pick up security patches (CVE fixes in OS packages).
# The CI builds use a layer cache, so without a changing value here this layer
# (and every apk package) would stay at the version of the first cached build,
# and Trivy fails on CVEs that Alpine has long fixed. The workflows pass the
# build date, so the packages are refreshed at most once a day.
ARG APK_REFRESH=unset
RUN echo "apk refresh: ${APK_REFRESH}" && apk update && apk upgrade --no-cache

RUN apk add --no-cache \
		acl \
		freetype \
		libjpeg-turbo \
		libpng \
		fcgi \
		file \
		gettext \
	;

ARG APCU_VERSION=5.1.28
RUN set -eux; \
	apk add --no-cache --virtual .build-deps \
		$PHPIZE_DEPS \
		freetype-dev \
		icu-dev \
		libjpeg-turbo-dev \
		libpng-dev \
		libxslt-dev \
		libzip-dev \
		zlib-dev \
	; \
	\
	docker-php-ext-configure zip; \
	docker-php-ext-configure gd --with-freetype --with-jpeg=/usr/include/ --enable-gd; \
	docker-php-ext-install -j$(nproc) \
		intl \
		gd \
		mysqli \
		pcntl \
		pdo_mysql \
		xsl \
		zip \
        exif \
	; \
	pecl install \
		apcu-${APCU_VERSION} \
	; \
	pecl clear-cache; \
	docker-php-ext-enable \
		apcu \
		opcache \
	; \
	\
	runDeps="$( \
		scanelf --needed --nobanner --format '%n#p' --recursive /usr/local/lib/php/extensions \
			| tr ',' '\n' \
			| sort -u \
			| awk 'system("[ -e /usr/local/lib/" $1 " ]") == 0 { next } { print "so:" $1 }' \
	)"; \
	apk add --no-cache --virtual .phpexts-rundeps $runDeps; \
	\
	apk del .build-deps

# yarn comes from edge (https://github.com/nodejs/docker-node/issues/1126). It is installed only to build the
# assets below and the dev stage, so production runs without node and yarn.
RUN echo "@edge http://nl.alpinelinux.org/alpine/edge/main" >> /etc/apk/repositories

RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
RUN export PATH="/usr/local/bin:$PATH"

RUN ln -s $PHP_INI_DIR/php.ini-production $PHP_INI_DIR/php.ini
COPY docker/php/conf.d/bewelcome.prod.ini $PHP_INI_DIR/conf.d/bewelcome.ini
COPY docker/php/fpm/z-workers.conf /usr/local/etc/php-fpm.d/z-workers.conf

RUN set -eux; \
	{ \
		echo '[www]'; \
		echo 'ping.path = /ping'; \
	} | tee /usr/local/etc/php-fpm.d/docker-healthcheck.conf

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1
# install Symfony Flex globally to speed up download of Composer packages (parallelized prefetching)
RUN set -eux; \
    composer global config --no-plugins allow-plugins.symfony/flex true; \
    composer global require "symfony/flex" --prefer-dist --no-progress --classmap-authoritative; \
    composer clear-cache
ENV PATH="${PATH}:/root/.composer/vendor/bin"

WORKDIR /srv/bewelcome

# build for production
ARG APP_ENV=prod
ARG APP_VERSION=unknown
ARG APP_VERSION_TIMESTAMP=

# copy only specifically what we need for production
COPY assets assets/
COPY bin bin/
COPY build build/
COPY config config/
COPY lib lib/
COPY Mike42 Mike42/
COPY modules modules/
COPY pthacks pthacks/
COPY public public/
COPY roxlauncher roxlauncher/
COPY src src/
COPY templates templates/
COPY tools tools/
COPY translations translations/
COPY routes.php ./
COPY rox_docker.ini /srv/bewelcome/rox_local.ini

# prevent the reinstallation of vendors at every changes in the source code
COPY composer.json composer.lock symfony.lock ./
RUN set -eux; \
	composer install --prefer-dist --no-dev --no-scripts --no-progress --no-suggest; \
	composer clear-cache

# prevent the reinstallation of node_modules at every changes in the source code
COPY package.json yarn.lock webpack.config.js postcss.config.js tailwind.config.js tsconfig.json ./
RUN set -eux; \
	apk add --no-cache yarn@edge; \
	yarn install --frozen-lock; \
	yarn encore production --mode=production; \
	rm -rf node_modules; \
	yarn cache clean --force; \
	apk del yarn; \
	if command -v node; then echo "node is still in the image" >&2; exit 1; fi

# do not use .env files in production
COPY .env ./
RUN composer dump-env prod; \
	rm .env

RUN set -eux; \
	mkdir -p var/cache var/log; \
	composer dump-autoload --classmap-authoritative --no-dev; \
	chmod +x bin/console; sync

RUN set -eux; \
	printf '%s\n' "$APP_VERSION" > VERSION; \
	if [ -n "$APP_VERSION_TIMESTAMP" ]; then php -r 'touch("VERSION", (int) $argv[1]);' "$APP_VERSION_TIMESTAMP"; fi
VOLUME /srv/bewelcome/var
VOLUME /srv/bewelcome/data

COPY docker/php/docker-healthcheck.sh /usr/local/bin/docker-healthcheck
RUN chmod +x /usr/local/bin/docker-healthcheck

HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD ["docker-healthcheck"]

COPY docker/php/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
CMD ["php-fpm"]


# "nginx" stage
# depends on the "php" stage above
FROM nginx:${NGINX_VERSION}-alpine AS bewelcome_nginx

COPY docker/nginx/conf.d/default.conf /etc/nginx/conf.d/default.conf

WORKDIR /srv/bewelcome/public

COPY --from=bewelcome_php /srv/bewelcome/public ./


# "php" dev stage
# depends on the "php" stage above
FROM bewelcome_php AS bewelcome_php_dev

# build for production
ARG NODE_ENV=production

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# git and openssh-client are only needed in development (docker-entrypoint writes VERSION from
# git outside prod; .git is not in the image). Keeping them out of the runtime image also keeps
# out libexpat, which only git depends on.
RUN set -eux; \
	apk add --no-cache \
		git \
		openssh-client \
		make \
		mysql-client \
		libstdc++ \
		gcompat \
		bash \
		nodejs \
		yarn@edge \
		procps; \
	install-php-extensions xdebug

COPY docker/php/conf.d/bewelcome.xdebug.ini $PHP_INI_DIR/conf.d/xdebug.ini
