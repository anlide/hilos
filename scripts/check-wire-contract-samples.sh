#!/bin/sh
set -eu

if ! php_addresses=$(docker compose -f framework/docker/docker-compose.yml run --rm --no-deps -T \
    hilos-cli-test php scripts/read-wire-contracts.php /hilos </dev/null); then
    printf '%s\n' 'WIRE-CONTRACT PHP reader failed for /hilos (scripts/read-wire-contracts.php)' >&2
    exit 1
fi

# Run as the checkout owner without preparing the output directories that fe-build owns.
printf '%s\n' "$php_addresses" | docker compose -f framework/docker/docker-compose.frontend.yml run --rm --no-deps -T --entrypoint sh \
    hilos-frontend-cli /hilos/framework/docker/test-writer-exec.sh /hilos -- node /hilos/scripts/check-wire-contract-samples.mjs /hilos
