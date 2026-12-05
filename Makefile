.PHONY: test test-db

test: test-db

test-db:
	docker compose up -d --wait postgres
	@set -eu; \
	db=insider_one_test_$$$$; \
	docker compose exec -T postgres createdb -U insider "$$db"; \
	trap 'docker compose exec -T postgres dropdb -U insider --if-exists "$$db"' EXIT; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/init/01-schema.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/init/02-seed.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 -f - < database/tests/test-db.sql

.PHONY: test-query
test: test-query

export CASES SEED

test-query:
	docker compose up -d --wait postgres
	@docker image inspect insider-one-backend-dev >/dev/null 2>&1 || docker build -t insider-one-backend-dev backend
	@set -eu; \
	db=query_combinations_$$$$; \
	docker compose exec -T postgres createdb -U insider "$$db"; \
	trap 'docker compose exec -T postgres dropdb -U insider --if-exists "$$db"' EXIT; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < database/init/01-schema.sql; \
	docker compose exec -T postgres psql -X -U insider -d "$$db" -v ON_ERROR_STOP=1 < backend/tests/query-seed.sql; \
	mkdir -p backend/tests/output; \
	docker run --rm --user "$$(id -u):$$(id -g)" --network "container:$$(docker compose ps -q postgres)" \
	    -e "PG_DSN=pgsql:host=127.0.0.1;dbname=$$db" -e PGUSER=insider -e PGPASSWORD=insider_dev \
	    -e CASES -e SEED -v "$(CURDIR)/backend:/app:ro" \
	    -v "$(CURDIR)/backend/tests/output:/app/tests/output" insider-one-backend-dev \
	    sh -ec 'if [ -f /app/tests/query-combinations.php ]; then php /app/tests/query-combinations.php; fi; php /app/tests/random-query.php'
