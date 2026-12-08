"""Check queue through the studio's public interface."""
import subprocess
from playwright.sync_api import expect
from browser import approve, generate, studio

with studio() as page:
    generate(page)
    approve(page)
    pending = page.locator('.metrics div').filter(has_text='Bekleyen').locator('b')
    expect(pending).to_have_text('2')
    subprocess.run(['docker','compose','start','worker'], check=True)
    expect(page.get_by_text('Tamamlandı', exact=True)).to_be_visible(timeout=90000)
