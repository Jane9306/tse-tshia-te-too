# 畫面截圖：python3 tests/ui/shots.py http://127.0.0.1:8090 /tmp/tse-ui/shots [情境...]
import sys, os, asyncio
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
async def bustimetable(page):
    await busroute(page)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(400)
    await page.click('.tt summary')
    await page.wait_for_timeout(300)
    await page.evaluate("document.querySelector('.tt').scrollIntoView({block: 'start'})")
    await page.wait_for_timeout(500)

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
async def adminext(page):
    await admin(page)
    await page.evaluate("[...document.querySelectorAll('h2')].find(e => e.textContent.includes('外部資料')).scrollIntoView()")
    await page.wait_for_timeout(300)

@scene
async def flights(page):
    await page.evaluate("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.04,zoom:12}))")
    await page.reload()
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2000)
    await click_feature(page, 'flight')

@scene
async def airspace(page):
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(1500)
    await page.evaluate("App.emit('sheet', {kind: 'airspace'})")
    await page.wait_for_timeout(1500)

@scene
async def bikeicons(page):
    await page.evaluate("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.509,lat:25.0433,zoom:16.2}))")
    await page.reload()
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(2500)

@scene
async def lookup(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.wait_for_timeout(700)

@scene
async def lookupbus(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.fill('#lookup-input', '307')
    await page.wait_for_timeout(1200)

@scene
async def lookupopen(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.fill('#lookup-input', '307')
    await page.wait_for_timeout(1200)
    await page.click('#lookup-results .board-row')
    await page.wait_for_timeout(1500)

@scene
async def lookuptrain(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.fill('#lookup-input', '高鐵 0123')
    await page.wait_for_timeout(1500)
    await page.click('#lookup-results .board-row')
    await page.wait_for_timeout(1500)

@scene
async def lookupflight(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.fill('#lookup-input', 'BR226')
    await page.wait_for_timeout(1500)
    await page.click('#lookup-results .board-row')
    await page.wait_for_timeout(1800)

@scene
async def ship(page):
    await page.wait_for_timeout(800)
    await page.evaluate("App.emit('sheet', { kind: 'ship', mmsi: '416123456' })")
    await page.wait_for_timeout(1500)

@scene
async def shipunknown(page):
    await page.wait_for_timeout(800)
    await page.evaluate("App.emit('sheet', { kind: 'ship', mmsi: '416002629' })")
    await page.wait_for_timeout(1500)

@scene
async def walkonly(page):
    await page.wait_for_timeout(600)
    await page.click('.travel-btn >> nth=1')
    await do_search(page)

@scene
async def lookupcity(page):
    await page.wait_for_timeout(600)
    await page.click('.lookup-seg [data-mode="lookup"]')
    await page.fill('#lookup-input', '307')
    await page.wait_for_timeout(1200)

@scene
async def layers(page):
    await page.wait_for_timeout(800)
    await page.click('.map-tools button[aria-label="圖層與圖例"]')
    await page.wait_for_timeout(500)

@scene
async def share(page):
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(800)
    await page.click('.share-btn')
    await page.wait_for_timeout(500)

@scene
async def context(page):
    await page.wait_for_timeout(800)
    await page.click('#map', button='right', position={'x': 200 if page.viewport_size['width'] < 900 else 800, 'y': 520})
    await page.wait_for_timeout(800)

@scene
async def detailend(page):
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(800)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(400)
    await page.evaluate("var b = document.getElementById('panel-body'); b.scrollTop = b.scrollHeight")
    await page.wait_for_timeout(400)

@scene
async def metroleg(page):
    # 完整流程：選方案 → 點捷運段的路線圖 → 返回，應該回到原本的行程詳細、同樣的捲動位置
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(800)
    btn = page.locator('.route-btn', has_text='路線圖')
    if await btn.count():
        await btn.first.scroll_into_view_if_needed()
        before = await page.evaluate("document.getElementById('panel-body').scrollTop")
        await btn.first.click()
        await page.wait_for_timeout(1500)
        await page.click('.sheet-back')
        await page.wait_for_timeout(800)
        after = await page.evaluate("document.getElementById('panel-body').scrollTop")
        still = await page.evaluate("!!document.querySelector('#journey-results .detail')")
        print('  metroleg restore:', 'detail' if still else 'LIST?', 'scroll', before, '->', after)
    else:
        print('  metroleg: no metro route button')

@scene
async def latenight(page):
    # 瀏覽器時間設成凌晨 01:16（伺服器假資料的班次在 08:05）：要分開顯示「出發前等」「旅程」「從現在到抵達」
    await page.clock.set_fixed_time('2026-11-25T01:16:00+08:00')
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(800)

@scene
async def stress(page):
    # 切頁 30 次、開關路線頁 5 次之後，API 請求的頻率不應該變多（計時器、輪詢沒有累積）
    count = {'n': 0}
    page.on('request', lambda r: '/api/' in r.url and count.__setitem__('n', count['n'] + 1))
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(3000)
    count['n'] = 0
    await page.wait_for_timeout(12000)
    base = count['n']
    for i in range(10):
        for t in ['search', 'map', 'trips']:
            await page.click(f'.tab[data-tab="{t}"]')
            await page.wait_for_timeout(60)
    for i in range(5):
        await page.evaluate("App.emit('sheet', { kind: 'metro', operator: 'TRTC', line: 'BL' })")
        await page.wait_for_timeout(400)
        await page.click('.sheet-back')
        await page.wait_for_timeout(200)
    await page.click('.tab[data-tab="map"]')
    await page.wait_for_timeout(3000)
    count['n'] = 0
    await page.wait_for_timeout(12000)
    print(f'  stress: api requests per 12s before={base} after={count["n"]}')

async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        sizes = [('desktop', {'width': 1280, 'height': 820}), ('phone', {'width': 390, 'height': 844})]
        if os.environ.get('SIZES'):  # 例如 SIZES=390x844,1366x768
            sizes = [(x, {'width': int(x.split('x')[0]), 'height': int(x.split('x')[1])}) for x in os.environ['SIZES'].split(',')]
        for device, vp in sizes:
            for name, fn in SCENES.items():
                if ONLY and name not in ONLY:
                    continue
                errors = []
                ctx = await b.new_context(viewport=vp, device_scale_factor=2 if vp['width'] < 900 else 1)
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
