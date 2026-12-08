"""Shared Playwright setup for independently executable studio cases."""
import os
import re
import shutil
from contextlib import contextmanager
from playwright.sync_api import expect, sync_playwright

CITY = "Ankara'daki kullanıcılara yeni sezon mesajı gönder."

@contextmanager
def studio():
    """Open a fresh browser context on the disposable mock studio."""
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=shutil.which("chromium"))
        try:
            page = browser.new_page()
            page.goto(os.environ['STUDIO_URL'])
            yield page
        finally:
            browser.close()

def generate(page, brief=CITY):
    """Submit a brief through the visible editor."""
    page.locator('#brief').fill(brief)
    page.get_by_role('button', name='Taslak oluştur').click()

def approve(page):
    """Approve the current draft and capture the real request for replay checks."""
    with page.expect_response(re.compile(r'/api/drafts/[^/]+/approve$')) as result:
        page.get_by_role('button', name='Onayla ve gönder').click()
    expect(page.locator('#campaign')).to_have_value(str(result.value.json()['campaign']))
    return result.value
