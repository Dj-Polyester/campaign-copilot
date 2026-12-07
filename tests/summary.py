"""Run the selected Make suites and report their pass counts, outcomes and source locations."""
import os
import re
import subprocess
import sys
from pathlib import Path

# Each public target owns its setup; the browser target includes the Compose reset test.
groups = {
    "claude-briefs": ["Claude brief"],
    "db": ["Veritabanı"],
    "query": ["Segment sorguları", "Rastgele gönderimler", "Web akışı", "Kampanya sözleşmesi", "Claude istemcisi"],
    "compose": ["Compose"],
    "browser": ["Compose", "Tarayıcı"],
    "project": ["Proje dosyaları"],
    "handoff": ["Teslim"],
}
# Resolve the check block against the current file so edits above it cannot stale the line numbers.
sources = {
    "Claude brief": ("backend/tests/claude-briefs.php", "if (!$records", "if (!$entry->passed)"),
    "Veritabanı": ("database/tests/test-db.sql", "IF (SELECT count(*) FROM users)", "RAISE NOTICE 'PASS: mixed channel"),
    "Segment sorguları": ("backend/tests/segment-postgres.php", "foreach ($schemaInvalid", "throw new RuntimeException('Invalid segment compiled"),
    "Rastgele gönderimler": ("backend/tests/random-delivery.php", "for ($i = 1;", "compareResult($record, 'sent jobs'"),
    "Web akışı": ("backend/tests/web-flow.php", "check(str_contains($http_response_header", "check(array_column($visible"),
    "Kampanya sözleşmesi": ("backend/tests/case-contract.php", "validateCampaignResponse($proposal);", "verify($db->query('SELECT message"),
    "Claude istemcisi": ("backend/tests/claude-client.php", "expectClaude($_SERVER", "$passed++;"),
    "Compose": ("tests/compose.sh", 'if [[ "$("${db[@]}"', 'if [[ "$(docker compose ps'),
    "Tarayıcı": ("tests/studio.py", "check(expect(page.locator", "check(expect(table.get_by_role"),
    "Proje dosyaları": ("tests/project-files.sh", "check grep -qx", "check grep -Fq"),
    "Teslim": ("tests/handoff.sh", "for remote in", "((failed+=1))"),
}


def location(label):
    """Return the repository-relative file and inclusive line range of the suite's checks."""
    filename, first, last = sources[label]
    lines = Path(filename).read_text().splitlines()
    start = next(i for i, line in enumerate(lines, 1) if line.lstrip().startswith(first))
    end = max(i for i, line in enumerate(lines, 1) if line.lstrip().startswith(last))
    return f"{filename}:{start}-{end}"


all_groups = ["claude-briefs", "db", "query", "browser", "project", "handoff"]
selection = sys.argv[1]
suites = all_groups if selection == "test" else [selection.removeprefix("test-")]
passed = total = 0
for suite in suites:
    run = subprocess.run(
        [os.environ.get("MAKE", "make"), "--no-print-directory", "-s", "run-" + suite],
        stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, errors="replace",
    )
    results = {}
    for label in groups[suite]:
        match = re.search(r"^" + re.escape(label) + r": (\d+)/(\d+)$", run.stdout, re.MULTILINE)
        if match:
            results[label] = tuple(map(int, match.groups()))
    if suite == "db":
        sql = Path("database/tests/test-db.sql").read_text()
        results["Veritabanı"] = (run.stdout.count("NOTICE:  PASS:"), sql.count("RAISE NOTICE 'PASS:"))
    # A setup failure or a suite skipped after an earlier failure must never count as passed.
    for label in groups[suite]:
        good, checks = results.get(label, (0, 0))
        ok = checks > 0 and good == checks
        status = "PASS" if ok else "FAIL"
        print(f"{label}: {good}/{checks} {status} ({location(label)})", flush=True)
        total += 1
        passed += ok
    # Preserve errors during cleanup even if all test assertions themselves succeeded.
    if run.returncode and all(good == checks and checks for good, checks in results.values()) and len(results) == len(groups[suite]):
        # Infrastructure failures belong to the Make recipe that launched this suite.
        lines = Path("Makefile").read_text().splitlines()
        line = lines.index(f"run-{suite}:") + 1
        print(f"Test ortamı: 0/1 FAIL (Makefile:{line})", flush=True)
        total += 1

if selection == "test":
    print(f"Toplam: {passed}/{total} test geçti — {'PASS' if passed == total else 'FAIL'}")
sys.exit(int(passed != total))
