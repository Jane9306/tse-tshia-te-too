# 即時圖層截圖：python3 tests/ui/shot_live.py http://127.0.0.1:8090 /tmp/tse-ui/shots
import sys, asyncio, json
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
        ctx = await b.new_context(viewport={'width': 1280, 'height': 820})
        page = await ctx.new_page()
        page.on('pageerror', lambda e: errors.append(str(e)))
        page.on('console', lambda m: m.type == 'error' and errors.append('console: ' + m.text))
        await page.route('**/*', route)
        await page.add_init_script("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.036,zoom:13.6}));"
                                   "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr','bike']));")
        await page.goto(BASE + '/index.html')
        await page.click('.tab[data-tab="map"]')
        await page.wait_for_timeout(2500)
        await page.screenshot(path=str(OUT / 'live-map.png'))
        status = await page.inner_text('#live-status')
        # 點臺鐵列車
        px = await page.evaluate("""() => { const m = window.__map; for (const l of m.layers) { if (!l.source) continue;
            for (const f of l.source.features) if (f.get('live') === 'tra') return m.pixelOf(f); } return null; }""")
        if px:
            box = await page.eval_on_selector('#map', 'e => { const r = e.getBoundingClientRect(); return [r.left, r.top]; }')
            await page.mouse.click(box[0] + px[0], box[1] + px[1])
            await page.wait_for_timeout(1200)
            await page.screenshot(path=str(OUT / 'live-train.png'))
        await b.close()
        print(status)
        print('\n'.join(errors) or 'no errors')

asyncio.run(main())
