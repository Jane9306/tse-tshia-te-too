# 畫面截圖檢查：python3 tests/ui/shot.py http://127.0.0.1:8090 /tmp/tse-ui/shots
import sys, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
STUB = Path(__file__).with_name('ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')

async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        errors = []
        for name, size in (('desktop', (1280, 820)), ('phone', (390, 844))):
            ctx = await b.new_context(viewport={'width': size[0], 'height': size[1]}, device_scale_factor=1)
            page = await ctx.new_page()
            page.on('pageerror', lambda e: errors.append(f'{name}: {e}'))
            page.on('console', lambda m: m.type == 'error' and errors.append(f'{name} console: {m.text}'))
            await page.route('**/*', route)
            await page.goto(BASE + '/index.html')
            await page.wait_for_timeout(600)
            await page.screenshot(path=str(OUT / f'{name}-search.png'))
            await page.fill('#pi1-input', '公館')
            await page.wait_for_timeout(700)
            await page.screenshot(path=str(OUT / f'{name}-suggest.png'))
            await page.click('.suggest-item >> nth=0')
            await page.wait_for_timeout(200)
            await page.click('.tab[data-tab="map"]')
            await page.wait_for_timeout(300)
            await page.click('text=找地圖中心附近')
            await page.wait_for_timeout(600)
            await page.screenshot(path=str(OUT / f'{name}-map.png'))
            await ctx.close()
        await b.close()
        print('\n'.join(errors) or 'no errors')

asyncio.run(main())
