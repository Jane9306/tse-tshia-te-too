# 自訂路線＋即時導航驗收：python3 tests/ui/custom_nav.py http://127.0.0.1:8090 輸出資料夾 [galaxy|s25|desktop]
# 用 Chrome 的觸控模擬和「假定位」（Playwright set_geolocation）沿著路線移動，檢查導航每個階段顯示的字。
# 限制：Chromium 模擬，不是實機；地圖是 OpenLayers 替身；定位是程式給的座標，不是真的 GPS。
import sys, json, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
DEVICE = sys.argv[3] if len(sys.argv) > 3 else 'galaxy'
OUT.mkdir(parents=True, exist_ok=True)
HERE = Path(__file__).parent
STUB = (HERE / 'ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
PROFILES = {
    'galaxy': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True),
    's25': dict(viewport={'width': 384, 'height': 832}, device_scale_factor=3, is_mobile=True, has_touch=True),
    'desktop': dict(viewport={'width': 1366, 'height': 768}),
}
MOBILE = DEVICE != 'desktop'
RESULTS = []

def record(code, name, ok, detail):
    RESULTS.append({'code': code, 'name': name, 'ok': bool(ok), 'detail': detail})
    print(('PASS ' if ok else 'FAIL ') + code + ' ' + name + '：' + str(detail))

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')

async def click(page, sel, text=None):
    loc = page.locator(sel, has_text=text) if text else page.locator(sel)
    loc = loc.first
    await loc.scroll_into_view_if_needed()
    if MOBILE:
        await loc.tap()
    else:
        await loc.click()

async def nav_state(page):
    return await page.evaluate('App.navi.state()')

async def go(page, ctx, lat, lon, wait=700, acc=15):
    await ctx.set_geolocation({'latitude': lat, 'longitude': lon, 'accuracy': acc})
    await page.wait_for_timeout(wait)
    return await nav_state(page)

def between(a, b, t):
    return (a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t)

async def plan(page):
    await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
      App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit(); }""")
    await page.wait_for_timeout(2600)

async def main():
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        errors = []
        ctx = await browser.new_context(**PROFILES[DEVICE], permissions=['geolocation'], geolocation={'latitude': 25.0145, 'longitude': 121.5343, 'accuracy': 15})
        page = await ctx.new_page()
        page.on('pageerror', lambda e: errors.append(str(e)))
        page.on('console', lambda m: m.type == 'error' and 'status of 40' not in m.text and errors.append('console: ' + m.text))
        await page.route('**/*', route)
        await page.add_init_script("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.52,lat:25.03,zoom:13.6}));")
        await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
        await page.goto(BASE + '/index.html')
        await page.wait_for_timeout(1200)

        # ---------- 1. 自己組路線：YouBike 公館 → 西門，板南線 西門 → 台北車站 ----------
        await plan(page)
        await click(page, '.custom-add')
        await page.wait_for_timeout(900)
        record('C-1', '方案清單下面有「自己組一條路線」，按了打開組路線畫面', await page.locator('.builder').count() == 1, await page.locator('.builder-head h2').text_content())
        borrow = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('select')][0].selectedOptions[0].textContent")
        record('C-2', '借車站預設是出發地附近最近的 YouBike 站', '公館' in borrow, borrow)
        search = page.locator('.cb-leg').nth(0).locator('.cb-search').nth(1)
        await search.fill('西門')
        await page.wait_for_timeout(900)
        ret = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('select')][1].selectedOptions[0].textContent")
        record('C-3', '還車站可以打字找（輸入「西門」）', '西門' in ret, ret)
        await click(page, '.cb-add')
        await page.wait_for_timeout(500)
        await click(page, '.cb-leg:nth-child(2) .cb-mode button', '捷運')
        await page.wait_for_timeout(700)
        await page.locator('.cb-leg').nth(1).locator('select').first.select_option('TRTC-BL')
        await page.wait_for_timeout(900)
        picks = await page.evaluate("[...document.querySelectorAll('.cb-leg')[1].querySelectorAll('.cb-pair select')].map(s => s.selectedOptions[0].textContent)")
        record('C-4', '捷運上下車站：上車站預設接在上一段（西門），下車站預設最靠近目的地', picks == ['西門', '台北車站'], picks)
        await page.screenshot(path=str(OUT / f'{DEVICE}-c1-builder.png'))
        await click(page, '.cb-preview-btn')
        await page.wait_for_timeout(1200)
        summ = await page.locator('.cb-sum').text_content() if await page.locator('.cb-sum').count() else ''
        record('C-5', '預覽時間：顯示出發、抵達、總時間', '→' in summ and '分' in summ, summ)
        await page.screenshot(path=str(OUT / f'{DEVICE}-c2-preview.png'))
        await click(page, '.cb-preview .btn-primary')
        await page.wait_for_timeout(1500)
        det = await page.evaluate("(() => { const d = document.querySelector('#journey-results .detail'); return d ? d.textContent : ''; })()")
        record('C-6', '儲存後打開這條路線的行程詳細（標示是你存的、時間是估算）', '你存的自訂路線' in det and 'YouBike' in det and '板南線' in det, det[:80].replace('\n', ' '))
        await page.screenshot(path=str(OUT / f'{DEVICE}-c3-saved.png'))
        # 另一個人（另一台裝置）從附近查同樣的起訖：看得到
        other = await browser.new_context(**PROFILES[DEVICE])
        op = await other.new_page()
        await op.route('**/*', route)
        await op.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
        await op.goto(BASE + '/index.html')
        await op.wait_for_timeout(1000)
        await op.evaluate("""() => { App.search.setFrom({id: 'x', name: '台大附近', kind: 'pin', lat: 25.0152, lon: 121.5338});
          App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit(); }""")
        await op.wait_for_timeout(2600)
        box = await op.evaluate("(() => { const b = document.querySelector('.custom-box:not(.is-empty)'); return b ? b.textContent : ''; })()")
        await op.locator('.custom-box').scroll_into_view_if_needed()
        await op.screenshot(path=str(OUT / f'{DEVICE}-c4-others.png'))
        record('C-7', '別人從附近（約 100 公尺外）查同樣的起訖，方案清單出現這條自訂路線', '使用者自訂路線' in box and '存了 1 次' in box and '我存的' not in box, box[:60])
        await other.close()

        # ---------- 2. 即時導航：沿著自訂路線移動 ----------
        await click(page, '.navi-start')
        await page.wait_for_timeout(900)
        s = await nav_state(page)
        record('N-1', '開始導航：上面出現導航卡，顯示現在要做的事', s and s['title'], s and (s['title'] + '／' + s['sub']))
        await page.screenshot(path=str(OUT / f'{DEVICE}-n1-start.png'))
        o, bikeA, bikeB = (25.0145, 121.5343), (25.01475, 121.5347), (25.0434, 121.5075)
        ximen, tpe, dest = (25.04205, 121.50807), (25.04612, 121.51703), (25.0478, 121.5170)
        s = await go(page, ctx, *bikeA)
        record('N-2', '走到 YouBike 站：變成「借 YouBike」並顯示可借幾台', s['title'].startswith('在 ') and '借 YouBike' in s['title'], s['title'] + '／' + s['sub'])
        await page.screenshot(path=str(OUT / f'{DEVICE}-n2-bike.png'))
        s = await go(page, ctx, *between(bikeA, bikeB, 0.35))
        record('N-3', '沿著路線騎：變成「騎 YouBike 到…」、還剩多遠', s['title'].startswith('騎 YouBike 到') and s['boarded'], s['title'] + '／' + s['sub'])
        s = await go(page, ctx, *between(bikeA, bikeB, 0.75))
        s = await go(page, ctx, *bikeB)
        record('N-4', '到還車站：下一段變成走路到捷運站', '西門' in s['title'] and s['mode'] in ('walk', 'station'), s['title'] + '／' + s['sub'])
        s = await go(page, ctx, *ximen)
        record('N-5', '到西門站：變成「在 西門 等 板南線」', '等' in s['title'] and '板南線' in s['title'], s['title'] + '／' + s['sub'])
        await page.screenshot(path=str(OUT / f'{DEVICE}-n3-wait.png'))
        s = await go(page, ctx, *between(ximen, tpe, 0.4))
        record('N-6', '車開了（位置沿著板南線移動）：提醒「下一站 台北車站 下車」', s['title'] == '下一站 台北車站 下車', s['title'] + '／' + s['sub'])
        await page.screenshot(path=str(OUT / f'{DEVICE}-n4-alight.png'))
        cur = await page.evaluate("(() => { const li = document.querySelector('.timeline li.is-current'); const done = document.querySelectorAll('.timeline li.is-done').length; return [li ? li.getAttribute('data-leg') : null, done]; })()")
        record('N-7', '行程詳細的時間線：走過的變淡、現在這一段標出來', cur[0] is not None and cur[1] >= 3, f'目前第 {cur[0]} 段、走過 {cur[1]} 段')
        s = await go(page, ctx, *tpe)
        s = await go(page, ctx, *between(tpe, dest, 0.6))
        s = await go(page, ctx, *dest)
        record('N-8', '到目的地：顯示「已抵達」', s['arrived'] and s['title'].startswith('已抵達'), s['title'])
        await page.screenshot(path=str(OUT / f'{DEVICE}-n5-arrived.png'))
        # 收不到定位（例如地下捷運）：改用時刻表推算
        await click(page, '.navi-end')
        await page.wait_for_timeout(400)
        record('N-9', '按「結束」：導航卡收起來，回到行程詳細', not await page.evaluate('App.navi.isOn()') and await page.locator('.navi').count() == 0, '已結束')

        # ---------- 3. 趕不上：提醒＋一鍵從目前位置重新規劃 ----------
        await page.evaluate("App.nav.reset()")
        await page.wait_for_timeout(300)
        await plan(page)
        await page.evaluate("App.journey.openDetail(App.journey._state.res.journeys[0])")
        await page.wait_for_timeout(600)
        first = await page.evaluate("(() => { const j = App.journey._state.res.journeys[0]; const r = j.legs.find(l => !['walk','wait','station'].includes(l.mode)); return [r.line, r.from.name, r.from.time]; })()")
        await ctx.set_geolocation({'latitude': 25.0010, 'longitude': 121.5480, 'accuracy': 20})  # 離公館站牌約 2 公里
        await page.clock.set_fixed_time('2026-11-25T08:04:00+08:00')
        await click(page, '.navi-start')
        await page.wait_for_timeout(1500)
        s = await go(page, ctx, 25.0011, 121.5479, 1500, 20)
        record('N-10', f'離站牌還很遠、{first[0]} 快開了：提醒「可能趕不上」', '可能趕不上' in (s['alert'] or ''), (s['alert'] or '（沒有提醒）')[:70])
        await page.screenshot(path=str(OUT / f'{DEVICE}-n6-late.png'))
        reqs = []
        page.on('request', lambda r: 'journeys.php' in r.url and reqs.append(r.url))
        await click(page, '.navi-alert .pop-btn')
        await page.wait_for_timeout(2600)
        frm = await page.evaluate('App.search.from && App.search.from.name')
        record('N-11', '按「從這裡重新規劃」：從目前位置用現在時間重新查', frm == '目前位置' and reqs and 'from=25.0011' in reqs[0], f'出發地 {frm}、查詢 {reqs[0][reqs[0].find("from="):reqs[0].find("from=")+30] if reqs else "沒有"}')

        # ---------- 4. 重新整理：接著導航 ----------
        await page.evaluate("App.journey.openDetail((App.journey._state.res.custom || [])[0] || App.journey._state.res.journeys[0])")
        await page.wait_for_timeout(500)
        await click(page, '.navi-start')
        await page.wait_for_timeout(600)
        await page.reload()
        await page.wait_for_timeout(2500)
        record('N-12', '重新整理頁面：接著上次的導航', await page.evaluate('App.navi.isOn()') and await page.locator('.navi').count() == 1, await page.evaluate("(App.navi.state() || {}).title"))
        await page.evaluate('App.navi.stop()')

        record('N-0', '整個流程沒有 JS 錯誤', not errors, errors[:3])
        (OUT / f'{DEVICE}-custom-nav.json').write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))
        print(f"通過 {sum(r['ok'] for r in RESULTS)} 項，失敗 {sum(not r['ok'] for r in RESULTS)} 項（{DEVICE}）")
        await browser.close()

asyncio.run(main())
