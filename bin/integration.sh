#!/bin/sh
# Runs tests/Integration/container-integration.php inside the plugin-lab FOSSBilling
# container (it needs FOSSBilling's bootstrap and database) and exits with its status.
#
#   composer test:integration          (lab at ../plugin-lab)
#   LIDDIE_LAB_DIR=/path/to/plugin-lab composer test:integration
set -eu

root=$(cd "$(dirname "$0")/.." && pwd)
lab=${LIDDIE_LAB_DIR:-"$root/../plugin-lab"}
if [ ! -f "$lab/compose.yaml" ]; then
    echo "The plugin lab was not found at $lab (set LIDDIE_LAB_DIR)." >&2
    exit 2
fi

cd "$lab"
MSYS_NO_PATHCONV=1 docker compose exec -T fossbilling sh -c 'cat > /tmp/liddie-it.php' < "$root/tests/Integration/container-integration.php"
MSYS_NO_PATHCONV=1 docker compose exec -T -u www-data fossbilling php /tmp/liddie-it.php
