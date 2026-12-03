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
