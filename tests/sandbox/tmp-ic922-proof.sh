#!/usr/bin/env bash
# Temporary proof for #282. Reverted before review.
set -euo pipefail
docker compose -f tests/sandbox/docker-compose.yml exec -T magento bash -s <<'SH'
set -euo pipefail
cd /var/www/html
V=$(bin/magento --version --no-ansi | grep -oE '2\.4\.[0-9]+(-p[0-9]+)?')
case "$V" in 2.4.[4-7]*) D=300 ;; *) D=1000 ;; esac
echo "PROOF version=$V expected_default=$D"
grep -nE 'queryDepth|queryComplexity' vendor/magento/module-graph-ql/etc/di.xml app/code/Magento/GraphQl/etc/di.xml 2>/dev/null || true

show() { # label, expected gaps
  bin/magento cache:flush >/dev/null
  bin/magento ironcart:scan --format=json > /tmp/p.json || true
  php -r '
    $f = json_decode(file_get_contents("/tmp/p.json"), true)["findings"];
    $ids = array_column($f, "id");
    in_array("IC-923", $ids, true) || exit("PROOF FAIL: PWA checks did not run\n");
    $got = [];
    foreach ($f as $x) { if ($x["id"] === "IC-922") { $got[] = $x["evidence"]["gaps"] ?? $x["evidence"]; } }
    $got = json_encode($got);
    echo "PROOF ", $argv[1], ": IC-922 = ", $got, "\n";
    if ($got !== $argv[2]) { echo "PROOF FAIL: expected ", $argv[2], "\n"; exit(1); }
  ' "$1" "$2"
}
limits() { # depth, complexity
  cat > app/code/Proof/Limit/etc/di.xml <<XML
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
  <type name="Magento\\Framework\\GraphQl\\Query\\QueryComplexityLimiter"><arguments>
    <argument name="queryDepth" xsi:type="number">$1</argument>
    <argument name="queryComplexity" xsi:type="number">$2</argument>
  </arguments></type>
</config>
XML
}

echo '{}' > pwa-studio.config.json
show "stock limits" '[]'

mkdir -p app/code/Proof/Limit/etc
echo '<?php \Magento\Framework\Component\ComponentRegistrar::register("module", "Proof_Limit", __DIR__);' > app/code/Proof/Limit/registration.php
echo '<?xml version="1.0"?><config><module name="Proof_Limit"><sequence><module name="Magento_GraphQl"/></sequence></module></config>' > app/code/Proof/Limit/etc/module.xml
limits 20 $((D + 1))
bin/magento module:enable Proof_Limit >/dev/null
show "complexity raised by 1" "[[{\"di_argument\":\"queryComplexity\",\"observed\":$((D + 1)),\"ceiling\":$D,\"reason\":\"above_ceiling\"}]]"
limits 0 "$D"
show "depth 0" '[[{"di_argument":"queryDepth","observed":0,"ceiling":20,"reason":"disabled"}]]'

bin/magento module:disable Proof_Limit >/dev/null
rm -rf app/code/Proof pwa-studio.config.json
bin/magento cache:flush >/dev/null
echo "PROOF PASS on $V"
SH
