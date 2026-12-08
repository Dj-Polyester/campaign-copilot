"""Check personalization through the studio's public interface."""
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page)
    expect(page.get_by_role('button', name='Onayla ve gönder')).to_be_enabled()
    page.locator('#message').fill('Merhaba {{first_name}} {{last_name}}!')
    page.get_by_text('Kişiselleştirilmiş önizleme').click()
    expect(page.get_by_text('Merhaba Deniz Kaya!', exact=True)).to_be_visible()
