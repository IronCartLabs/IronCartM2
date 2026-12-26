#!/usr/bin/env bash
#
# IronCart_Scan: cron scheduling integration assertion (sandbox only).
#
# Proves that Magento's cron framework actually schedules and runs the
# module's jobs. A job declared in etc/crontab.xml under a group that has
# no etc/cron_groups.xml declaration gets no cron_schedule rows at all:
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
#   4. Runs `bin/magento cron:run` again, as the system crontab does every
#      minute, and fails unless an ironcart_scan_upload_cron row reaches
#      status `success`: the scheduled job is not only planned, Magento
#      executes it.
#   5. Fails unless an ironcart_scan_consumer_drain row reaches `success`
#      too, with nothing queued. Before IronCartLabs/IronCartM2#249 that
#      row stayed `running`. queue-drain-integration.sh covers the drain
#      in detail; this proves it under a plain `bin/magento cron:run`.
#   6. Prints what the module jobs did (status, messages, live processes,
#      module log). Informational.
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

cron_run() {
    "${COMPOSE[@]}" exec -T magento bash -lc 'cd /var/www/html && bin/magento cron:run'
}

report() {
    echo "--- module rows in cron_schedule, by job and status:"
    query "SELECT job_code, status, COUNT(*) FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%' GROUP BY job_code, status" || true
    echo "--- module rows that are no longer pending:"
    query "SELECT job_code, status, scheduled_at, executed_at, finished_at, IFNULL(messages, '') FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%' AND status <> 'pending' ORDER BY schedule_id" || true
    echo "--- cron_schedule rows in total (every group):"
    query "SELECT COUNT(*) FROM cron_schedule" || true
    echo "--- cron and queue-consumer processes alive in the magento container:"
    "${COMPOSE[@]}" exec -T magento bash -lc '
        for dir in /proc/[0-9]*; do
            cmd="$(tr "\0" " " < "${dir}/cmdline" 2>/dev/null || true)"
            case "${cmd}" in
                *"for dir in"*) ;;
                *cron:run*|*queue:consumers:start*) echo "pid ${dir#/proc/}: ${cmd}" ;;
            esac
        done
    ' || true
    echo "--- var/log/ironcart_scan.log (tail):"
    "${COMPOSE[@]}" exec -T magento bash -lc 'tail -n 20 /var/www/html/var/log/ironcart_scan.log 2>/dev/null || echo "(no such file)"' || true
}

"${COMPOSE[@]}" exec -T magento bash -lc '
    set -euo pipefail
    cd /var/www/html
    bin/magento config:set ironcart_scan/cron/schedule "* * * * *"
    bin/magento cache:flush
'
cron_run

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

if [ "${#missing[@]}" -ne 0 ]; then
    report
    echo "::error::bin/magento cron:run created no cron_schedule rows for: ${missing[*]}. The module's cron group is not being scheduled (see IronCartLabs/IronCartM2#243)."
    exit 1
fi
echo "OK: cron:run scheduled ${JOBS[*]}"

succeeded=0
for attempt in $(seq 1 "${ATTEMPTS}"); do
    succeeded="$(query "SELECT COUNT(*) FROM cron_schedule WHERE job_code = 'ironcart_scan_upload_cron' AND status = 'success'")"
    if [ "${succeeded}" -gt 0 ]; then
        break
    fi
    echo "attempt ${attempt}/${ATTEMPTS}: ironcart_scan_upload_cron has not run yet; running cron again"
    sleep "${SLEEP_SECONDS}"
    cron_run
done

drained=0
for attempt in $(seq 1 "${ATTEMPTS}"); do
    drained="$(query "SELECT COUNT(*) FROM cron_schedule WHERE job_code = 'ironcart_scan_consumer_drain' AND status = 'success'")"
    if [ "${drained}" -gt 0 ]; then
        break
    fi
    echo "attempt ${attempt}/${ATTEMPTS}: ironcart_scan_consumer_drain has not finished yet; running cron again"
    sleep "${SLEEP_SECONDS}"
    cron_run
done

report

if [ "${drained}" -eq 0 ]; then
    echo "::error::ironcart_scan_consumer_drain never reached status success with nothing queued. The drain job is waiting on an empty queue (see IronCartLabs/IronCartM2#249)."
    exit 1
fi
echo "OK: Magento finished ironcart_scan_consumer_drain (${drained} run(s) with status success)"

if [ "${succeeded}" -eq 0 ]; then
    echo "::error::ironcart_scan_upload_cron was scheduled but never reached status success. Magento is not executing the module's scheduled job (see IronCartLabs/IronCartM2#243)."
    exit 1
fi
echo "OK: Magento executed ironcart_scan_upload_cron (${succeeded} run(s) with status success)"
