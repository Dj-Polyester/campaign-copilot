"""Check tracking through the studio's public interface."""
import subprocess
from playwright.sync_api import expect
from browser import approve, generate, studio

with studio() as page:
    generate(page)
    approve(page)
    expect(page.get_by_role('heading', name='Gönderimler', exact=True)).to_be_visible()
    subprocess.run(['docker','compose','start','worker'], check=True)
    expect(page.get_by_text('Tamamlandı', exact=True)).to_be_visible(timeout=90000)
    table = page.get_by_role('table', name='Mesaj gönderilen kullanıcılar')
    expect(table.locator('tbody tr')).to_have_count(2)
    expect(table.get_by_role('columnheader', name='Durum', exact=True)).to_have_count(0)
