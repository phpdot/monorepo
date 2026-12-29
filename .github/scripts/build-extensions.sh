#!/usr/bin/env bash
#
# Build the extensions pinned in .github/versions.env into a directory, each as <name>-<version>.so.
#
#   build-extensions.sh <directory>             all of them, and enable the current ones: the pipeline, which caches
#                                               the directory
#   build-extensions.sh <directory> <name> ...  only build these: a developer's machine, whose own PHP stays as it is
#
# The names are swoole, redis, mongodb and mongodb-legacy, the last generation that speaks to MongoDB 3.6, which only
# the package mongodb is checked with and which is never enabled here.
#
# Swoole is built because the prebuilt bundles ship its pgsql hook, under which pdo_pgsql deadlocks. The others are
# built so that their versions are exactly the pinned ones.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
built=$1
shift
# shellcheck source=/dev/null
source "$root/.github/versions.env"
mkdir -p "$built"

retry() {
  local attempt
  for attempt in 1 2 3 4; do
    "$@" && return 0
    sleep $((attempt * 10))
  done
  "$@"
}

build() {
  local name=$1 version=$2 work
  shift 2
  [ -f "$built/$name-$version.so" ] && return 0
  work=$(mktemp -d)
  retry curl --fail --silent --show-error --location --output "$work/source.tgz" "https://pecl.php.net/get/$name-$version.tgz"
  tar -xzf "$work/source.tgz" -C "$work"
  (
    cd "$work/$name-$version"
    renamed_in_php_85 src/contrib/php_array_api.h
    phpize
    ./configure "$@"
    make -j"$(getconf _NPROCESSORS_ONLN)"
  ) > "$work/build.log" 2>&1 || { tail -60 "$work/build.log"; echo "::error::$name $version does not build"; return 1; }
  cp "$work/$name-$version/modules/$name.so" "$built/$name-$version.so"
}

# PHP 8.5 renamed IS_INTERNED, which ext-mongodb 1.19 still calls. Where the file or the old name is absent nothing changes.
renamed_in_php_85() {
  [ -f "$1" ] || return 0
  sed 's/\([^_A-Z]\)IS_INTERNED(/\1ZSTR_IS_INTERNED(/' "$1" > "$1.new"
  mv "$1.new" "$1"
}

build_one() {
  case $1 in
    swoole)
      build swoole "$SWOOLE_VERSION" --enable-sockets --enable-openssl --enable-swoole-curl \
        --disable-mysqlnd --disable-cares --disable-brotli --disable-zstd --disable-swoole-pgsql \
        --disable-swoole-thread --disable-iouring --without-swoole-odbc --without-swoole-oracle --disable-swoole-sqlite
      ;;
    redis) build redis "$REDIS_VERSION" ;;
    mongodb) build mongodb "$MONGODB_VERSION" --with-mongodb-ssl=openssl ;;
    mongodb-legacy) build mongodb "$MONGODB_LEGACY_VERSION" --with-mongodb-ssl=openssl ;;
    *) echo "'$1' is none of swoole, redis, mongodb, mongodb-legacy"; return 1 ;;
  esac
}

if [ $# -gt 0 ]; then
  for name in "$@"; do build_one "$name"; done
  exit 0
fi

all_built() {
  [ -f "$built/swoole-$SWOOLE_VERSION.so" ] && [ -f "$built/redis-$REDIS_VERSION.so" ] \
    && [ -f "$built/mongodb-$MONGODB_VERSION.so" ] && [ -f "$built/mongodb-$MONGODB_LEGACY_VERSION.so" ]
}

if ! all_built; then
  retry sudo apt-get update -q
  retry sudo apt-get install -y -q --no-install-recommends libssl-dev libcurl4-openssl-dev libsasl2-dev zlib1g-dev
fi

for name in swoole redis mongodb mongodb-legacy; do build_one "$name"; done

extensions=$(php -r 'echo ini_get("extension_dir");')
scanned=$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')

for file in "mongodb-$MONGODB_VERSION" "redis-$REDIS_VERSION" "swoole-$SWOOLE_VERSION"; do
  name=${file%%-*}
  sudo cp "$built/$file.so" "$extensions/$name.so"
  echo "extension=$name" | sudo tee "$scanned/99-$name.ini" > /dev/null
done

if [[ $(php --ri swoole) == *coroutine_pgsql* ]]; then
  echo "::error::Swoole was built with the pgsql hook, under which pdo_pgsql deadlocks"
  exit 1
fi

php -r 'foreach (["swoole", "mongodb", "redis"] as $name) { echo $name, " ", phpversion($name) ?: exit(1), "\n"; }'
