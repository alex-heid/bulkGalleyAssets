#!/usr/bin/env bash
# Start a local OJS for testing, install it, and add a sample journal and article.
# Safe to run again: it skips the steps that are already done.
set -euo pipefail
cd "$(dirname "$0")"

random_password() { od -An -N12 -tx1 /dev/urandom | tr -d ' \n'; }

if [ ! -f .env ]; then
  (
    umask 077
    cat > .env <<EOF
# Created by setup.sh. Local test values only; never commit this file.
OJS_VERSION=${OJS_VERSION:-3_5_0-6}
OJS_PORT=${OJS_PORT:-8080}
DB_PASSWORD=$(random_password)
OJS_TEST_PASSWORD=$(random_password)
EOF
  )
  echo "Created docker/.env"
fi
set -a
# shellcheck disable=SC1091
. ./.env
set +a
case "$OJS_VERSION" in
  3_5_*) ;;
  *)
    echo "This script only supports OJS 3.5 so far, not ${OJS_VERSION}." >&2
    echo "Delete docker/.env to choose another version." >&2
    exit 1
    ;;
esac
base_url="http://localhost:${OJS_PORT}"

ojs() { docker compose exec -T "$@"; }

docker compose up -d --wait db
docker compose up -d ojs

printf 'Waiting for OJS'
for _ in $(seq 60); do
  if curl -s -o /dev/null "$base_url/"; then break; fi
  printf '.'
  sleep 1
done
echo

if ojs ojs grep -q '^installed = On' config.inc.php; then
  echo "OJS is already installed."
else
  echo "Installing OJS ${OJS_VERSION}..."
  ojs ojs sed -i "s|^base_url = .*|base_url = \"${base_url}\"|" config.inc.php
  page=$(curl -sS "$base_url/index/en/install/install" \
    --data-urlencode "installing=0" \
    --data-urlencode "locale=en" \
    --data-urlencode "timeZone=UTC" \
    --data-urlencode "filesDir=/var/www/files" \
    --data-urlencode "adminUsername=admin" \
    --data-urlencode "adminPassword=${OJS_TEST_PASSWORD}" \
    --data-urlencode "adminPassword2=${OJS_TEST_PASSWORD}" \
    --data-urlencode "adminEmail=admin@example.org" \
    --data-urlencode "databaseDriver=mysqli" \
    --data-urlencode "databaseHost=db" \
    --data-urlencode "databaseUsername=ojs" \
    --data-urlencode "databasePassword=${DB_PASSWORD}" \
    --data-urlencode "databaseName=ojs" \
    --data-urlencode "oaiRepositoryId=ojs.localhost" \
    --data-urlencode "enableBeacon=0")
  if ! ojs ojs grep -q '^installed = On' config.inc.php; then
    echo "The OJS installation failed. The installer answered:" >&2
    printf '%s\n' "$page" | sed 's/<[^>]*>//g' | grep -v '^[[:space:]]*$' | head -40 >&2
    exit 1
  fi
  ojs ojs cp config.inc.php /var/www/files/config.inc.php
fi

ojs -e OJS_TEST_PASSWORD="$OJS_TEST_PASSWORD" ojs php /opt/seed/seed.php

# OJS only loads plugins that are listed in its database. An install that was made
# before the plugin existed doesn't list it yet.
ojs ojs php lib/pkp/tools/installPluginVersion.php plugins/generic/bulkGalleyAssets/version.xml

cat <<EOF

OJS is running at ${base_url}/testjournal
Users: admin, editor, author (the password for all three is OJS_TEST_PASSWORD in docker/.env)
Stop it:            docker compose -f docker/compose.yaml stop
Delete everything:  docker compose -f docker/compose.yaml down -v
EOF
