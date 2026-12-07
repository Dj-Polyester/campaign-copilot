# Public test commands print one ratio per suite and preserve failures in the exit status.
TEST_TARGETS := test test-db test-query test-compose test-browser test-project test-handoff test-claude-briefs
.PHONY: $(TEST_TARGETS) $(patsubst test-%,run-%,$(filter test-%,$(TEST_TARGETS)))
$(TEST_TARGETS):
	@MAKE="$(MAKE)" python3 tests/summary.py $@

run-db:
	docker compose up -d --wait postgres
	@set -eu; \
	db=insider_one_test_$$$$; \
	docker compose exec -T postgres createdb -U insider "$$db"; \
	trap 'docker compose exec -T postgres dropdb -U insider --if-exists "$$db"' EXIT; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/init/01-schema.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/init/02-seed.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/tests/test-db.sql


export CASES SEED

run-query:
	docker compose up -d --wait postgres
	@docker build -t insider-one-backend-dev backend
	@set -eu; \
	db=query_combinations_$$$$; \
	docker compose exec -T postgres createdb -U insider "$$db"; \
	trap 'docker compose exec -T postgres dropdb -U insider --if-exists "$$db"' EXIT; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < database/init/01-schema.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < backend/tests/query-seed.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < database/init/03-delivery.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < database/init/04-drafts.sql; \
	mkdir -p backend/tests/output; \
	docker run --rm --user "$$(id -u):$$(id -g)" --network "container:$$(docker compose ps -q postgres)" \
	    -e "PG_DSN=pgsql:host=127.0.0.1;dbname=$$db" -e PGUSER=insider -e PGPASSWORD=insider_dev \
	    -e CASES -e SEED -v "$(CURDIR)/backend/tests:/app/tests:ro" \
	    -v "$(CURDIR)/frontend:/web:ro" -v "$(CURDIR)/backend/tests/output:/app/tests/output" insider-one-backend-dev \
	    sh -ec 'php /app/tests/random-delivery.php; php /app/tests/web-flow.php; php /app/tests/case-contract.php; php /app/tests/claude-client.php'

# Verify fresh Compose initialization, reseeding and deliverables independently of local data.
run-compose:
	bash tests/compose.sh
run-browser:
	bash tests/compose.sh --browser
run-handoff:
	bash tests/handoff.sh

# Check the documentation inventory and public environment template without credentials.
run-project:
	bash tests/project-files.sh

# Summarize the saved report without starting a database or forwarding credentials.
run-claude-briefs:
	@docker build -q -t insider-one-backend-dev backend >/dev/null
	@docker run --rm --network none -v "$(CURDIR)/backend/tests:/app/tests:ro" insider-one-backend-dev php /app/tests/claude-briefs.php

# Record paid samples only on request, using an isolated copy of the deterministic fixture.
.PHONY: record-claude-briefs
record-claude-briefs:
	@docker compose build web
	@docker compose up -d --wait postgres
	@set -eu; db=claude_briefs_$$$$; \
	docker compose exec -T postgres createdb -U insider "$$db"; \
	trap 'docker compose exec -T postgres dropdb -U insider --if-exists "$$db"' EXIT; \
	for script in database/init/01-schema.sql backend/tests/query-seed.sql database/init/03-delivery.sql database/init/04-drafts.sql; do \
	    docker compose exec -T postgres psql -Xq -v ON_ERROR_STOP=1 -U insider -d "$$db" < "$$script"; \
	done; \
	docker compose run --rm --no-deps -T --user "$$(id -u):$$(id -g)" \
	    -e "PG_DSN=pgsql:host=postgres;dbname=$$db" \
	    -v "$(CURDIR)/backend/tests:/app/tests:ro" -v "$(CURDIR)/backend/tests/output:/app/tests/output" \
	    --entrypoint sh web -ec 'php -S 127.0.0.1:8080 -t /web /app/web.php >/tmp/briefs-api.log 2>&1 & \
	        pid=$$!; trap "kill $$pid" EXIT; \
	        for i in 1 2 3 4 5; do wget -qO /dev/null http://127.0.0.1:8080/api/health && break; sleep 1; done; \
	        php /app/tests/record-claude-briefs.php http://127.0.0.1:8080'
