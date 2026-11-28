#!/usr/bin/env bash
#
# IronCart_Scan: cron scheduling integration assertion (sandbox only).
#
# Proves that Magento's cron framework actually schedules the module's
# jobs. A job declared in etc/crontab.xml under a group that has no
# etc/cron_groups.xml declaration gets no cron_schedule rows at all:
# Magento reads system/cron/<group>/schedule_ahead_for, which only exists
# for declared groups, and schedules zero minutes ahead when it is unset
# (Magento\Cron\Observer\ProcessCronQueueObserver::getScheduleTimeInterval
# and ::saveSchedule). See IronCartLabs/IronCartM2#243.
#
# Runs on the CI runner (or a developer machine) from the module root,
# against the docker-compose sandbox after setup:install + setup:upgrade:
#
#   bash tests/sandbox/cron-schedule-integration.sh
#
# What it does:
#   1. Sets ironcart_scan/cron/schedule to every minute, so the upload job
#      is due inside any scheduling window (the default is 03:00 daily).
#      ironcart_scan/cron/enabled stays 0, so the handler returns at its
#      gate: no scan runs and no outbound request is made.
#   2. Runs a plain `bin/magento cron:run`, exactly what the system
#      crontab installed by `bin/magento cron:install` runs.
#   3. Polls cron_schedule until both module jobs have rows, and fails if
#      they do not appear.
#
# Copyright (c) Ironcart (https://ironcart.dev). Licensed under MIT.

set -euo pipefail

COMPOSE=(docker compose -f tests/sandbox/docker-compose.yml)
JOBS=(ironcart_scan_upload_cron ironcart_scan_consumer_drain)
ATTEMPTS=18
SLEEP_SECONDS=5

query() {
    "${COMPOSE[@]}" exec -T mariadb mariadb -umagento -pmagento magento -N -B -e "$1"
}

"${COMPOSE[@]}" exec -T magento bash -lc '
    set -euo pipefail
    cd /var/www/html
    bin/magento config:set ironcart_scan/cron/schedule "* * * * *"
    bin/magento cache:flush
    bin/magento cron:run
'

missing=()
for attempt in $(seq 1 "${ATTEMPTS}"); do
    missing=()
    for job in "${JOBS[@]}"; do
        count="$(query "SELECT COUNT(*) FROM cron_schedule WHERE job_code = '${job}'")"
        if [ "${count}" -eq 0 ]; then
            missing+=("${job}")
        fi
    done
    if [ "${#missing[@]}" -eq 0 ]; then
        break
    fi
    echo "attempt ${attempt}/${ATTEMPTS}: no cron_schedule rows yet for: ${missing[*]}"
    sleep "${SLEEP_SECONDS}"
done

echo "cron_schedule rows by job (module jobs):"
query "SELECT job_code, status, COUNT(*) FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%' GROUP BY job_code, status" || true
echo "cron_schedule rows in total (every group), to show cron:run itself scheduled work:"
query "SELECT COUNT(*) FROM cron_schedule"

if [ "${#missing[@]}" -ne 0 ]; then
    echo "::error::bin/magento cron:run created no cron_schedule rows for: ${missing[*]}. The module's cron group is not being scheduled (see IronCartLabs/IronCartM2#243)."
    exit 1
fi

echo "OK: cron:run scheduled ${JOBS[*]}"
