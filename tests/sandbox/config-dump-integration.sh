#!/usr/bin/env bash
#
# IronCart_Scan: app:config:dump keeps the module's secrets out of
# app/etc/config.php (sandbox only). See IronCartLabs/IronCartM2#277.
#
#   bash tests/sandbox/config-dump-integration.sh
#
# Run it from the module root after setup:install + setup:upgrade. The
# secrets are made up and nothing is sent.
#
# What it asserts, for the upload token, the licence and the Recon key:
#   1. app:config:dump writes none of them to config.php. Magento writes them
#      to env.php, and the module still reads them.
#   2. A store that already has them in config.php keeps working after
#      setup:upgrade, config import included.
#   3. The steps in docs/UPLOAD.md remove them from config.php without
#      losing them: config:set --lock-env, then a new dump.
#   4. Another server that gets the new config.php reads the values in its
#      own database.
#   5. Without the first step a dump loses values that only config.php had.
#      Magento rewrites config.php before it collects the values for env.php.
#      The docs warn about this; if it stops being true, change them.
#
# Copyright (c) Ironcart (https://ironcart.dev). Licensed under MIT.

set -euo pipefail

COMPOSE=(docker compose -f tests/sandbox/docker-compose.yml)
BACKUP=/tmp/config-dump-backup
DUMP='bin/magento app:config:dump | { grep IRONCART_SCAN || true; }'

fail() {
    echo "::error::config-dump-integration: $1"
    exit 1
}

inside() {
    "${COMPOSE[@]}" exec -T magento bash -lc "set -euo pipefail; cd /var/www/html; $1"
}

query() {
    "${COMPOSE[@]}" exec -T mariadb mariadb -umagento -pmagento magento -N -B -e "$1"
}

set_secrets() { # name that marks the source of the value, config:set options
    inside "
        bin/magento config:set ${2:-} ironcart_scan/upload/token $1-token
        bin/magento config:set ${2:-} ironcart_scan/license/blob $1-licence
        bin/magento config:set ${2:-} ironcart_scan/recon/connection_key \
            icr1.11111111-2222-4333-8444-555555555555.$1-secret-not-a-real-key-0123456789
    "
}

delete_secrets() {
    query "DELETE FROM core_config_data WHERE path IN (
        'ironcart_scan/upload/token', 'ironcart_scan/license/blob', 'ironcart_scan/recon/connection_key')"
}

# Forgets which config files were imported, as on a server that has just
# received new ones.
forget_import() {
    query "DELETE FROM flag WHERE flag_code IN ('config_hash', 'system_config_snapshot')"
}

expect() { # in config.php, in env.php, source of the value or "nothing"
    inside 'bin/magento cache:flush > /dev/null'
    local actual wanted token="$3-token" licence="$3-licence" key="$3-secret-not-a-real-key-0123456789"
    if [ "$3" = nothing ]; then
        token='' licence='' key=''
    fi
    actual="$(inside 'php app/code/IronCart/Scan/tests/sandbox/config-dump-probe.php /var/www/html')"
    wanted="ironcart_scan/upload/token config.php=$1 env.php=$2 value=${token}
ironcart_scan/license/blob config.php=$1 env.php=$2 value=${licence}
ironcart_scan/recon/connection_key config.php=$1 env.php=$2 value=${key}"
    echo "${actual}"
    [ "${actual}" = "${wanted}" ] || fail "expected:
${wanted}"
}

inside "mkdir -p ${BACKUP}; cp -p app/etc/config.php app/etc/env.php ${BACKUP}/"

echo "=== 1. dump with all three set"
set_secrets database
inside "${DUMP}"
expect no yes database

echo "=== 2. upgrade with the values already in config.php"
inside "cp -p ${BACKUP}/*.php app/etc/"
forget_import
set_secrets file --lock-config
expect yes no file
forget_import
inside 'bin/magento setup:upgrade --keep-generated > /tmp/upgrade.log 2>&1 || { cat /tmp/upgrade.log; exit 1; }
    grep "System config was processed" /tmp/upgrade.log
    bin/magento app:config:status'
expect yes no file

echo "=== 3. remove them: lock the values in env.php, then dump"
inside "cp -p app/etc/config.php ${BACKUP}/config-with-secrets.php"
set_secrets env --lock-env
expect yes yes env
inside "${DUMP}"
expect no yes env

echo "=== 4. another server gets the new config.php"
inside "cp -p ${BACKUP}/env.php app/etc/env.php"
forget_import
inside 'bin/magento app:config:import -n'
expect no no database

echo "=== 5. dump without locking first, and nothing in the database"
inside "cp -p ${BACKUP}/config-with-secrets.php app/etc/config.php"
delete_secrets
expect yes no file
inside "${DUMP}"
expect no no nothing

echo "=== clean up"
inside "cp -p ${BACKUP}/config.php ${BACKUP}/env.php app/etc/; rm -rf ${BACKUP}"
forget_import
delete_secrets
inside 'bin/magento cache:flush > /dev/null; bin/magento app:config:status'
echo "OK: app:config:dump leaves the module's secrets out of config.php"
