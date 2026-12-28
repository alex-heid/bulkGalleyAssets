#!/usr/bin/env bash
# Start a local OJS for testing, install it, and add a sample journal and article.
# Safe to run again: it skips the steps that are already done.
#
#   docker/setup.sh                          OJS 3.5
#   OJS_VERSION=3_3_0-10 docker/setup.sh     OJS 3.3, next to the 3.5 install
#   WITHOUT_PLUGIN=1 docker/setup.sh         OJS without the plugin, next to the others,
#                                            to try the package. Also works with OJS_VERSION.
set -euo pipefail
cd "$(dirname "$0")"

random_password() { od -An -N12 -tx1 /dev/urandom | tr -d ' \n'; }

# Each 3.3 release has its own settings, port, containers and data.
case "${OJS_VERSION:-}" in
  3_3_0-*)
    version=$OJS_VERSION
    env_file=".env.${version}"
    project="bulk-galley-assets-${version}"
    default_port=$((8300 + ${version#3_3_0-}))
    ;;
  *)
    version=${OJS_VERSION:-3_5_0-6}
    env_file=.env
    project=bulk-galley-assets
    default_port=8080
    ;;
esac

compose_files=(-f compose.yaml)
if [ -n "${WITHOUT_PLUGIN:-}" ]; then
  compose_files+=(-f compose.package.yaml)
  env_file="${env_file}.package"
  project="${project}-package"
  default_port=$((default_port + 100))
fi

if [ ! -f "$env_file" ]; then
  (
    umask 077
    cat > "$env_file" <<SETTINGS
# Created by setup.sh. Local test values only; never commit this file.
OJS_VERSION=${version}
OJS_PORT=${OJS_PORT:-$default_port}
DB_PASSWORD=$(random_password)
OJS_TEST_PASSWORD=$(random_password)
SETTINGS
  )
  echo "Created docker/${env_file}"
fi
set -a
# shellcheck disable=SC1090
. "./$env_file"
set +a
case "$OJS_VERSION" in
  3_5_*)
    locale=en
    installer=index/en/install/install
    seed=seed.php
    php_user=()
    ;;
  3_3_0-*)
    locale=en_US
    installer=index/install/install
    seed=seed33.php
    # Files made by root could not be changed by the web server.
    php_user=(-u apache)
    ;;
  *)
    echo "This script supports OJS 3.5 and 3.3, not ${OJS_VERSION}." >&2
    echo "Delete docker/${env_file} to choose another version." >&2
    exit 1
    ;;
esac
base_url="http://localhost:${OJS_PORT}"

compose() { docker compose "${compose_files[@]}" --env-file "$env_file" -p "$project" "$@"; }
ojs() { compose exec -T "$@"; }

compose up -d --wait db
compose up -d ojs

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
  if [ "$project" != bulk-galley-assets ]; then
    # Browsers share cookies between ports. With the same name, signing in to one
    # install would sign you out of the other.
    ojs ojs sed -i "s|^session_cookie_name = .*|session_cookie_name = OJS${OJS_PORT}|" config.inc.php
  fi
  page=$(curl -sS "$base_url/$installer" \
    --data-urlencode "installing=0" \
    --data-urlencode "locale=${locale}" \
    --data-urlencode "timeZone=UTC" \
    --data-urlencode "clientCharset=utf-8" \
    --data-urlencode "connectionCharset=utf8" \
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

ojs ${php_user[@]+"${php_user[@]}"} -e OJS_TEST_PASSWORD="$OJS_TEST_PASSWORD" ojs php "/opt/seed/${seed}"

if [ -z "${WITHOUT_PLUGIN:-}" ]; then
  # OJS only loads plugins that are listed in its database. An install that was made
  # before the plugin existed doesn't list it yet.
  ojs ${php_user[@]+"${php_user[@]}"} ojs php lib/pkp/tools/installPluginVersion.php plugins/generic/bulkGalleyAssets/version.xml
fi

cat <<DONE

OJS ${OJS_VERSION} is running at ${base_url}/testjournal
Users: admin, editor, author (the password for all three is OJS_TEST_PASSWORD in docker/${env_file})
Stop it:            docker compose -p ${project} stop
Delete everything:  docker compose -p ${project} down -v
DONE
