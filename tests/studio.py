"""Exercise the Vue studio, recipient preview, approval and live delivery in an isolated stack."""
import atexit
import re
import shutil
import subprocess
import sys

from playwright.sync_api import expect, sync_playwright

# Count browser assertions reached and include a failing assertion in the denominator.
passed = total = 0

def check(assertion, *args, **kwargs):
    """Run one browser assertion and record whether it completed successfully."""
    global passed, total
    total += 1
    assertion(*args, **kwargs)
    passed += 1

@atexit.register
def report():
    """Print the browser assertion counts before the process exits."""
    print(f"Tarayıcı: {passed}/{total}")

with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=shutil.which("chromium"))
    page = browser.new_page()
    page.goto(sys.argv[1])
    check(expect(page.locator("#brief")).to_have_value, re.compile(r"Son 30 günde.*İstanbul.*%30"))
    page.get_by_role("button", name="Taslak oluştur").click()
    # Observe intermediate content before the final ready event enables approval.
    check(page.wait_for_function, """() => {
        const sms = document.querySelector('#sms');
        return sms?.value.length > 0 && sms.disabled;
    }""")
    approve = page.get_by_role("button", name="Onayla ve gönder")
    check(expect(approve).to_be_enabled, timeout=15000)
    check(expect(page.locator(".audience .big")).to_have_text, re.compile(r"[1-9]"))
    check(expect(page.locator("#sms")).to_have_value, re.compile("%30"))
    check(expect(page.locator("#email")).to_have_value, re.compile("%30"))
    check(expect(page.locator("#subject")).to_have_value, re.compile("%30"))

    # Edit the generated text and inspect its personalized preview before approval.
    page.locator("#sms").fill("Merhaba {{first_name}}!")
    page.get_by_text("Kişiselleştirilmiş önizleme").click()
    check(expect(page.get_by_text("Merhaba Deniz!", exact=True)).to_be_visible)
    approve.click()
    check(expect(page.get_by_text(re.compile("^Kampanya onaylandı"))).to_be_visible)
    page.get_by_role("button", name="Gönderimler", exact=True).click()

    # Resume the real worker only after the dashboard has displayed the queued jobs.
    check(expect(page.locator(".metrics div").filter(has_text="Bekleyen").locator("b")).to_have_text, re.compile(r"[1-9]"))
    subprocess.run(["docker", "compose", "start", "worker"], check=True)
    # Wait for SSE completion on this same page.
    check(expect(page.get_by_text("Tamamlandı", exact=True)).to_be_visible, timeout=90000)
    table = page.get_by_role("table", name="Mesaj gönderilen kullanıcılar")
    check(expect(table.locator("tbody tr").first).to_be_visible)
    check(expect(table.get_by_role("columnheader", name="Durum", exact=True)).to_have_count, 0)
    browser.close()
