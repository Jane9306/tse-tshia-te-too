# 畫面截圖：python3 tests/ui/shots.py http://127.0.0.1:8090 /tmp/tse-ui/shots [情境...]
import sys, os, asyncio
CLOCK = os.environ.get('UI_CLOCK')
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
ONLY = set(sys.argv[3:])
STUB = Path(__file__).with_name('ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
INIT = ("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.036,zoom:13.6}));"
        "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr','bike','flight']));"
        # 計時器追蹤（效能測試用）：記下還在跑的 setInterval、還沒觸發的 setTimeout
        "(function(){var iv=new Set(),to=new Set(),si=setInterval,ci=clearInterval,st=setTimeout,ct=clearTimeout;"
        "window.setInterval=function(f,t){var id=si.apply(window,arguments);iv.add(id);return id};"
        "window.clearInterval=function(id){iv.delete(id);return ci(id)};"
        "window.setTimeout=function(f,t){var a=[].slice.call(arguments,2);var id=st(function(){to.delete(id);typeof f==='function'?f.apply(window,a):0},t);to.add(id);return id};"
        "window.clearTimeout=function(id){to.delete(id);return ct(id)};"
        "window.__timers=function(){return{intervals:iv.size,timeouts:to.size}}})();")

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
    await page.click('text=我選這條・匿名回饋')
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
async def metrosheet(page):
    # 直接打開板南線路線頁（深夜地圖上沒有車可以點）
    await page.wait_for_timeout(800)
    await page.evaluate("App.emit('sheet', { kind: 'metro', operator: 'TRTC', line: 'BL' })")
    await page.wait_for_timeout(1800)

@scene
async def recent(page):
    # 有最近搜尋紀錄的首頁（第二節 A：標題換行、清除按鈕位置）
    await page.evaluate("""localStorage.setItem('ttm.recent', JSON.stringify([
      {from:{id:'s1',name:'公館',kind:'metro',lat:25.0145,lon:121.5343},to:{id:'s2',name:'臺北車站',kind:'tra',lat:25.0478,lon:121.517},at:'2026-11-25T07:00:00+08:00'},
      {from:{id:'s3',name:'臺北車站',kind:'tra',lat:25.0478,lon:121.517},to:{id:'s4',name:'板橋',kind:'tra',lat:25.0143,lon:121.4635},at:'2026-11-25T06:00:00+08:00'}]))""")
    await page.reload()
    await page.wait_for_timeout(1200)

@scene
async def latenight(page):
    # 瀏覽器時間設成凌晨 01:16（伺服器假資料的班次在 08:05）：要分開顯示「出發前等」「旅程」「從現在到抵達」
    await page.clock.set_fixed_time(CLOCK or '2026-11-25T01:16:00+08:00')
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

@scene
async def backkey(page):
    # 手機返回鍵：路線圖 → 行程詳細 → 所有方案，一層一層退；最底層不攔
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(600)
    btn = page.locator('.route-btn', has_text='路線圖')
    await btn.first.scroll_into_view_if_needed()
    await btn.first.click()
    await page.wait_for_timeout(1200)
    st = lambda: page.evaluate("[!document.getElementById('view-sheet').hidden, !!document.querySelector('#journey-results .detail'), App.nav.depth()]")
    a = await st()
    await page.go_back(); await page.wait_for_timeout(500); b = await st()
    await page.go_back(); await page.wait_for_timeout(500); c = await st()
    print('  backkey [sheet open, detail shown, depth]:', a, '->', b, '->', c, 'url', page.url.split('/')[-1])

@scene
async def collapse(page):
    await page.wait_for_timeout(600)
    if await page.locator('#panel-collapse').is_visible():
        await page.click('#panel-collapse')
        await page.wait_for_timeout(500)

@scene
async def present(page):
    await page.wait_for_timeout(600)
    await page.click('.map-tools button[aria-label^="展示模式"]')
    await page.wait_for_timeout(500)

@scene
async def sortarrive(page):
    await do_search(page)
    await page.select_option('.sort-select', 'fare')
    await page.wait_for_timeout(400)

@scene
async def fullflow(page):
    # 規格 QA-02 的完整流程：公館 → 臺北車站 → 比較方案 → 點捷運段 → 看路線與倒數 → 返回原方案
    await do_search(page)
    first = await page.evaluate("document.querySelector('.journey-card').dataset.id")
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(600)
    await page.locator('.tl-line.is-tappable').nth(1).click()  # 點捷運段：地圖移過去
    await page.wait_for_timeout(500)
    btn = page.locator('.route-btn', has_text='路線圖')
    await btn.first.click()
    await page.wait_for_timeout(1200)
    ride = await page.evaluate("document.querySelectorAll('.stations li.is-ride').length")
    note = await page.evaluate("(document.querySelector('.ride-note')||{}).textContent || ''")
    await page.click('.sheet-back')
    await page.wait_for_timeout(600)
    back = await page.evaluate("!!document.querySelector('#journey-results .detail')")
    await page.click('.back-btn')
    await page.wait_for_timeout(500)
    focus = await page.evaluate("document.activeElement && document.activeElement.dataset.id")
    print('  fullflow: ride stations', ride, '|', note[:40], '| back to detail', back, '| focus back on card', focus == first)

@scene
async def suggest(page):
    # 搜尋建議：打「北車」（別名）出現台北車站
    await page.wait_for_timeout(600)
    await page.click('.search-card input >> nth=0')
    await page.keyboard.type('北車')
    await page.wait_for_timeout(1200)

@scene
async def stopsend(page):
    # 站序末筆：公車整條路線捲到最下面，最後一站不能被底部分頁蓋住
    await busroute(page)
    await page.evaluate("App.sheet.snap('full')")
    await page.wait_for_timeout(400)
    await page.evaluate("var b = document.getElementById('panel-body'); b.scrollTop = b.scrollHeight")
    await page.wait_for_timeout(400)
    hidden = await page.evaluate("""(() => { const items = [...document.querySelectorAll('#view-sheet li')]; const last = items[items.length - 1];
      const bar = document.querySelector('.tabbar').getBoundingClientRect(); if (!last) return 'no-list';
      const r = last.getBoundingClientRect(); return r.bottom <= bar.top + 1 || bar.left > r.right || getComputedStyle(document.querySelector('.tabbar')).position === 'static' ? 'visible' : 'covered'; })()""")
    print('  stopsend last stop:', hidden)

@scene
async def legfocus(page):
    # 行程詳細 → 點捷運段：面板放低、地圖強調這一段
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(600)
    await page.locator('.tl-line.is-tappable').nth(1).click()
    await page.wait_for_timeout(700)

@scene
async def rideview(page):
    # 行程詳細 → 捷運路線圖（標出這次搭乘區間）
    await do_search(page)
    await page.click('.journey-card >> nth=0')
    await page.wait_for_timeout(600)
    await page.locator('.route-btn', has_text='路線圖').first.click()
    await page.wait_for_timeout(1500)

@scene
async def busride(page):
    # 第二個方案（公車）→ 路線動態
    await do_search(page)
    await page.click('.journey-card >> nth=1')
    await page.wait_for_timeout(600)
    await page.locator('.route-btn', has_text='路線動態').first.click()
    await page.wait_for_timeout(1800)

@scene
async def arriveseg(page):
    # 時間分段按鈕：選「指定抵達」
    await page.wait_for_timeout(600)
    await page.locator('.time-row .seg button', has_text='指定抵達').click()
    await page.wait_for_timeout(400)

@scene
async def perf(page):
    # P0-11：同一份測試資料重複 10 次「查詢 → 方案 → 路線圖 → 返回 → 所有方案 → 圖層開關」，
    # 比較第 1、5、10 次的 API 請求數、計時器、DOM 節點、事件監聽、JS heap（強制回收後）、圖層數
    cdp = await page.context.new_cdp_session(page)
    await cdp.send('Performance.enable')
    reqs = {'n': 0}
    page.on('request', lambda r: '/api/' in r.url and reqs.__setitem__('n', reqs['n'] + 1))
    rows = []
    for i in range(1, 11):
        reqs['n'] = 0
        t0 = await page.evaluate('performance.now()')
        await do_search(page)
        await page.click('.journey-card >> nth=0')
        await page.wait_for_timeout(400)
        await page.locator('.route-btn', has_text='路線圖').first.click()
        await page.wait_for_timeout(900)
        await page.click('.sheet-back')
        await page.wait_for_timeout(300)
        await page.click('.back-btn')
        await page.wait_for_timeout(300)
        await page.click('.tab[data-tab="map"]')
        await page.wait_for_timeout(300)
        await page.click('.live-chip[data-layer="bus"]')
        await page.wait_for_timeout(200)
        await page.click('.live-chip[data-layer="bus"]')
        await page.wait_for_timeout(300)
        await page.click('.tab[data-tab="search"]')
        await page.wait_for_timeout(300)
        t1 = await page.evaluate('performance.now()')
        if i in (1, 5, 10):
            await cdp.send('HeapProfiler.collectGarbage')
            await page.wait_for_timeout(300)
            m = {x['name']: x['value'] for x in (await cdp.send('Performance.getMetrics'))['metrics']}
            tm = await page.evaluate('window.__timers()')
            layers = await page.evaluate('window.__map.layers.length')
            dom = await page.evaluate("document.getElementsByTagName('*').length")
            lc = await page.evaluate('JSON.stringify(App.listenerCounts())')
            hist = await page.evaluate('history.length')
            print(f'  perf {i}: App 事件接收者 {lc}；history.length {hist}；nav 深度', await page.evaluate('App.nav.depth()'))
            rows.append((i, reqs['n'], tm['intervals'], tm['timeouts'], dom, int(m.get('Nodes', 0)), int(m.get('JSEventListeners', 0)), round(m.get('JSHeapUsedSize', 0) / 1048576, 2), layers, round(t1 - t0)))
    print('  perf 次數 | API請求 | setInterval | 待觸發setTimeout | DOM元素 | Nodes(含脫離) | 事件監聽 | heap MB | 圖層 | 這輪毫秒')
    for r in rows:
        print('  perf', ' | '.join(str(x) for x in r))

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
                # 測試資料的班次在 2026-11-25 早上 8 點：瀏覽器時間也固定在那時候（UI_CLOCK 可以改）
                await page.clock.set_fixed_time(CLOCK or '2026-11-25T07:58:00+08:00')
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

if __name__ == '__main__':
    asyncio.run(main())
