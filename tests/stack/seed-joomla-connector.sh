#!/usr/bin/env bash
# Starts the two Joomla sites of the component com_threadsafeconnector (docs/PHASE17.md 5) and installs them with the command line installer of Joomla
# (idempotent): joomlaconnector6 (Joomla 6 on PHP 8.4, port 8690, database joomlac6) and joomlaconnector5 (Joomla 5.4 on PHP 8.3, port 8691, database joomlac5).
# The images only unpack Joomla; a site that is already installed (configuration.php with a database) is left alone. These sites are sites of their own: the
# Joomla sites of the migration tests (profile "joomla") are the baseline of those tests, and a component in them would change what they compare.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "Starting the database and the two Joomla sites of the component"
dc up -d --wait db >/dev/null
sql db "" "CREATE DATABASE IF NOT EXISTS joomlac6 CHARACTER SET utf8mb4"
sql db "" "CREATE DATABASE IF NOT EXISTS joomlac5 CHARACTER SET utf8mb4"
dc up -d joomlaconnector6 joomlaconnector5 >/dev/null

install_site() {
    local service="$1" database="$2" port="$3" i=0
    until dc exec -T "$service" test -f /var/www/html/index.php 2>/dev/null; do
        i=$((i + 1))
        [ "$i" -ge 120 ] && die "The files of $service did not appear within 120 s (docker compose logs $service)"
        sleep 1
    done
    if dc exec -T "$service" sh -c 'grep -q "dbtype" /var/www/html/configuration.php 2>/dev/null'; then
        log "$service is installed already"
    else
        log "Installing Joomla in $service"
        dc exec -T -u www-data "$service" php /var/www/html/installation/joomla.php install \
            --site-name=Connector --admin-user=Administrator --admin-username=admin --admin-password=Connector-Pass-1234 --admin-email=admin@example.com \
            --db-type=mysqli --db-host=db --db-user=root --db-pass="$DB_ROOT_PASSWORD" --db-name="$database" --db-prefix=jos_ --db-encryption=0 --no-interaction >/dev/null
    fi
    i=0
    until [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "http://localhost:$port/" || true)" = "200" ]; do
        i=$((i + 1))
        [ "$i" -ge 120 ] && die "$service did not answer 200 within 120 s (docker compose logs $service)"
        sleep 1
    done
    log "$service answers at localhost:$port"
}

install_site joomlaconnector6 joomlac6 "${JOOMLAC6_PORT:-8690}"
install_site joomlaconnector5 joomlac5 "${JOOMLAC5_PORT:-8691}"
