# Report every applicable requirement using a repository-relative file and line.
TEST_TARGETS := test test-db test-query test-browser test-claude-briefs
.PHONY: $(TEST_TARGETS)
export CASES SEED
$(TEST_TARGETS):
	@python3 tests/run.py $@

# Rebuild provisional schema verdicts before reviewing the audience of passing proposals.
CLAUDE_INPUT ?= backend/tests/output/claude-results.json
.PHONY: validate-claude-results
validate-claude-results:
	@docker build -q -t insider-one-backend-dev backend >/dev/null
	@docker run --rm -i --network none --user "$$(id -u):$$(id -g)" \
	    -v "$(CURDIR)/backend/tests:/app/tests:ro" -v "$(CURDIR)/backend/tests/output:/app/tests/output" \
	    insider-one-backend-dev php /app/tests/validate-claude-results.php < "$(CLAUDE_INPUT)"
