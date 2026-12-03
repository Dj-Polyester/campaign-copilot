#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
"$root/scripts/delete-db.sh" "$@"
docker compose --project-name insider-one --project-directory "$root" -f "$root/compose.yaml" up -d --wait postgres
echo 'Insider One database recreated.'
