"""Run one isolated test file per applicable requirement and print its source location."""
import os
import re
import subprocess
import sys
import uuid
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
os.chdir(ROOT)
CASES = {
    "segment": "Segment doğrulama",
    "consent": "Kanal izni",
    "limits": "Karakter sınırları",
    "personalization": "Kişiselleştirme",
    "queue": "Asenkron kuyruk ve kanal hızı",
    "retry": "Tekil teslimat ve yeniden deneme",
    "tracking": "Canlı takip, metrics ve health",
    "structured": "Yapılandırılmış AI çıktısı",
    "mock": "Anahtarsız mock LLM",
}
TARGETS = {
    "test": ("backend", "frontend", "database"),
    "test-query": ("backend",),
    "test-browser": ("frontend",),
    "test-db": ("database",),
    "test-claude-briefs": (),
}
env = dict(os.environ, COMPOSE_PROJECT_NAME="studio-test-" + uuid.uuid4().hex[:12],
           COMPOSE_FILE=f"{ROOT}/compose.yaml:{ROOT}/tests/compose.yaml",
           DB_PORT="0", APP_PORT="0", ANTHROPIC_API_KEY="", PYTHONDONTWRITEBYTECODE="1")

def run(*args, stdin=None, timeout=300):
    """Capture routine output and keep diagnostics when a command fails."""
    result = subprocess.run(args, input=stdin, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                            text=True, env=env, timeout=timeout)
    if result.returncode:
        raise RuntimeError(result.stdout.strip() or f"Exit status {result.returncode}")
    return result.stdout.strip()

def failure_reason(error):
    """Extract one diagnostic line without printing the whole subprocess traceback."""
    if isinstance(error, subprocess.TimeoutExpired):
        return f"Test {error.timeout} saniyede tamamlanmadı."
    lines = [line.strip() for line in str(error).splitlines() if line.strip()]
    for line in reversed(lines):
        if re.search(r"(?:Fatal error:|^Uncaught |^[\w.]+(?:Error|Exception):)", line):
            return line
    return lines[-1] if lines else type(error).__name__

def compose(*args, **kwargs):
    """Address only the disposable Compose project for this run."""
    return run("docker", "compose", *args, **kwargs)

def reset():
    """Restore deterministic fixture rows between independently reported cases."""
    compose("stop", "worker")
    sql = """TRUNCATE users, products, campaigns, user_events, campaign_drafts,
             delivery.jobs, delivery.mock_inbox RESTART IDENTITY CASCADE;
             UPDATE delivery.channel_clock SET last_attempt='-infinity';"""
    compose("exec", "-T", "postgres", "psql", "-Xq", "-v", "ON_ERROR_STOP=1",
            "-U", "insider", "-d", "insider_one", stdin=sql + Path("backend/tests/query-seed.sql").read_text())

def location(path):
    """Find the first executable check or test block in the current source."""
    markers = ("verify(", "expect(", "expectClaude(", "assert ", "checkPostgresSegments($db", "if (!$records", "for ($i = 1;")
    for number, line in enumerate(path.read_text().splitlines(), 1):
        if line.lstrip().startswith(markers):
            return number
    raise ValueError(f"No test assertion found in {path}")

def execute(path):
    """Run a PHP or browser test with its normal runtime and isolated fixture."""
    if path.suffix == ".py":
        run(sys.executable, str(path), timeout=140)
        return
    folder = "/app/db-tests" if path.parts[0] == "database" else "/app/tests"
    return compose("exec", "-T", "-u", f"{os.getuid()}:{os.getgid()}",
            "-e", "CASES=" + env.get("CASES", ""), "-e", "SEED=" + env.get("SEED", ""),
            "web", "php", "-d", "include_path=/app/tests", f"{folder}/{path.name}",
            timeout=None if path.stem == "random-delivery" else 90)

def main(target):
    """Continue past individual failures and return a nonzero aggregate status."""
    tests = []
    for layer in TARGETS[target]:
        for key, name in CASES.items():
            if (layer, key) == ("database", "mock"):
                continue  # The database cannot observe model identity or API credentials.
            ext = "py" if layer == "frontend" else "php"
            tests.append((name, Path(f"{layer}/tests/{key}.{ext}")))
    if target in ("test", "test-query"):
        tests.insert(0, ("Rastgele segment ve sonuç tablosu", Path("backend/tests/random-delivery.php")))
    if target in ("test", "test-claude-briefs"):
        tests.append(("Kayıtlı Claude sonuçları", Path("backend/tests/claude-briefs.php")))
    passed = 0
    setup_error = None
    uses_stack = target != "test-claude-briefs"
    (ROOT / "backend/tests/output").mkdir(exist_ok=True)
    try:
        try:
            if uses_stack:
                compose("up", "--build", "-d", "--wait", "web")
                compose("create", "worker")
                env["STUDIO_URL"] = "http://" + compose("port", "web", "8080")
            else:
                # This historical report requires neither a database nor network access.
                run("docker", "build", "-q", "-t", "insider-one-backend-dev", "backend")
        except (RuntimeError, OSError, subprocess.TimeoutExpired) as error:
            setup_error = error
        for name, path in tests:
            try:
                if setup_error:
                    raise setup_error
                if not uses_stack:
                    detail = run("docker", "run", "--rm", "--network", "none", "-u", f"{os.getuid()}:{os.getgid()}",
                        "-v", f"{ROOT}/backend/tests:/app/tests:ro", "insider-one-backend-dev",
                        "php", "/app/tests/claude-briefs.php")
                else:
                    if path.stem != "claude-briefs":
                        reset()
                    detail = execute(path)
                status = f"PASS — {detail}" if path.stem == "claude-briefs" else "PASS"
                passed += 1
            except (RuntimeError, OSError, subprocess.TimeoutExpired) as error:
                status = f"FAIL — {failure_reason(error)}"
                if env.get("TEST_VERBOSE"):
                    print(error, file=sys.stderr)
            print(f"{name} ({path}:{location(path)}) {status}", flush=True)
    finally:
        if uses_stack:
            compose("down", "-v", "--remove-orphans")
    print(f"Toplam: {passed}/{len(tests)} test geçti — {'PASS' if passed == len(tests) else 'FAIL'}")
    return int(passed != len(tests))

if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
