#!/usr/bin/env bash
set -euo pipefail

# Select this checkout even when launched outside the project directory.
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
if [[ "$#" -gt 1 || ( "$#" -eq 1 && "$1" != --force ) ]]; then
    echo "Usage: $0 [--force]" >&2
    exit 2
fi
if [[ "${1:-}" != --force ]]; then
    read -r -p "Replace insider_one with fresh seed data? [y/N] " answer
    [[ "$answer" == [yY] ]] || exit 1
fi

# Stop active clients and replace only the application database, preserving sibling databases.
docker compose up -d --wait postgres
docker compose stop web worker
docker compose exec -T postgres dropdb -U insider --force --if-exists insider_one
docker compose exec -T postgres createdb -U insider insider_one
for script in database/init/*.sql; do
    docker compose exec -T postgres psql -X -v ON_ERROR_STOP=1 -U insider -d insider_one < "$script"
done

# Resume the application only after every schema and seed file has loaded.
docker compose up -d --wait web worker
