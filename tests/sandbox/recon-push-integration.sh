#!/usr/bin/env bash
#
# IronCart_Scan: Recon sender integration assertion (sandbox only).
#
# Runs bin/magento ironcart:recon:push and its cron job on a real Magento
# against a local HTTPS stub (recon-stub-server.php). Nothing is sent to
# ironcart.dev. See IronCartLabs/IronCartM2#254.
#
#   bash tests/sandbox/recon-push-integration.sh
#
# Run it from the module root after setup:install + setup:upgrade, with
# openssl and python3 on the machine that runs the script.
#
# What it asserts:
#   1. Without a key the command stops with exit code 2.
#   2. The key set through config:set is stored encrypted.
#   3. The dry run prints two events with the public URL and never the admin
#      domain, also when Magento runs as the admin store (as cron does). Three
#      layouts: a custom admin URL, and the admin domain at default scope with
#      the public URL on the website or on the store view.
#   4. A push over TLS signs what it sends, retries a 503 with the same body
#      and a new nonce, and handles 200, 401, 429 and an oversized response.
#   5. It refuses an untrusted certificate and a host outside the allow list.
#   6. Magento cron runs the job: `success` when delivered, `error` with a
#      fixed message on a 401.
#   7. The secret, signatures and the response body are in no output, no log
#      file and no cron_schedule row.
#
# Copyright (c) Ironcart (https://ironcart.dev). Licensed under MIT.

set -euo pipefail

COMPOSE=(docker compose -f tests/sandbox/docker-compose.yml)
STORE_ID=11111111-2222-4333-8444-555555555555
SECRET=sandbox-secret-not-a-real-key-0123456789
PORT=8443
DIR=/tmp/recon-stub
WORK="$(mktemp -d)"

fail() {
    echo "::error::recon-push-integration: $1"
    exit 1
}

inside() {
    "${COMPOSE[@]}" exec -T magento bash -lc "set -euo pipefail; cd /var/www/html; $1"
}

query() {
    "${COMPOSE[@]}" exec -T mariadb mariadb -umagento -pmagento magento -N -B -e "$1"
}

set_base_url() { # scope, scope id, path, value
    query "INSERT INTO core_config_data (scope, scope_id, path, value) VALUES ('$1', $2, '$3', '$4')
           ON DUPLICATE KEY UPDATE value = VALUES(value)"
}

# Runs a push with the stub's certificate trusted. Sets OUTPUT and STATUS.
push() { # stub answers
    inside "echo '$1' > ${DIR}/answers; : > ${DIR}/requests"
    STATUS=0
    OUTPUT="$(inside "php -d curl.cainfo=${DIR}/cert.pem bin/magento ironcart:recon:push" 2>&1)" || STATUS=$?
    echo "--- stub answers '$1': exit ${STATUS}: ${OUTPUT}"
    echo "${OUTPUT}" >> "${WORK}/output"
    inside "cat ${DIR}/requests" > "${WORK}/requests"
}

expect() { # exit code, number of requests, text in the output
    [ "${STATUS}" -eq "$1" ] || fail "expected exit $1, got ${STATUS}"
    [ "$(wc -l < "${WORK}/requests")" -eq "$2" ] || fail "expected $2 request(s), got $(wc -l < "${WORK}/requests")"
    case "${OUTPUT}" in *"$3"*) ;; *) fail "expected '$3' in the output" ;; esac
}

clear_base_urls() {
    query "DELETE FROM core_config_data WHERE path = 'web/secure/base_url'
           OR (scope = 'stores' AND scope_id = 0 AND path = 'web/unsecure/base_url')"
}

custom_admin_url() { # the two stores/0 rows are what the admin saves
    clear_base_urls
    set_base_url default 0 web/secure/base_url https://shop.example.test/
    set_base_url stores 0 web/secure/base_url https://admin-only.example.test/
    set_base_url stores 0 web/unsecure/base_url https://admin-only.example.test/
}

admin_url_at_default_scope() { # scope and ID that hold the public URL
    clear_base_urls
    set_base_url default 0 web/secure/base_url https://admin-only.example.test/
    set_base_url "$1" "$2" web/secure/base_url https://shop.example.test/
}

dry_run() {
    inside 'bin/magento cache:flush > /dev/null'
    inside 'bin/magento ironcart:recon:push --dry-run' > "${WORK}/dry-run"
    inside 'MAGE_RUN_CODE=admin MAGE_RUN_TYPE=store bin/magento ironcart:recon:push --dry-run' \
        > "${WORK}/dry-run-admin"
    cat "${WORK}/dry-run" "${WORK}/dry-run-admin" >> "${WORK}/output"
    python3 "${WORK}/check-dry-run.py" "${WORK}/dry-run" "${WORK}/dry-run-admin"
}

# The row is due one minute ago, not now. Magento deletes a pending row whose
# time is exactly a whole minute, from the current one on, when that minute
# does not match the job's schedule. "Now" hit that about once in 60 runs (#292).
run_cron_job() { # stub answers, expected cron_schedule status
    inside "echo '$1' > ${DIR}/answers; : > ${DIR}/requests"
    query "DELETE FROM cron_schedule WHERE job_code = 'ironcart_scan_recon_push';
           INSERT INTO cron_schedule (job_code, status, created_at, scheduled_at)
           VALUES ('ironcart_scan_recon_push', 'pending', UTC_TIMESTAMP(), UTC_TIMESTAMP() - INTERVAL 1 MINUTE)"
    inside "timeout 120 php -d curl.cainfo=${DIR}/cert.pem bin/magento cron:run \
        --group=ironcart_scan --bootstrap=standaloneProcessStarted=1" || true
    query "SELECT status, IFNULL(messages, '') FROM cron_schedule
           WHERE job_code = 'ironcart_scan_recon_push' AND executed_at IS NOT NULL" | tee "${WORK}/cron"
    cat "${WORK}/cron" >> "${WORK}/output"
    grep -q "^$2" "${WORK}/cron" || fail "expected the cron job to end with status $2"
}

echo "=== 1. no key"
STATUS=0
OUTPUT="$(inside 'bin/magento ironcart:recon:push --dry-run' 2>&1)" || STATUS=$?
echo "${OUTPUT}"
[ "${STATUS}" -eq 2 ] || fail "expected exit 2 without a key, got ${STATUS}"

echo "=== 2. configuration"
inside "
    bin/magento config:set ironcart_scan/recon/connection_key icr1.${STORE_ID}.${SECRET} > /dev/null
    bin/magento config:set ironcart_scan/recon/endpoint https://localhost:${PORT}/api/magento-recon/events
    bin/magento config:set ironcart_scan/recon/allowed_host localhost
    # So the queue drain job cannot hold the cron run below (#249).
    bin/magento setup:config:set -n --consumers-wait-for-messages=0
    bin/magento cache:flush > /dev/null
"
STORED="$(query "SELECT value FROM core_config_data WHERE path = 'ironcart_scan/recon/connection_key'")"
[ -n "${STORED}" ] || fail "the connection key was not stored"
case "${STORED}" in *"${SECRET}"*) fail "the connection key is stored in plain text" ;; esac

echo "=== 3. dry run"
cat > "${WORK}/check-dry-run.py" <<'PY'
import json, sys

for path in sys.argv[1:]:
    text = open(path).read()
    assert 'admin-only' not in text, f'{path}: the custom admin URL is in the output'
    modules, health = [json.loads(line) for line in text.splitlines()]
    assert modules['eventType'] == 'magento_recon.modules.reported'
    assert health['eventType'] == 'magento_recon.health.reported'
    urls = {'baseUrl': 'https://shop.example.test', 'baseUrls': ['https://shop.example.test']}
    assert health['store'] == urls, health
    assert {k: modules['store'][k] for k in urls} == urls, modules['store']
    assert modules['store']['magentoEdition'] == 'oss', modules['store']
    assert 100 < len(modules['modules']) <= 1000, len(modules['modules'])
    names = [m['name'] for m in modules['modules']]
    assert 'magento/product-community-edition' in names
    for entry in modules['modules']:
        assert sorted(entry) == ['composerPackage', 'enabled', 'name', 'source', 'version'], entry
        assert '://' not in entry['name'] + entry['version'], entry
    assert len(text.splitlines()[0].encode()) < 1024 * 1024
    print('dry run OK:', len(names), 'packages,', len(text), 'bytes,', json.dumps(modules['store']))
    print('health event:', json.dumps(health))
PY
echo "--- admin domain at default scope, public URL on the website"
admin_url_at_default_scope websites 1
dry_run
echo "--- admin domain at default scope, public URL on the store view"
admin_url_at_default_scope stores 1
dry_run
echo "--- custom admin URL; the rest of the script keeps this one"
custom_admin_url
dry_run

echo "=== 4. push against the stub"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost -keyout "${WORK}/key.pem" -out "${WORK}/crt.pem" 2> /dev/null
inside "rm -rf ${DIR}; mkdir -p ${DIR}"
# One file for server key and CA; the key is thrown away with the sandbox.
cat "${WORK}/crt.pem" "${WORK}/key.pem" | "${COMPOSE[@]}" exec -T magento bash -c "cat > ${DIR}/cert.pem"
"${COMPOSE[@]}" exec -T magento bash -c "cat > ${DIR}/stub.php" < tests/sandbox/recon-stub-server.php
"${COMPOSE[@]}" exec -d -e RECON_STUB_SECRET="${SECRET}" magento \
    bash -c "exec php ${DIR}/stub.php ${DIR}/cert.pem ${PORT} ${DIR} > ${DIR}/log 2>&1"
inside "for i in \$(seq 1 20); do [ -e ${DIR}/ready ] && exit 0; sleep 0.5; done; cat ${DIR}/log; exit 1" \
    || fail "the stub did not start"

push "503 202 202"
expect 0 3 "magento_recon.health.reported: accepted"
python3 - "${WORK}/requests" <<'PY'
import json, sys

first, retry, health = [json.loads(line) for line in open(sys.argv[1])]
for request in (first, retry, health):
    assert request['signature_valid'] is True, 'signature does not verify'
    assert request['request'] == 'POST /api/magento-recon/events HTTP/1.1', request['request']
    assert request['user_agent'].startswith('ironcart-magento-scan/'), request['user_agent']
    assert not request['cookie'], 'no cookies may be sent'
assert first['body'] == retry['body'], 'the retry must repeat the event'
assert len({r['nonce'] for r in (first, retry, health)}) == 3, 'every request needs its own nonce'
assert json.loads(first['body'])['eventType'] == 'magento_recon.modules.reported'
assert json.loads(health['body'])['eventType'] == 'magento_recon.health.reported'
print('push OK: three signed requests, one of them a retry')
PY

push "200 200"
expect 0 2 "already received"
push "401"
expect 1 1 "did not accept the connection key"
push "429"
expect 1 1 "retry after 17 seconds"
push "202-large"
expect 1 1 "the connection failed"

echo "=== 5. refusals"
inside "echo '202 202' > ${DIR}/answers; : > ${DIR}/requests"
STATUS=0
OUTPUT="$(inside 'bin/magento ironcart:recon:push' 2>&1)" || STATUS=$?
echo "${OUTPUT}"
inside "cat ${DIR}/requests" > "${WORK}/requests"
expect 1 0 "the connection failed"

inside "bin/magento config:set ironcart_scan/recon/allowed_host ironcart.dev > /dev/null; bin/magento cache:flush > /dev/null"
push "202 202"
expect 1 0 "no connection was opened"
inside "bin/magento config:set ironcart_scan/recon/allowed_host localhost > /dev/null; bin/magento cache:flush > /dev/null"

echo "=== 6. cron"
run_cron_job "202 202" success
inside "cat ${DIR}/requests" > "${WORK}/requests"
[ "$(wc -l < "${WORK}/requests")" -eq 2 ] || fail "expected two requests from cron"
if grep -q admin-only "${WORK}/requests"; then
    fail "cron sent the custom admin URL"
fi
grep -q '"signature_valid":true' "${WORK}/requests" || fail "the cron requests are not signed correctly"
run_cron_job "401" error
grep -q "did not accept the connection key" "${WORK}/cron" || fail "cron_schedule does not say what went wrong"

if [ "${PROOF:-}" = 1 ]; then
    echo "=== PROOF"
    proof() { # label, SQL to run first, scheduled_at, expected status or "deleted"
        inside "bin/magento cache:flush > /dev/null; echo '202 202' > ${DIR}/answers; : > ${DIR}/requests"
        query "$2; DELETE FROM cron_schedule WHERE job_code = 'ironcart_scan_recon_push';
               INSERT INTO cron_schedule (job_code, status, created_at, scheduled_at, messages)
               VALUES ('ironcart_scan_recon_push', 'pending', UTC_TIMESTAMP(), $3, 'proof')"
        local id at got
        id="$(query "SELECT schedule_id FROM cron_schedule WHERE messages = 'proof'")"
        at="$(query "SELECT scheduled_at FROM cron_schedule WHERE schedule_id = ${id}")"
        inside "timeout 120 php -d curl.cainfo=${DIR}/cert.pem bin/magento cron:run \
            --group=ironcart_scan --bootstrap=standaloneProcessStarted=1" > /dev/null || true
        got="$(query "SELECT status FROM cron_schedule WHERE schedule_id = ${id}")"
        echo "PROOF $1: scheduled_at ${at}: ${got:-deleted}"
        [ "${got:-deleted}" = "$4" ] || { echo "PROOF FAIL: expected $4"; PROOF_BAD=1; }
    }
    PROOF_BAD=0
    WHOLE_MINUTE="DO SLEEP(60.05 - MOD(UNIX_TIMESTAMP(NOW(6)), 60))"
    for i in 1 2 3; do
        proof "old insert on a whole minute" "${WHOLE_MINUTE}" "UTC_TIMESTAMP()" deleted
        proof "new insert on a whole minute" "${WHOLE_MINUTE}" "UTC_TIMESTAMP() - INTERVAL 1 MINUTE" success
    done
    for i in $(seq 1 10); do
        proof "new insert at any time" "DO 0" "UTC_TIMESTAMP() - INTERVAL 1 MINUTE" success
    done
    [ "${PROOF_BAD}" -eq 0 ] || fail "proof"
    echo "PROOF PASS"
fi

echo "=== 7. leaks"
inside 'cat var/log/*.log 2> /dev/null || true' >> "${WORK}/output"
for text in "${SECRET}" "sha256=" "STUB-RESPONSE-BODY"; do
    if grep -qF -- "${text}" "${WORK}/output"; then
        fail "'${text%%-*}...' found in the output, a log file or cron_schedule"
    fi
done
inside 'grep "Recon push" var/log/ironcart_scan.log' || fail "nothing about the push in var/log/ironcart_scan.log"

echo "=== clean up"
clear_base_urls
query "DELETE FROM core_config_data WHERE path LIKE 'ironcart_scan/recon/%';
       DELETE FROM cron_schedule WHERE job_code LIKE 'ironcart_scan%'"
# The bracket keeps pkill from matching the shell it runs in.
inside "pkill -f '[r]econ-stub/stub.php' || true; rm -rf ${DIR}
    bin/magento setup:config:set -n --consumers-wait-for-messages=1
    bin/magento cache:flush > /dev/null"
rm -rf "${WORK}"
echo "OK: Recon sender verified against the local stub"
