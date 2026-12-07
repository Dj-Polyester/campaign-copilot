#!/usr/bin/env bash
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."

# Count each check while allowing independent file checks to finish.
passed=0
total=0
check() {
    ((total+=1))
    if "$@"; then ((passed+=1)); fi
}

# Check the shipped configuration template and the documented setup/test entry points.
check grep -qx 'ANTHROPIC_API_KEY=' .env.example
check grep -qx 'docker compose up' README.md
check grep -qx 'make test' README.md
check grep -q '^| Gereksinim .*Test' DECISIONS.md

# Check inventory links for existing tracked and new source files; ignore local test outputs.
while IFS= read -r -d '' file; do
    [[ -f "$file" && "$file" != README.md ]] || continue
    check grep -Fq "]($file)" README.md
done < <(git ls-files -co --exclude-standard -z)
printf "Proje dosyaları: %d/%d\n" "$passed" "$total"
((passed == total))
