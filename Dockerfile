# syntax=docker/dockerfile:1
ARG PHP_VERSION=8.5.13
ARG PHP_SHA256=607602acaf0c3061818e9916ec44a058e8b3d43959a83862b9cd3ec7bf5b785f

##------------------------------------------------------------------------------
# Caddy Webserver Build Stages
##------------------------------------------------------------------------------

FROM caddy:latest AS pinch-web
RUN apk upgrade --no-cache

##------------------------------------------------------------------------------
# Prettier Code Formatter Build Stages
##------------------------------------------------------------------------------

FROM node:alpine AS pinch-prettier
ENV NPM_CONFIG_PREFIX=/home/node/.npm-global
ENV PATH=$PATH:/home/node/.npm-global/bin
WORKDIR /app
RUN npm install --global --save-dev --save-exact npm@latest prettier
ENTRYPOINT ["prettier"]

##------------------------------------------------------------------------------
# PHP Base Stages for Development & Production
##------------------------------------------------------------------------------

FROM debian:trixie-slim AS build-apt-list
RUN DEBIAN_FRONTEND="noninteractive" apt-get update;

FROM debian:trixie-slim AS build-debian
ENV DEBIAN_FRONTEND="noninteractive"
SHELL ["/bin/bash", "-c"]
RUN --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw <<-EOF
    set -eux;
    echo -e "Package: php*\nPin: release *\nPin-Priority: -1" > /etc/apt/preferences.d/no-debian-php;
    apt-get upgrade --yes --quiet --no-install-recommends;
    apt-get install --yes --quiet --no-install-recommends ca-certificates curl minisign xz-utils
EOF

##------------------------------------------------------------------------------
# The Sodium extension originally compiled with PHP is based on an older version
# of the libsodium library provided by Debian. Since it was compiled as a shared
# extension, we can compile the latest stable version of libsodium from source and
# rebuild the extension. We grab the latest stable version of libsodium from their
# official releases, verify its authenticity with minisign and their published
# Ed25519 public key, and then get it ready for compilation.
##------------------------------------------------------------------------------

FROM build-debian AS build-libsodium
WORKDIR /usr/src/libsodium
RUN --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw \
    --mount=type=cache,target=/var/cache/apt,sharing=locked <<-EOF
    set -eux;
    apt-get install --yes --quiet --no-install-recommends build-essential;
EOF
RUN curl -fsSL --remote-name-all https://download.libsodium.org/libsodium/releases/libsodium-1.0.20-stable.tar.gz{,.minisig}
RUN minisign -VP RWQf6LRCGA9i53mlYecO4IzT51TGPpvWucNSCh1CBM0QTaLn73Y7GFO3 -m libsodium-1.0.20-stable.tar.gz
RUN tar -xzf libsodium-1.0.20-stable.tar.gz --strip-components=1
RUN ./configure
RUN make -j $(nproc) && make -j $(nproc) check

##------------------------------------------------------------------------------
# PHP is compiled from the official source release rather than taken from the
# Docker Official Image, so a patch release can be built as soon as php.net
# publishes it. The tarball is verified against the SHA-256 published on php.net.
##------------------------------------------------------------------------------

FROM build-debian AS build-php-source
ARG PHP_VERSION
ARG PHP_SHA256
WORKDIR /usr/src
RUN <<-EOF
    set -eux;
    curl -fsSL -o php.tar.xz "https://www.php.net/distributions/php-${PHP_VERSION}.tar.xz";
    echo "${PHP_SHA256} *php.tar.xz" | sha256sum -c -;
EOF

FROM build-debian AS build-php-ext-libs
RUN --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw \
    --mount=type=cache,target=/var/cache/apt,sharing=locked <<-EOF
  set -eux;
  apt-get install --yes --quiet --no-install-recommends \
    libargon2-dev \
    libcurl4-openssl-dev \
    libgmp-dev \
    libicu-dev \
    libonig-dev \
    librabbitmq-dev \
    libreadline-dev \
    libsqlite3-dev \
    libssl-dev \
    libxml2-dev \
    libzip-dev \
    zlib1g-dev
EOF
COPY --link --from=ghcr.io/php/pie:bin /pie /usr/bin/pie
COPY --link --from=composer/composer /usr/bin/composer /usr/local/bin/composer
COPY --link --from=composer/composer /tmp/* /home/dev/.composer/

FROM build-php-ext-libs AS build-php
SHELL ["/bin/bash", "-c"]
RUN --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw \
    --mount=type=cache,target=/var/cache/apt,sharing=locked <<-EOF
  set -eux;
  apt-get install --yes --quiet --no-install-recommends \
    autoconf \
    dpkg-dev \
    file \
    g++ \
    gcc \
    libc-dev \
    make \
    pkg-config \
    re2c;
EOF

FROM build-php-ext-libs AS pinch-php
STOPSIGNAL SIGQUIT
ENTRYPOINT ["docker-php-entrypoint"]
EXPOSE 9000
CMD ["php-fpm"]
ENV PHP_INI_DIR="/usr/local/etc/php"
ENV PHP_CFLAGS="-fstack-protector-strong -fpic -fpie -O2 -D_LARGEFILE_SOURCE -D_FILE_OFFSET_BITS=64"
ENV PHP_CPPFLAGS="-fstack-protector-strong -fpic -fpie -O2 -D_LARGEFILE_SOURCE -D_FILE_OFFSET_BITS=64"
ENV PHP_LDFLAGS="-Wl,-O1 -pie"
ENV PATH="/app/bin:/app/vendor/bin:/app/build/composer/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
# The official image's helper scripts, pinned to a docker-library/php commit and
# checked by hash. Downstream images still call them (dialer-api runs
# docker-php-ext-enable), so they ship even though PHP is no longer built from that
# image. docker-php-ext-install of a bundled extension needs /usr/src/php.tar.xz,
# which is not shipped, as it was not before.
ARG DOCKER_LIBRARY_PHP_SCRIPTS=https://raw.githubusercontent.com/docker-library/php/9ab2e4b37addffaa10f06d9e5f54f7bd1f5ef18f/8.5/trixie/fpm
ADD --link --chmod=755 --checksum=sha256:eeda8bf8df95a81bcfd9019259fd6e26f4b94cb26ad2d83c2051d73b20df5627 ${DOCKER_LIBRARY_PHP_SCRIPTS}/docker-php-entrypoint /usr/local/bin/docker-php-entrypoint
ADD --link --chmod=755 --checksum=sha256:2464740142f245e2ff4539b9773fc37b7637407ba569da9d1961f91a13623edd ${DOCKER_LIBRARY_PHP_SCRIPTS}/docker-php-ext-configure /usr/local/bin/docker-php-ext-configure
ADD --link --chmod=755 --checksum=sha256:861e94e4199f770f433cf5b3dca26fecb14401170a1140c41b79f9c9713cdc7f ${DOCKER_LIBRARY_PHP_SCRIPTS}/docker-php-ext-enable /usr/local/bin/docker-php-ext-enable
ADD --link --chmod=755 --checksum=sha256:3486e85b6a1626f63a6b22254b940b6158515cdcb7fb29ec62e805e46330c51d ${DOCKER_LIBRARY_PHP_SCRIPTS}/docker-php-ext-install /usr/local/bin/docker-php-ext-install
ADD --link --chmod=755 --checksum=sha256:35db863f9c436fd8d04c25262a9fc5c78daa0d79efd1a606f23bbc4e2980c736 ${DOCKER_LIBRARY_PHP_SCRIPTS}/docker-php-source /usr/local/bin/docker-php-source
RUN --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw \
    --mount=type=cache,target=/var/cache/apt,sharing=locked <<-EOF
  set -eux;
  apt-get install --yes --quiet --no-install-recommends \
      git \
      less \
      unzip \
      vim-tiny \
      zip;
  ln -s /usr/bin/vim.tiny /usr/bin/vim;
  mkdir -p /app;
  mkdir -p /home/dev/
  chown www-data:www-data /app;
  chmod 1777 /app
EOF

RUN --mount=type=bind,from=build-php,source=/usr/bin,target=/usr/bin \
    --mount=type=bind,from=build-php,source=/usr/include,target=/usr/include \
    --mount=type=bind,from=build-php,source=/usr/lib,target=/usr/lib \
    --mount=type=bind,from=build-php,source=/usr/libexec,target=/usr/libexec \
    --mount=type=bind,from=build-php,source=/usr/share,target=/usr/share \
    --mount=type=bind,from=build-libsodium,source=/usr/src/libsodium,target=/usr/src/libsodium <<-EOF
    set -eux;
    make -C /usr/src/libsodium -j $(nproc) install
    find /usr/local/lib/ -type f -name '*.a' -delete
EOF

RUN --mount=type=bind,rw,from=build-php,source=/usr/bin,target=/usr/bin \
    --mount=type=bind,rw,from=build-php,source=/usr/include,target=/usr/include \
    --mount=type=bind,rw,from=build-php,source=/usr/lib,target=/usr/lib \
    --mount=type=bind,rw,from=build-php,source=/usr/libexec,target=/usr/libexec \
    --mount=type=bind,rw,from=build-php,source=/usr/share,target=/usr/share \
    --mount=type=bind,from=build-php-source,source=/usr/src/php.tar.xz,target=/usr/src/php.tar.xz \
    --mount=type=bind,from=build-apt-list,source=/var/lib/apt,target=/var/lib/apt,rw \
    --mount=type=cache,target=/root/.pie \
    --mount=type=cache,target=/root/.composer \
    --mount=type=cache,target=/var/cache/apt,sharing=locked <<-EOF
  set -eux;
  cp -r "/usr/include/$(dpkg-architecture --query DEB_BUILD_MULTIARCH)/curl" /usr/local/include/curl
  cd /usr/src;
  export CFLAGS="$PHP_CFLAGS" CPPFLAGS="$PHP_CPPFLAGS" LDFLAGS="$PHP_LDFLAGS" PHP_BUILD_PROVIDER='https://github.com/docker-library/php' PHP_UNAME='Linux - Docker' ;
  mkdir -p /usr/src/php;
  tar -Jxf /usr/src/php.tar.xz -C /usr/src/php --strip-components=1;
  cd /usr/src/php;
  ./configure \
    --build="$(dpkg-architecture --query DEB_BUILD_GNU_TYPE)" \
    --disable-cgi \
    --disable-phpdbg \
    --enable-bcmath \
    --enable-exif \
    --enable-fpm \
    --enable-intl \
    --enable-mbstring \
    --enable-mysqlnd \
    --enable-option-checking=fatal \
    --enable-pcntl \
    --with-config-file-path="$PHP_INI_DIR" \
    --with-config-file-scan-dir="$PHP_INI_DIR/conf.d" \
    --with-curl \
    --with-fpm-group=www-data \
    --with-fpm-user=www-data \
    --with-gmp \
    --with-iconv \
    --with-libdir="lib/$(dpkg-architecture --query DEB_BUILD_MULTIARCH)" \
    --with-mhash \
    --with-openssl \
    --with-password-argon2 \
    --with-pdo-sqlite=/usr \
    --with-pdo-mysql \
    --with-pic \
    --with-readline \
    --with-sodium \
    --with-sqlite3=/usr \
    --with-zip \
    --with-zlib;
  make -j$(nproc)
  find -type f -name '*.a' -delete
  make -j$(nproc) install
  make clean;
  mkdir -p /usr/local/etc/php/conf.d;
  cp -v php.ini-* "$PHP_INI_DIR/";
  cp -v php.ini-production "$PHP_INI_DIR/php.ini";
  cd /;
  rm -rf /usr/src/php;
  find /usr/local -type f -executable -exec ldd '{}' '; ' | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' | sort -u | xargs -rt dpkg-query --search | awk 'sub(":$", "", $1) { print $1 }' | sort -u | xargs -r apt-mark manual ;
  php --version

  # For Xdebug, install but do not enable it, allowing same base image for production and development
  pie install -j$(nproc) php-amqp/php-amqp:^2.3;
  pie install -j$(nproc) igbinary/igbinary:^3.2.17@beta
  pie install -j$(nproc) phpredis/phpredis
  pie install -j$(nproc) xdebug/xdebug --skip-enable-extension;

  cd /usr/local/etc;
  if [ -d php-fpm.d ]; then \
      sed 's!=NONE/!=!g' php-fpm.conf.default | tee php-fpm.conf > /dev/null; \
      cp php-fpm.d/www.conf.default php-fpm.d/www.conf; \
  else \
      mkdir php-fpm.d; \
      cp php-fpm.conf.default php-fpm.d/www.conf; \
      { echo '[global]'; echo 'include=etc/php-fpm.d/*.conf'; } | tee php-fpm.conf; \
  fi;

  { echo '[global]'; echo 'error_log = /proc/self/fd/2'; echo; echo '; https://github.com/docker-library/php/pull/725#issuecomment-443540114'; echo 'log_limit = 8192'; echo; echo '[www]'; echo '; php-fpm closes STDOUT on startup, so sending logs to /proc/self/fd/1 does not work.'; echo '; https://bugs.php.net/bug.php?id=73886'; echo 'access.log = /proc/self/fd/2'; echo; echo 'clear_env = no'; echo; echo '; Ensure worker stdout and stderr are sent to the main error log.'; echo 'catch_workers_output = yes'; echo 'decorate_workers_output = no'; } | tee php-fpm.d/docker.conf; { echo '[global]'; echo 'daemonize = no'; echo; echo '[www]'; echo 'listen = 9000'; } | tee php-fpm.d/zz-docker.conf; mkdir -p "$PHP_INI_DIR/conf.d"; { echo '; https://github.com/docker-library/php/issues/878#issuecomment-938595965'; echo 'fastcgi.logging = Off'; } > "$PHP_INI_DIR/conf.d/docker-fpm.ini"
EOF

WORKDIR /app
