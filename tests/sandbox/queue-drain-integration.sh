#!/usr/bin/env bash
#
# IronCart_Scan: queue-drain integration assertion (sandbox only).
#
# Proves on a real Magento that the ironcart_scan_consumer_drain cron job
# (Cron\DrainScanConsumer) always returns, and that it does not lose a
# queued scan. Magento's queue consumer waits for a message by default
# (Magento\Framework\MessageQueue\CallbackInvoker), so a drain without an
# idle limit stays `running` until somebody queues a scan. See
# IronCartLabs/IronCartM2#249.
#
# Runs on the CI runner (or a developer machine) from the module root,
# against the docker-compose sandbox after setup:install + setup:upgrade:
#
#   bash tests/sandbox/queue-drain-integration.sh
#
# Every cron tick below runs in the foreground under `timeout`, so a drain
# that waits forever fails the script instead of hanging the CI job. Each
# case reports its own failure and the script carries on, so one run shows
# every case. Cases:
#   1. Nothing queued: the tick ends `success` within a few seconds.
#   2. A `queued` row whose queue message is gone (or was taken by another
#      consumer): same, and the row is left alone.
#   3. Two queued scans: one tick runs exactly one, the next tick runs the
#      other. Nothing is lost when a tick stops.
#   4. A queued scan on a store whose lock provider is `file` instead of
#      the default `db`. File locks are not re-entrant within a process.
#   5. A queued scan with Magento's own consumers_runner active, and the
#      consumer process it starts goes away again.
#   6. Two overlapping scans, with the `db` and the `file` lock provider:
#      the drain job runs scan A while consumers_runner picks up scan B.
#      B waits instead of being put back on the queue in a tight loop, runs
#      after A, and never alongside it. See IronCartLabs/IronCartM2#270.
#      Prints how many queue messages, queue rows and log lines one wait
#      costs.
#   7. A scan process killed half way: the next queued scan still runs.
#      Prints the state the killed run is left in.
#
# No scan is uploaded and no outbound request is made: the hosted features
# stay at their default (off).
#
# Copyright (c) Ironcart (https://ironcart.dev). Licensed under MIT.

set -euo pipefail

COMPOSE=(docker compose -f tests/sandbox/docker-compose.yml)
DRAIN_JOB=ironcart_scan_consumer_drain
IDLE_TICK_TIMEOUT=45
IDLE_JOB_MAX_SECONDS=10
SCAN_TICK_TIMEOUT=240
OVERLAP_MAX_REQUEUES=2
failures=0

query() {
    "${COMPOSE[@]}" exec -T mariadb mariadb -umagento -pmagento magento -N -B -e "$1"
}

magento() {
    "${COMPOSE[@]}" exec -T magento php bin/magento "$@"
}

fail() {
    echo "::error::$1"
    failures=$((failures + 1))
}

# Queue one scan the way the admin button does; prints the run id.
publish_scan() {
    "${COMPOSE[@]}" exec -T magento php <<'PHP'
<?php
require 'app/bootstrap.php';
$om = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(\Magento\Framework\App\State::class)->setAreaCode('global');
echo $om->get(\IronCart\Scan\Model\ScanRunPublisher::class)->publish('cli');
PHP
}

run_status() {
    query "SELECT status FROM ironcart_scan_run WHERE entity_id = $1"
}

# Make one job due now and run its cron group in the foreground, in the
# process Magento would normally start for the group.
# Sets tick_rc (124 = killed by timeout), tick_status and tick_seconds
# (executed_at to finished_at of the job's cron_schedule row).
tick() {
    local group="$1" job="$2" limit="$3" row
    query "DELETE FROM cron_schedule WHERE job_code = '${job}'"
    query "INSERT INTO cron_schedule (job_code, status, created_at, scheduled_at) VALUES ('${job}', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    tick_rc=0
    "${COMPOSE[@]}" exec -T magento timeout -k 5 "${limit}" \
        php bin/magento cron:run --group="${group}" --bootstrap=standaloneProcessStarted=1 || tick_rc=$?
    row="$(query "SELECT status, IFNULL(TIMESTAMPDIFF(SECOND, executed_at, finished_at), -1) FROM cron_schedule WHERE job_code = '${job}' ORDER BY schedule_id LIMIT 1")"
    read -r tick_status tick_seconds <<<"${row}"
    echo "${job}: cron exit=${tick_rc}, row status=${tick_status}, job seconds=${tick_seconds}"
}

assert_idle_tick() {
    tick ironcart_scan "${DRAIN_JOB}" "${IDLE_TICK_TIMEOUT}"
    if [ "${tick_rc}" -eq 124 ]; then
        fail "$1: the drain was still running after ${IDLE_TICK_TIMEOUT}s and had to be killed (see IronCartLabs/IronCartM2#249)."
    elif [ "${tick_status}" != success ]; then
        fail "$1: the drain's cron_schedule row ended '${tick_status}', expected 'success'."
    elif [ "${tick_seconds}" -gt "${IDLE_JOB_MAX_SECONDS}" ]; then
        fail "$1: the drain took ${tick_seconds}s, expected at most ${IDLE_JOB_MAX_SECONDS}s."
    else
        echo "OK: $1"
    fi
}

expect_status() {
    local actual
    actual="$(run_status "$2")"
    if [ "${actual}" = "$3" ]; then
        echo "OK: $1: run $2 is ${actual}"
    else
        fail "$1: run $2 is '${actual}', expected '$3'."
    fi
}

echo "=== 1. nothing queued"
assert_idle_tick "empty queue"

echo "=== 2. queued row without a queue message"
query "INSERT INTO ironcart_scan_run (status, triggered_by) VALUES ('queued', 'cli')"
orphan="$(query "SELECT MAX(entity_id) FROM ironcart_scan_run")"
assert_idle_tick "queued row without a message"
expect_status "queued row without a message" "${orphan}" queued
query "DELETE FROM ironcart_scan_run WHERE entity_id = ${orphan}"

echo "=== 3. two queued scans, one per tick"
first="$(publish_scan)"
second="$(publish_scan)"
tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
expect_status "first tick" "${first}" succeeded
expect_status "first tick" "${second}" queued
tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
expect_status "second tick" "${second}" succeeded

echo "=== 4. queued scan with the file lock provider"
magento setup:config:set -n --lock-provider=file --lock-file-path=/var/www/html/var/ironcart-test-locks
run="$(publish_scan)"
tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
expect_status "file lock provider" "${run}" succeeded
magento setup:config:set -n --lock-provider=db

echo "=== 5. queued scan with Magento's consumers_runner active"
query "UPDATE queue_message_status s JOIN queue q ON q.id = s.queue_id SET s.status = 4 WHERE q.name = 'ironcart.scan.run.queue'"
run="$(publish_scan)"
tick consumers consumers_runner "${SCAN_TICK_TIMEOUT}"
for _ in $(seq 1 24); do
    tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
    status="$(run_status "${run}")"
    case "${status}" in succeeded | failed) break ;; esac
    sleep 5
done
expect_status "consumers_runner active" "${run}" succeeded

consumer_alive() {
    "${COMPOSE[@]}" exec -T magento bash -c \
        'cat /proc/[0-9]*/cmdline 2>/dev/null | tr "\0" " " | grep -q "queue:consumers:start [i]roncartScanRunConsumer"'
}
gone=0
for _ in $(seq 1 12); do
    if ! consumer_alive; then
        gone=1
        break
    fi
    sleep 5
done
if [ "${gone}" -eq 1 ]; then
    echo "OK: no idle ironcartScanRunConsumer process is left behind"
else
    fail "the ironcartScanRunConsumer process started by consumers_runner is still waiting on an empty queue after 60s."
fi

# Sandbox scans take about a second. To get a long one, block writes to the
# findings table: the scan is then really `running` and holds the scan lock
# until the table is released.
stall_scans() {
    query "LOCK TABLES ironcart_scan_finding READ; SELECT SLEEP($1); UNLOCK TABLES" </dev/null >/dev/null &
    stall_pid=$!
    sleep 2
}

# Run the drain job in the background and wait until run $1 is `running`.
start_drain() {
    (tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}") </dev/null &
    drain_pid=$!
    for _ in $(seq 1 40); do
        if [ "$(run_status "$1")" = running ]; then
            return
        fi
        sleep 0.2
    done
    fail "run $1 did not start."
}

count_rows() {
    query "SELECT COUNT(*) FROM $1"
}

count_requeue_log_lines() {
    "${COMPOSE[@]}" exec -T magento bash -c 'cat var/log/*.log 2>/dev/null | grep -c "re-publishing message" || true'
}

# $1 lock provider in use (for the messages), $2 how long the first scan runs.
overlap_case() {
    local label="overlapping scans, $1 lock provider, first scan about $2s" a b messages statuses locks lines requeues status order
    stall_scans "$2"
    a="$(publish_scan)"
    start_drain "${a}"
    b="$(publish_scan)"
    messages="$(count_rows queue_message)"
    statuses="$(count_rows queue_message_status)"
    locks="$(count_rows queue_lock)"
    lines="$(count_requeue_log_lines)"
    tick consumers consumers_runner "${SCAN_TICK_TIMEOUT}"
    wait "${stall_pid}" "${drain_pid}"
    for _ in $(seq 1 30); do
        status="$(run_status "${b}")"
        case "${status}" in succeeded | failed) break ;; esac
        # Covers a consumer that stopped at its message limit.
        tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
        sleep 2
    done
    requeues=$(($(count_rows queue_message) - messages))
    echo "MEASURED: ${label}: requeues=${requeues}" \
        "queue_message_status rows=$(($(count_rows queue_message_status) - statuses))" \
        "queue_lock rows=$(($(count_rows queue_lock) - locks))" \
        "log lines=$(($(count_requeue_log_lines) - lines))"
    query "SELECT entity_id, status, started_at, finished_at FROM ironcart_scan_run WHERE entity_id IN (${a}, ${b})"
    if [ "${requeues}" -gt "${OVERLAP_MAX_REQUEUES}" ]; then
        fail "${label}: one waiting scan was put back on the queue ${requeues} times, expected at most ${OVERLAP_MAX_REQUEUES} (see IronCartLabs/IronCartM2#270)."
    fi
    expect_status "${label}, first scan" "${a}" succeeded
    expect_status "${label}, waiting scan" "${b}" succeeded
    order="$(query "SELECT b.started_at >= a.finished_at FROM ironcart_scan_run a, ironcart_scan_run b WHERE a.entity_id = ${a} AND b.entity_id = ${b}")"
    if [ "${order}" = 1 ]; then
        echo "OK: ${label}: the second scan started after the first ended"
    else
        fail "${label}: the two scans ran at the same time."
    fi
}

echo "=== 6. two overlapping scans"
overlap_case db 25
magento setup:config:set -n --lock-provider=file --lock-file-path=/var/www/html/var/ironcart-test-locks
overlap_case file 25
magento setup:config:set -n --lock-provider=db
# Longer than ScanRunConsumer::LOCK_WAIT_SECONDS, so one requeue is expected.
overlap_case db 75

echo "=== 7. scan process killed half way"
stall_scans 10
killed="$(publish_scan)"
start_drain "${killed}"
"${COMPOSE[@]}" exec -T magento bash -c '
    for dir in /proc/[0-9]*; do
        cmd="$(tr "\0" " " < "${dir}/cmdline" 2>/dev/null || true)"
        case "${cmd}" in
            *"for dir in"* | timeout*) ;;
            *"cron:run --group=ironcart_scan"*) kill -9 "${dir#/proc/}" && echo "killed: ${cmd}" ;;
        esac
    done
'
wait "${stall_pid}" "${drain_pid}"
next="$(publish_scan)"
tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
expect_status "scan queued after a crash" "${next}" succeeded
tick ironcart_scan "${DRAIN_JOB}" "${SCAN_TICK_TIMEOUT}"
echo "MEASURED: killed run ${killed}: row=$(run_status "${killed}"), its queue message status=$(query "SELECT s.status FROM queue_message_status s JOIN queue_message m ON m.id = s.message_id WHERE m.topic_name = 'ironcart.scan.run' AND m.body LIKE '%${killed}%' ORDER BY s.id DESC LIMIT 1") (3 = in progress, 4 = complete)"
query "DELETE FROM ironcart_scan_run WHERE entity_id = ${killed}"

echo "--- var/log/ironcart_scan.log (tail):"
"${COMPOSE[@]}" exec -T magento bash -c 'tail -n 20 var/log/ironcart_scan.log 2>/dev/null || echo "(no such file)"'

# Leave no module rows for cron-schedule-integration.sh, which asserts that
# Magento creates them itself.
query "DELETE FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%'"

if [ "${failures}" -ne 0 ]; then
    echo "queue-drain-integration: ${failures} failure(s)"
    exit 1
fi
echo "queue-drain-integration: PASS"
