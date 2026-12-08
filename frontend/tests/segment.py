"""Check segment through the studio's public interface."""
import re
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page, 'invalid segment')
    expect(page.get_by_text(re.compile('Hata kodu: ERR-'))).to_be_visible()
    expect(page.get_by_role('button', name='Onayla ve gönder')).not_to_be_visible()
