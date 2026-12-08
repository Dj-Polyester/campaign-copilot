"""Check structured through the studio's public interface."""
import re
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page, 'repair copy')
    expect(page.get_by_role('button', name='Onayla ve gönder')).to_be_enabled()
    expect(page.locator('#subject')).to_have_value('Yeni sezonu keşfet')
    expect(page.locator('#message')).to_have_value(re.compile('Merhaba'))
    generate(page, 'invalid copy')
    expect(page.get_by_text(re.compile('Hata kodu: ERR-'))).to_be_visible()
    expect(page.get_by_role('button', name='Onayla ve gönder')).not_to_be_visible()
