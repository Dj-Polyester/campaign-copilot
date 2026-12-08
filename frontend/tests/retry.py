"""Check retry through the studio's public interface."""
import subprocess
from playwright.sync_api import expect
from browser import approve, generate, studio

with studio() as page:
    generate(page)
    result = approve(page)
    # Repeat the exact browser request, then inspect the visible delivery rows.
    replay = page.request.post(result.url, data=result.request.post_data_json)
    assert replay.json()['campaign'] == result.json()['campaign']
    subprocess.run(['docker','compose','start','worker'], check=True)
    expect(page.get_by_text('Tamamlandı', exact=True)).to_be_visible(timeout=90000)
    rows = page.get_by_role('table', name='Mesaj gönderilen kullanıcılar').locator('tbody tr')
    expect(rows).to_have_count(2)
