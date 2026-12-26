#!/usr/bin/env bash
#
# IronCart_Scan: response bodies reach the cURL clients (sandbox only).
#
# Releases v1.3.0 to v1.6.3 threw away every response body: the CVE lookup
# always ended in IC-061 and an upload never showed its report link. Unit
# tests replace the clients, so only a real transfer shows this. See
# IronCartLabs/IronCartM2#273.
#
#   bash tests/sandbox/curl-response-integration.sh
#
# Run it from the module root after setup:install + setup:upgrade, with
# openssl and python3 on the machine that runs the script.
#
# It points ironcart.dev at a local HTTPS stub inside the container
# (curl-response-stub-server.php) and then runs:
#   1. bin/magento ironcart:scan --upload with the CVE lookup on, and checks
#      the finding and the report link.
#   2. The same scan, without the upload, when the CVE endpoint answers 503
#      because it could not look up every package.
#   3. The three clients directly (curl-response-probe.php), with error
#      statuses, malformed, oversized and hostile answers.
#
# Nothing reaches the real ironcart.dev: the only CA these runs trust is the
# throwaway one, so a TLS handshake with the real host fails.
#
# Copyright (c) Ironcart (https://ironcart.dev). Licensed under MIT.

set -euo pipefail

COMPOSE=(docker compose -f tests/sandbox/docker-compose.yml)
DIR=/tmp/curl-stub
WORK="$(mktemp -d)"
failures=0

fail() {
    echo "::error::curl-response-integration: $1"
    failures=$((failures + 1))
}

inside() {
    "${COMPOSE[@]}" exec -T magento bash -lc "set -euo pipefail; cd /var/www/html; $1"
}

as_root() {
    "${COMPOSE[@]}" exec -T -u root magento bash -c "$1"
}

clean_up() {
    # The bracket keeps pkill from matching the shell it runs in. /etc/hosts
    # is a mount, so it is rewritten in place.
    as_root "pkill -f '[c]url-stub/stub.php'; rm -rf ${DIR}
        grep -v 'ironcart.dev' /etc/hosts > /tmp/hosts; cat /tmp/hosts > /etc/hosts; rm /tmp/hosts" || true
    inside "bin/magento config:set ironcart_scan/cve/enabled 0; bin/magento cache:flush" > /dev/null || true
    rm -rf "${WORK}"
}
trap clean_up EXIT

echo "=== stub"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=ironcart.dev \
    -addext subjectAltName=DNS:ironcart.dev -keyout "${WORK}/key.pem" -out "${WORK}/crt.pem" 2> /dev/null
inside "rm -rf ${DIR}; mkdir -p ${DIR}; : > ${DIR}/requests; echo 200 > ${DIR}/case"
# One file for server key and CA; the key is thrown away with the sandbox.
cat "${WORK}/crt.pem" "${WORK}/key.pem" | "${COMPOSE[@]}" exec -T magento bash -c "cat > ${DIR}/cert.pem"
"${COMPOSE[@]}" exec -T magento bash -c "cat > ${DIR}/stub.php" < tests/sandbox/curl-response-stub-server.php
"${COMPOSE[@]}" exec -T magento bash -c "cat > ${DIR}/probe.php" < tests/sandbox/curl-response-probe.php
as_root "echo '127.0.0.1 ironcart.dev' >> /etc/hosts"
# Root, because the clients pin the port to 443.
"${COMPOSE[@]}" exec -d -u root magento \
    bash -c "exec php ${DIR}/stub.php ${DIR}/cert.pem ${DIR} > ${DIR}/log 2>&1"
inside "for i in \$(seq 1 20); do [ -e ${DIR}/ready ] && exit 0; sleep 0.5; done; cat ${DIR}/log; exit 1"
inside "getent ahosts ironcart.dev | grep -q '^127.0.0.1 '"

echo "=== 1. bin/magento ironcart:scan --upload with the CVE lookup on"
inside "bin/magento config:set ironcart_scan/cve/enabled 1; bin/magento cache:flush > /dev/null"
STATUS=0
OUTPUT="$(inside "IRONCART_SCAN_UPLOAD_ENABLED=1 IRONCART_SCAN_UPLOAD_TOKEN=stub-token \
    php -d curl.cainfo=${DIR}/cert.pem bin/magento ironcart:scan --upload \
    --format=json --output=${DIR}/scan.json" 2>&1)" || STATUS=$?
echo "exit ${STATUS}: ${OUTPUT}"
echo "requests the stub answered:"
inside "cat ${DIR}/requests" | tee "${WORK}/requests"
inside "cat ${DIR}/scan.json" > "${WORK}/scan.json"
[ "${STATUS}" -eq 0 ] || fail "expected exit 0, got ${STATUS}"
grep -q '"path":"/api/cve"' "${WORK}/requests" || fail "the scan did not call /api/cve"
grep -q '"path":"/api/scan/ingest"' "${WORK}/requests" || fail "the scan did not call /api/scan/ingest"
case "${OUTPUT}" in
    *"Scan uploaded: https://ironcart.dev/scan/stub-view"*) ;;
    *) fail "the output does not show the report link" ;;
esac
# Magento's own lockfile holds branch packages from 2.4.8 on. They are not looked
# up, so IC-061 must name exactly those, and be absent when there are none.
inside "cat composer.lock" > "${WORK}/composer.lock"
python3 - "${WORK}/scan.json" "${WORK}/composer.lock" <<'PY' || fail "the CVE findings are wrong"
import json, sys

findings = [f for f in json.load(open(sys.argv[1]))['findings'] if f['id'] in ('IC-060', 'IC-061')]
print('CVE findings in the report:', json.dumps(findings, indent=2))
lock = json.load(open(sys.argv[2]))
branches = sorted(p['name'] for p in lock['packages'] + lock['packages-dev']
                  if p['version'].lower().startswith('dev-') or p['version'].lower().endswith('-dev'))
print('packages installed from a branch:', branches)
assert [f['id'] for f in findings] == ['IC-060'] + (['IC-061'] if branches else []), 'unexpected findings'
assert findings[0]['severity'] == 'critical', findings[0]['severity']
assert findings[0]['evidence']['advisory_id'] == 'CVE-2099-0001'
if branches:
    evidence = findings[1]['evidence']
    assert findings[1]['severity'] == 'info', findings[1]['severity']
    assert evidence['status'] == 'incomplete', evidence
    assert sorted(evidence['packages']) == branches, evidence
    assert evidence['unreadable_answers'] == 0, evidence
PY

echo "=== 2. the CVE endpoint could not look up every package"
inside "echo 503 > ${DIR}/case
    php -d curl.cainfo=${DIR}/cert.pem bin/magento ironcart:scan --format=json --output=${DIR}/scan.json"
inside "cat ${DIR}/scan.json" > "${WORK}/scan.json"
python3 - "${WORK}/scan.json" <<'PY' || fail "a 503 must end in IC-061"
import json, sys

ids = [f['id'] for f in json.load(open(sys.argv[1]))['findings'] if f['id'] in ('IC-060', 'IC-061')]
print('CVE findings after a 503:', ids)
assert ids == ['IC-061']
PY

echo "=== 3. the clients"
inside "php -d curl.cainfo=${DIR}/cert.pem ${DIR}/probe.php ${DIR}" || fail "a client returned something else"

if [ "${failures}" -gt 0 ]; then
    echo "${failures} failure(s)"
    exit 1
fi
echo "OK: response bodies reach the clients"
