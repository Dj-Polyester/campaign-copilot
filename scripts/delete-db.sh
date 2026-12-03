#!/usr/bin/env bash
set -euo pipefail

# Always use this project's compose file, independent of current directory.
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
compose=(docker compose --project-name insider-one --project-directory "$root" -f "$root/compose.yaml")
volume=insider-one_postgres_data

if [[ "${1:-}" != "--force" ]]; then
    printf 'This deletes ALL data in %s. Continue? [y/N] ' "$volume"
    read -r answer
    case "$answer" in y|Y|yes|YES) ;; *) echo 'Cancelled.'; exit 1 ;; esac
fi

# Remove only the postgres service and its named data volume.
"${compose[@]}" rm --stop --force postgres
if docker volume inspect "$volume" >/dev/null 2>&1; then
    docker volume rm "$volume"
fi
echo 'Insider One database deleted.'
