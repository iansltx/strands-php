# syntax=docker/dockerfile:1.4
ARG BASE_IMAGE_TAG="latest"

# Compile the Xdebug PHP extension in an intermediate builder stage. We use the same
# base image as the default target, rather than using the PIE image as a base, in
# order to ensure ABI compatability and avoid Alpine musl vs glibc issues.
FROM composer:${BASE_IMAGE_TAG} as xdebug-builder
ARG PIE_INSTALL_ARGS="--skip-enable-extension"
ARG PIE_INSTALL_DEPS="build-base autoconf pkgconfig libtool linux-headers"
COPY --link --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie
RUN ln -s "$(php-config --extension-dir)" "/php-ext"
RUN apk add --no-cache ${PIE_INSTALL_DEPS}
RUN pie install $(PIE_INSTALL_ARGS) xdebug/xdebug

# Install the Prettier Code Formatter in an intermediate builder stage. We can
# safely use the `node:alpine` image here since this step does not depend on the
# ABI/existence of system dependencies. (Note: the `composer` base image already
# has the libstdc++ library installed)
FROM node:alpine as prettier-builder
RUN npm install --global prettier

FROM composer:${BASE_IMAGE_TAG}
WORKDIR /app
ARG USER_UID=1000
ARG USER_GID=1000
ARG USER_NAME=dev
ENV COMPOSER_HOME="/home/${USER_NAME}/.composer"
ENV COMPOSER_CACHE_DIR="/app/.composer.cache"
ENV PATH="${PATH}:/app/bin:/app/vendor/bin:${COMPOSER_HOME}/vendor/bin"

# Create Non-Root User Account
RUN <<-EOF
  set -euxo pipefail
  addgroup -g "${USER_GID}" "${USER_NAME}";
  adduser -S -u "${USER_UID}" -G "${USER_NAME}" -s "/bin/bash" "${USER_NAME}";
EOF

# Copy and Enable Xdebug PHP Extension from Builder Stage
RUN --mount=type=bind,from=xdebug-builder,source=/php-ext/xdebug.so,target=/tmp/xdebug.so,readonly <<-EOF
  set -euxo pipefail
  cp /tmp/xdebug.so "$(php-config --extension-dir)/xdebug.so"
  docker-php-ext-enable xdebug
  php -m | grep "Xdebug" # validate installation
EOF

# Copy Prettier Formatter from Builder Stage
ENV PRETTIER_DIR="/usr/local/lib/node_modules/prettier"
COPY --link --from=node:alpine "/usr/local/bin/node" "/usr/local/bin/node"
COPY --link --from=prettier-builder ${PRETTIER_DIR} ${PRETTIER_DIR}
RUN <<-EOF
  set -euxo pipefail
  apk -e info libstdc++ || apk add --no-cache libstdc++ # libstdc++ is most likely already installed
  ln -s "${PRETTIER_DIR}/bin/prettier.cjs" "/usr/local/bin/prettier"
  node --version && prettier --version # validate installation
EOF

# Default to the Non-Root User
USER ${USER_NAME}
