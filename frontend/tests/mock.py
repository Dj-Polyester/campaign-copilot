"""Check mock through the studio's public interface."""
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page)
    # Observe partial streamed words before the mock draft becomes editable.
    page.wait_for_function("document.querySelector('#subject')?.value.trim() === 'Yeni' && document.querySelector('#message')?.value === ''")
    expect(page.get_by_role('button', name='Onayla ve gönder')).to_be_enabled()
    expect(page.locator('#subject')).to_have_value('Yeni sezonu keşfet')
    expect(page.locator('.audience .big')).to_have_text('2')
