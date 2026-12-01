#!/bin/sh
set -e

for f in /usr/local/bin/docker-entrypoint/scripts/*.sh; do
  [ -e "$f" ] || continue
  bash "$f" -H || echo "$f script failed"
done

# first arg is `-f` or `--some-option`
if [ "${1#-}" != "$1" ]; then
	set -- php-fpm "$@"
fi
echo ">>>> start fpm"
exec "$@"
