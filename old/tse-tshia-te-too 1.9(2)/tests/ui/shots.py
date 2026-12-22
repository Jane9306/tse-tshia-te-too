# 畫面截圖：python3 tests/ui/shots.py http://127.0.0.1:8090 /tmp/tse-ui/shots [情境...]
import sys, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
ONLY = set(sys.argv[3:])
STUB = Path(__file__).with_name('ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
INIT = ("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.036,zoom:13.6}));"
        "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr','bike','flight']));")

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')

async def click_feature(page, layer):
    px = await page.evaluate("""(layer) => { const m = window.__map; for (const l of m.layers) { if (!l.source || !l.visible) continue;
        for (const f of l.source.features) if (f.get('live') === layer) return m.pixelOf(f); } return null; }""", layer)
    if px:
        box = await page.eval_on_selector('#map', 'e => { const r = e.getBoundingClientRect(); return [r.left, r.top]; }')
        await page.mouse.click(box[0] + px[0], box[1] + px[1])
        await page.wait_for_timeout(1200)
    return px

SCENES = {}
def scene(fn):
    SCENES[fn.__name__] = fn
    return fn

@scene
async def search(page):
    await page.wait_for_timeout(800)

@scene
async def maptab(page):
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2200)

@scene
async def mapfull(page):
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(1500)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(600)

@scene
async def train(page):
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2200)
    await click_feature(page, 'tra')

@scene
async def bus(page):
    await page.evaluate("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.49,lat:25.04,zoom:15.5}))")
    await page.reload()
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2200)
    await click_feature(page, 'bus')

@scene
async def busroute(page):
    await bus(page)
    await page.click('text=看整條路線動態')
    await page.wait_for_timeout(1500)

@scene
async def busroutefull(page):
    await busroute(page)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(600)

@scene
async def metroline(page):
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2200)
    await click_feature(page, 'metro')
    await page.click('text=看整條路線')
    await page.wait_for_timeout(1500)

@scene
async def timetable(page):
    await train(page)
    await page.click('text=看完整時刻表')
    await page.wait_for_timeout(1500)

@scene
async def board(page):
    await page.wait_for_timeout(800)
    await page.evaluate("App.emit('board', {id: 'metro:TRTC:BL11'})")
    await page.wait_for_timeout(1500)

@scene
async def bikeboard(page):
    await page.wait_for_timeout(800)
    await page.evaluate("App.emit('board', {id: 'bike:TPE500101001'})")
    await page.wait_for_timeout(1500)

async def do_search(page):
    await page.wait_for_timeout(800)
    await page.evaluate("""() => {
        App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
        App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170});
        App.search.submit();
    }""")
    await page.wait_for_timeout(2000)

@scene
async def journeys(page):
    await do_search(page)

@scene
async def journeyfull(page):
    await do_search(page)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(500)

@scene
async def detail(page):
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(800)
    await page.click('text=就搭這個')
    await page.wait_for_timeout(800)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(500)

@scene
async def popular(page):
    await do_search(page)

@scene
async def admin(page):
    await page.goto(BASE + '/admin.html')
    await page.wait_for_timeout(600)
    await page.fill('#password', 'test-only-pw')
    await page.click('#login button')
    await page.wait_for_timeout(1200)

@scene
async def flights(page):
    await page.evaluate("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.04,zoom:12}))")
    await page.reload()
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2000)
    await click_feature(page, 'flight')

async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        for device, vp in [('desktop', {'width': 1280, 'height': 820}), ('phone', {'width': 390, 'height': 844})]:
            for name, fn in SCENES.items():
                if ONLY and name not in ONLY:
                    continue
                errors = []
                ctx = await b.new_context(viewport=vp, device_scale_factor=2 if device == 'phone' else 1)
                page = await ctx.new_page()
                page.on('pageerror', lambda e: errors.append(str(e)))
                page.on('console', lambda m: m.type == 'error' and errors.append('console: ' + m.text))
                await page.route('**/*', route)
                await page.add_init_script(INIT)
                await page.goto(BASE + '/index.html')
                try:
                    await fn(page)
                except Exception as e:
                    errors.append('scene: ' + str(e).splitlines()[0])
                await page.screenshot(path=str(OUT / f'{device}-{name}.png'))
                print(f'{device}-{name}:', '; '.join(errors) or 'ok')
                await ctx.close()
        await b.close()

asyncio.run(main())
