#!/usr/bin/env bash
#
# Build the extensions pinned in .github/versions.env into a directory the pipeline caches, and enable them.
#
#   build-extensions.sh <directory>
#
# Swoole is built here because the prebuilt bundles ship its pgsql hook, under which pdo_pgsql deadlocks. The others
# are built so that their versions are exactly the pinned ones.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
built=$1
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
  [ -f "$built/$name.so" ] && return 0
  work=$(mktemp -d)
  retry curl --fail --silent --show-error --location --output "$work/source.tgz" "https://pecl.php.net/get/$name-$version.tgz"
  tar -xzf "$work/source.tgz" -C "$work"
  (
    cd "$work/$name-$version"
    phpize
    ./configure "$@"
    make -j"$(nproc)"
  ) > "$work/build.log" 2>&1 || { tail -60 "$work/build.log"; echo "::error::$name $version does not build"; return 1; }
  cp "$work/$name-$version/modules/$name.so" "$built/$name.so"
}

if [ ! -f "$built/swoole.so" ] || [ ! -f "$built/mongodb.so" ] || [ ! -f "$built/redis.so" ]; then
  retry sudo apt-get update -q
  retry sudo apt-get install -y -q --no-install-recommends libssl-dev libcurl4-openssl-dev libsasl2-dev zlib1g-dev
fi

build swoole "$SWOOLE_VERSION" --enable-sockets --enable-openssl --enable-swoole-curl \
  --disable-mysqlnd --disable-cares --disable-brotli --disable-zstd --disable-swoole-pgsql \
  --disable-swoole-thread --disable-iouring --without-swoole-odbc --without-swoole-oracle --disable-swoole-sqlite
build mongodb "$MONGODB_VERSION" --with-mongodb-ssl=openssl
build redis "$REDIS_VERSION"

extensions=$(php -r 'echo ini_get("extension_dir");')
scanned=$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')

for name in mongodb redis swoole; do
  sudo cp "$built/$name.so" "$extensions/$name.so"
  echo "extension=$name" | sudo tee "$scanned/99-$name.ini" > /dev/null
done

if [[ $(php --ri swoole) == *coroutine_pgsql* ]]; then
  echo "::error::Swoole was built with the pgsql hook, under which pdo_pgsql deadlocks"
  exit 1
fi

php -r 'foreach (["swoole", "mongodb", "redis"] as $name) { echo $name, " ", phpversion($name) ?: exit(1), "\n"; }'
