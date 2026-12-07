#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

# Use disposable ports, a unique project and its own volume for real startup and reset tests.
export COMPOSE_PROJECT_NAME="insider-case-$(date +%s)-$$" DB_PORT=0 APP_PORT=0
# Override even a developer's configured key, so the suite cannot spend API credits.
export ANTHROPIC_API_KEY=''
if [[ "${1:-}" == --browser ]]; then
    export COMPOSE_FILE="$PWD/compose.yaml:$PWD/tests/compose.mock.yaml"
fi
trap 'docker compose down -v --remove-orphans' EXIT
docker compose up --build -d --wait
db=(docker compose exec -T postgres psql -XAt -v ON_ERROR_STOP=1 -U insider -d insider_one)
"${db[@]}" -c "INSERT INTO campaigns(brief) VALUES ('reset marker')"
scripts/reset-db.sh --force
# Count independent post-reset checks before starting the browser test.
passed=0
if [[ "$("${db[@]}" -c 'SELECT count(*) FROM campaigns')" == 100 ]]; then ((passed+=1)); fi
if [[ "$("${db[@]}" -c 'SELECT count(*) FROM users')" == 5000 ]]; then ((passed+=1)); fi
if [[ "$("${db[@]}" -c "SELECT count(*) FROM campaigns WHERE brief='reset marker'")" == 0 ]]; then ((passed+=1)); fi
if [[ "$(docker compose ps --status running --services | sort | xargs)" == "postgres web worker" ]]; then ((passed+=1)); fi
printf "Compose: %d/4\n" "$passed"
((passed == 4))

# The optional browser suite runs against the same isolated stack and the real queue worker.
if [[ "${1:-}" == --browser ]]; then
    # Hold delivery until the browser observes the pending snapshot.
    docker compose stop worker
    python3 tests/studio.py "http://$(docker compose port web 8080)"
fi
