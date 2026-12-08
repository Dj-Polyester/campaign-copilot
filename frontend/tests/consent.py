"""Check consent through the studio's public interface."""
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page, 'Tüm kullanıcılara yeni sezon mesajı gönder.')
    rows = page.get_by_role('table', name='Gönderim yapılabilecek kullanıcılar').locator('tbody tr')
    expect(rows).to_have_count(8)
    ids = [int(value) for value in rows.locator('td:first-child').all_text_contents()]
    assert ids == [101,102,103,105,106,107,109,110]
