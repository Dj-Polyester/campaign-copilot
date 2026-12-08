"""Check limits through the studio's public interface."""
from playwright.sync_api import expect
from browser import generate, studio

with studio() as page:
    generate(page)
    expect(page.get_by_role('button', name='Onayla ve gönder')).to_be_enabled()
    for selector, limit in [('#subject',80), ('#message',160)]:
        expected = '😀' * (limit-1) + 'ş'
        editor = page.locator(selector)
        editor.fill(expected + 'a')
        editor.press('Home')
        editor.press('b')
        expect(editor).to_have_value(expected)
