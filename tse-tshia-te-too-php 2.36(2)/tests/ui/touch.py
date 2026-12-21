# 手機觸控驗收：python3 tests/ui/touch.py http://127.0.0.1:8090 輸出資料夾 [裝置 s25|iphone]
# 用 Chrome 的觸控模擬（CDP Input.dispatchTouchEvent／synthesizePinchGesture／synthesizeScrollGesture／imeSetComposition），
# 不是只縮小視窗：手指拖曳、兩指縮放、捲動、長按、注音選字、Android 返回都真的送觸控事件。
# 限制：這是 Chromium 引擎的模擬，不是 iOS Safari、Samsung Internet 或實機；地圖是 OpenLayers 替身（不會真的縮放、重畫）。
import sys, os, json, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
DEVICE = sys.argv[3] if len(sys.argv) > 3 else 's25'
OUT.mkdir(parents=True, exist_ok=True)
HERE = Path(__file__).parent
STUB = (HERE / 'ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
CLOCK = os.environ.get('UI_CLOCK', '2026-11-25T07:58:00+08:00')
PROFILES = {
    # Galaxy S25+：CSS 寬 384、高 832（實際 1440×3120）；Android Chrome
    's25': dict(viewport={'width': 384, 'height': 832}, device_scale_factor=3, is_mobile=True, has_touch=True,
                user_agent='Mozilla/5.0 (Linux; Android 15; SM-S936B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'),
    # 使用者的 Galaxy＋Samsung 瀏覽器：網址列在下面，網頁看得到的範圍只有 384×688
    'galaxy': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True,
                   user_agent='Mozilla/5.0 (Linux; Android 15; SM-S936B) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/28.0 Chrome/130.0.0.0 Mobile Safari/537.36'),
    # iPhone 尺寸（還是 Chromium 引擎，只是尺寸和 UA 像 iPhone）
    'iphone': dict(viewport={'width': 393, 'height': 852}, device_scale_factor=3, is_mobile=True, has_touch=True,
                   user_agent='Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1'),
}
INIT = ("localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.505,lat:25.036,zoom:13.6}));"
        "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr']));")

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

class Touch:
    """用 CDP 送觸控事件"""
    def __init__(self, page, cdp):
        self.page, self.cdp = page, cdp
    async def down(self, pts):
        await self.cdp.send('Input.dispatchTouchEvent', {'type': 'touchStart', 'touchPoints': [{'x': x, 'y': y, 'id': i} for i, (x, y) in enumerate(pts)]})
    async def move(self, pts):
        await self.cdp.send('Input.dispatchTouchEvent', {'type': 'touchMove', 'touchPoints': [{'x': x, 'y': y, 'id': i} for i, (x, y) in enumerate(pts)]})
    async def up(self):
        await self.cdp.send('Input.dispatchTouchEvent', {'type': 'touchEnd', 'touchPoints': []})
    async def tap(self, x, y):
        await self.down([(x, y)]); await self.page.wait_for_timeout(40); await self.up(); await self.page.wait_for_timeout(120)
    async def drag(self, x, y, dx, dy, steps=12, ms=16, sample=None):
        await self.down([(x, y)])
        out = []
        for i in range(1, steps + 1):
            await self.move([(x + dx * i / steps, y + dy * i / steps)])
            await self.page.wait_for_timeout(ms)
            if sample:
                out.append(await sample())
        await self.up()
        return out
    async def pinch(self, x, y, scale):
        # 真的兩根手指的觸控事件（會照 touch-action 走）；synthesizePinchGesture 在無頭模式會忽略 touch-action，不能用
        d0, d1 = 20, 20 * scale * 3
        pts = lambda d: [(x - d, y), (x + d, y)]
        await self.down(pts(d0))
        steps = 20
        for i in range(1, steps + 1):
            await self.move(pts(d0 + (d1 - d0) * i / steps)); await self.page.wait_for_timeout(16)
        await self.up()
    async def scroll(self, x, y, dy):
        # 手指往上滑 dy（負數＝內容往下捲）；synthesizeScrollGesture 在無頭模式沒有作用，改送真的觸控事件
        await self.drag(x, y, 0, dy, steps=16, ms=16)
    async def long_press(self, x, y, ms=800, wiggle=0):
        await self.down([(x, y)])
        if wiggle:
            await self.page.wait_for_timeout(100)
            await self.move([(x + wiggle, y)])
        await self.page.wait_for_timeout(ms)
        await self.up()
        await self.page.wait_for_timeout(200)

async def box(page, sel):
    return await page.eval_on_selector(sel, 'e => { const r = e.getBoundingClientRect(); return [r.left, r.top, r.width, r.height]; }')

async def center(page, sel):
    b = await box(page, sel)
    return b[0] + b[2] / 2, b[1] + b[3] / 2

async def new_page(browser, errors):
    ctx = await browser.new_context(**PROFILES[DEVICE])
    page = await ctx.new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('console', lambda m: m.type == 'error' and 'status of 40' not in m.text and errors.append('console: ' + m.text))
    await page.route('**/*', route)
    await page.add_init_script(INIT)
    await page.clock.set_fixed_time(CLOCK)
    await page.goto(BASE + '/index.html')
    await page.wait_for_timeout(1200)
    cdp = await ctx.new_cdp_session(page)
    return ctx, page, Touch(page, cdp)

async def vscale(page):
    return await page.evaluate('visualViewport.scale')

async def panel_h(page):
    return round(await page.evaluate("document.getElementById('panel').getBoundingClientRect().height"))

async def type_place(page, t, idx, text):
    """點輸入框、用注音組字（imeSetComposition）再送出中文，最後點第一個建議"""
    bar = page.locator('.sc-bar')
    if await bar.count() and await bar.first.is_visible():  # r10：手機首頁是一條「你想去哪裡？」，點開才有輸入框
        bb = await bar.first.bounding_box()
        await t.tap(bb['x'] + 60, bb['y'] + bb['height'] / 2)
        await page.wait_for_timeout(400)
    inp = page.locator('.search-card input[role="combobox"]').nth(idx)
    bx = await inp.bounding_box()
    await t.tap(bx['x'] + 40, bx['y'] + bx['height'] / 2)
    reqs = []
    listener = lambda r: '/api/search.php' in r.url and reqs.append(r.url)
    page.on('request', listener)
    await t.cdp.send('Input.imeSetComposition', {'text': 'ㄍㄨㄥ', 'selectionStart': 3, 'selectionEnd': 3})
    await page.wait_for_timeout(500)
    during = len(reqs)
    await t.cdp.send('Input.insertText', {'text': text})
    await page.wait_for_timeout(900)
    page.remove_listener('request', listener)
    first = page.locator('.suggest:not([hidden]) [role="option"]').first
    fb = await first.bounding_box()
    await t.tap(fb['x'] + 30, fb['y'] + fb['height'] / 2)
    await page.wait_for_timeout(500)
    return during, len(reqs)

async def main():
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        errors = []
        W, H = PROFILES[DEVICE]['viewport']['width'], PROFILES[DEVICE]['viewport']['height']

        # ---------- 1. 手勢 ----------
        ctx, page, t = await new_page(browser, errors)
        await page.screenshot(path=str(OUT / f'{DEVICE}-01-home.png'))
        mx, my = W * 0.5, H * 0.72  # 地圖區（首頁面板收起，地圖露出來）
        await t.pinch(mx, my, 2.0)
        await page.wait_for_timeout(400)
        record('M1-1', '雙指縮放地圖時，整個網頁不放大', await vscale(page) == 1, f'visualViewport.scale = {await vscale(page)}')
        cx, cy = await center(page, '#mobile-top')
        await t.pinch(cx, cy, 2.0)
        await page.wait_for_timeout(400)
        s2 = await vscale(page)
        record('M1-2', '在搜尋列等非地圖區雙指縮放：仍可放大網頁（無障礙）', s2 > 1.2, f'visualViewport.scale = {round(s2, 2)}')
        await ctx.close()

        ctx, page, t = await new_page(browser, errors)
        popup = "document.querySelector('.ol-popup') && document.querySelector('.ol-popup').offsetParent !== null && document.querySelector('.ol-popup').textContent.includes('從這裡出發')"
        await t.long_press(mx, my)
        record('M1-3', '長按地圖 0.8 秒出現「從這裡出發／到這裡」', await page.evaluate(popup), '彈出視窗出現')
        await page.keyboard.press('Escape'); await page.wait_for_timeout(300)
        await t.long_press(mx, my - 60, wiggle=25)
        record('M1-4', '長按時手指移動 25px（其實是拖地圖）：不跳出選單', not await page.evaluate(popup), '沒有彈出')
        await t.down([(mx - 60, my)]); await page.wait_for_timeout(60)
        await t.move([(mx - 60, my), (mx + 60, my)]); await page.wait_for_timeout(700); await t.up(); await page.wait_for_timeout(200)
        record('M1-5', '兩指碰地圖（縮放開始）不觸發長按', not await page.evaluate(popup), '沒有彈出')
        # 雙擊非地圖區：不放大網頁
        bx, by = await center(page, '.search-card .seg, .search-card, .tabbar .tab[aria-current]')
        await t.tap(bx, by); await page.wait_for_timeout(80); await t.tap(bx, by); await page.wait_for_timeout(400)
        record('M1-6', '在面板上點兩下不會放大網頁', await vscale(page) == 1, f'scale = {await vscale(page)}')
        await ctx.close()

        # ---------- 2. 搜尋、鍵盤、行程 ----------
        ctx, page, t = await new_page(browser, errors)
        try:
          await search_tests(page, t, W, H)
        except Exception as e:
          record('M3-x', '搜尋測試中斷', False, str(e).splitlines()[0][:160])
          await page.set_viewport_size(PROFILES[DEVICE]['viewport'])
          await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
            App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); document.activeElement.blur(); App.search.submit(); }""")
          await page.wait_for_timeout(2600)
        popup = "document.querySelector('.ol-popup') && document.querySelector('.ol-popup').offsetParent !== null && document.querySelector('.ol-popup').textContent.includes('從這裡出發')"
        # ---------- 3. Bottom Sheet ----------
        try:
          await sheet_tests(page, t, W, H, popup)
        except Exception as e:
          record('M2-x', '面板測試中斷', False, str(e).splitlines()[0][:160])

        # ---------- 4. 完整流程（第 8 節） ----------
        try:
          await flow(page, t, W, H, popup)
        except Exception as e:
          record('F-x', '完整流程中斷', False, str(e).splitlines()[0][:160])
        await ctx.close()
        await after_flow(browser, errors, W, H)

async def search_tests(page, t, W, H):
        d1, a1 = await type_place(page, t, 0, '公館')
        record('M3-1', '注音組字中不查詢，選字後才查', d1 == 0 and a1 >= 1, f'組字中 {d1} 次、送出後 {a1} 次')
        focus_to = await page.evaluate("document.activeElement && document.activeElement.closest('.search-card') ? [...document.querySelectorAll('.search-card input[role=combobox]')].indexOf(document.activeElement) : -1")
        record('M3-2', '選好出發地，自動跳到目的地（少點一次）', focus_to == 1, f'焦點在第 {focus_to} 個輸入框')
        # 模擬鍵盤打開：可視高度變小（Android 的 resizes-content；iOS 用 visualViewport，這裡只能近似）
        await page.set_viewport_size({'width': W, 'height': int(H * 0.55)})
        await page.wait_for_timeout(400)
        await t.cdp.send('Input.insertText', {'text': '臺北'})
        await page.wait_for_timeout(900)
        lb = await page.evaluate("(() => { const l = [...document.querySelectorAll('.suggest')].find(x => !x.hidden && x.offsetParent); if (!l) return null; const r = l.getBoundingClientRect(); return [Math.round(r.top), Math.round(r.bottom)]; })()")
        vh = await page.evaluate('innerHeight')
        await page.screenshot(path=str(OUT / f'{DEVICE}-02-keyboard.png'))
        hit = await page.evaluate("(() => { const o = document.querySelector('.suggest:not([hidden]) [role=option]'); if (!o) return false; const r = o.getBoundingClientRect(); const e = document.elementFromPoint(r.left + 30, r.top + r.height / 2); return !!(e && o.contains(e)); })()")
        record('M3-3', '鍵盤打開時建議清單整個在可視範圍內、點得到（太長就在清單裡捲）', lb is not None and lb[1] <= vh and hit, f'建議清單 {lb}、可視高度 {vh}、第一個建議點得到 {hit}')
        first = page.locator('.suggest:not([hidden]) [role="option"]').first
        fb = await first.bounding_box()
        await t.tap(fb['x'] + 30, fb['y'] + fb['height'] / 2)
        await page.wait_for_timeout(300)
        await page.set_viewport_size(PROFILES[DEVICE]['viewport'])
        await page.wait_for_timeout(2600)
        blurred = await page.evaluate("!document.activeElement || document.activeElement === document.body || !document.activeElement.matches('input')")
        has = await page.evaluate("document.querySelectorAll('.journey-card').length")
        record('M3-4', '選好目的地：收起鍵盤並自動規劃', blurred and has > 0, f'輸入框失焦 {blurred}、方案 {has} 個')
        if not has:  # 舊版：沒有自動規劃（目的地也可能沒填到）→ 直接查，後面的面板、流程測試才測得到
            await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
              App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); document.activeElement.blur(); App.search.submit(); }""")
            await page.wait_for_timeout(2600)
        await page.screenshot(path=str(OUT / f'{DEVICE}-03-results.png'))
        snap0 = await page.evaluate('App.sheet.current()')
        record('M4-1', '規劃完：面板停在中間、地圖顯示起終點與路線', snap0 == 'half' and await page.evaluate("App.journey.shownOnMap()"), f'面板 {snap0}')

async def sheet_tests(page, t, W, H, popup):
        grab = await center(page, '#sheet-grab')
        dist = min(200, max(60, H - 160 - (await panel_h(page))))  # 矮螢幕：中→高只差一點點，拖太多會碰到上限
        heights = await t.drag(grab[0], grab[1], 0, -dist, steps=10, ms=20, sample=lambda: panel_h(page))
        diffs = [heights[i + 1] - heights[i] for i in range(len(heights) - 1)]
        record('M2-1', '拖把手時面板立即跟手（每一步都變高）', all(d > 0 for d in diffs), f'拖曳中的高度 {heights[:4]}…{heights[-2:]}')
        await page.wait_for_timeout(450)
        record('M2-2', '放開後吸附到三段之一', await page.evaluate('App.sheet.current()') in ('half', 'full'), f'停在 {await page.evaluate("App.sheet.current()")}，高 {await panel_h(page)}')
        await page.evaluate("App.sheet.snap('full')"); await page.wait_for_timeout(450)
        # r10 卡片變矮：高螢幕上整份清單可能一頁就放得下（沒得捲）。測「先捲清單」要有可以捲的內容：不夠長就在清單後面墊高（只影響測試）
        await page.evaluate("(b => { if (b.scrollHeight - b.clientHeight < 200) document.getElementById('journey-results').appendChild(Object.assign(document.createElement('div'), {className: 'test-spacer', style: 'height:600px'})); })(document.getElementById('panel-body'))")
        body = await box(page, '#panel-body')
        await t.scroll(W / 2, body[1] + body[3] * 0.75, -380)
        await page.wait_for_timeout(500)
        st = await page.evaluate("document.getElementById('panel-body').scrollTop")
        room = await page.evaluate("(b => b.scrollHeight - b.clientHeight)(document.getElementById('panel-body'))")
        record('M1-7', '在清單上滑動是捲清單，地圖不動、沒有誤觸', st > min(50, room - 1) and not await page.evaluate(popup), f'清單捲了 {st}px（最多可捲 {room}px）')
        h_before = await panel_h(page)
        cy = await page.evaluate("(() => { const c = [...document.querySelectorAll('.journey-card')].find(c => { const r = c.getBoundingClientRect(); return r.top > 120 && r.bottom < innerHeight - 120; }); if (!c) return null; const r = c.getBoundingClientRect(); return r.top + 30; })()") or body[1] + 200
        await t.drag(W / 2, cy, 0, 160, steps=10)
        await page.wait_for_timeout(450)
        st2 = await page.evaluate("document.getElementById('panel-body').scrollTop")
        record('M2-3', '清單還沒到頂時往下拉：先捲清單，不收面板', await panel_h(page) == h_before and st2 < st, f'清單 {st}→{st2}px，面板 {h_before}→{await panel_h(page)}')
        await page.evaluate("document.getElementById('panel-body').scrollTop = 0"); await page.wait_for_timeout(100)
        cy = await page.evaluate("(() => { const c = document.querySelector('.journey-card'); const r = c.getBoundingClientRect(); return r.top + 30; })()")
        await t.drag(W / 2, cy, 0, 260, steps=12)
        await page.wait_for_timeout(450)
        record('M2-4', '清單在最上面再往下拉：面板收合', await panel_h(page) < h_before - 100, f'面板 {h_before}→{await panel_h(page)}（{await page.evaluate("App.sheet.current()")}）')
        grab = await center(page, '#sheet-grab')
        seq = []
        for _ in range(3):
            await t.tap(grab[0], grab[1]); await page.wait_for_timeout(420)
            seq.append(await page.evaluate('App.sheet.current()'))
            grab = await center(page, '#sheet-grab')
        record('M2-5', '點把手切換高度', len(set(seq)) >= 2, '→'.join(seq))
        await page.evaluate("App.sheet.snap('half')"); await page.wait_for_timeout(400)
        grab = await center(page, '#sheet-grab')
        await t.drag(grab[0], grab[1], 0, -260, steps=4, ms=8)  # 快速往上甩
        await page.wait_for_timeout(450)
        record('M2-6', '快速往上甩：依速度跳到上一段', await page.evaluate('App.sheet.current()') == 'full', await page.evaluate('App.sheet.current()'))
        pad = await page.evaluate("App.map.ol.getView().padding || []")
        record('M2-7', '面板高度改變時地圖可視範圍跟著調整（view.padding 下緣）', pad and pad[2] > 300, f'padding {pad}')

async def flow(page, t, W, H, popup):
        await page.evaluate("App.sheet.snap('half')"); await page.wait_for_timeout(400)
        first_id = await page.evaluate("document.querySelector('.journey-card').dataset.id")
        await page.evaluate("document.getElementById('panel-body').scrollTop = 0")
        await page.wait_for_timeout(300)
        card = await center(page, '.journey-card')
        bar_top = await page.evaluate("document.querySelector('.tabbar').getBoundingClientRect().top")
        ctop = (await box(page, '.journey-card'))[1]
        if card[1] > bar_top - 16:  # 矮螢幕：卡片中間被底部分頁列蓋住，點卡片露出來的上半部
            card = (card[0], max(ctop + 24, min(card[1], bar_top - 20)))
        hit = await page.evaluate(f"(e => e ? e.className : null)(document.elementFromPoint({card[0]}, {card[1]}))")
        await page.evaluate("window.__ev=[]; ['touchstart','touchend','click'].forEach(n => document.addEventListener(n, e => __ev.push(n+':'+String(e.target.className).slice(0,24)+(e.defaultPrevented?'(prevented)':'')), true)); window.__det=false; new MutationObserver(() => { if (document.querySelector('#journey-results .detail')) __det = true; }).observe(document.getElementById('journey-results'), {childList: true, subtree: true})")
        await t.tap(*card); await page.wait_for_timeout(800)
        print('  F-1 events', await page.evaluate('__ev'), 'detail ever', await page.evaluate('__det'), 'snap', await page.evaluate('App.sheet.current()'))
        record('F-1', '選擇捷運方案 → 行程詳細', await page.evaluate("!!document.querySelector('#journey-results .detail')"), f'點在 {hit}（{round(card[1])}px）')
        await page.screenshot(path=str(OUT / f'{DEVICE}-04-detail.png'))
        line = page.locator('.tl-line.is-tappable').nth(1)
        await line.scroll_into_view_if_needed()
        lb2 = await line.bounding_box()
        await t.tap(lb2['x'] + 40, lb2['y'] + lb2['height'] / 2); await page.wait_for_timeout(700)
        hl = await page.evaluate("App.journey.focusedLeg && App.journey.focusedLeg()")
        record('F-2', '點捷運路段：面板降低、地圖顯示這一段與上下車站', await page.evaluate('App.sheet.current()') == 'peek' and bool(hl), f'面板 {await page.evaluate("App.sheet.current()")}、標出 {hl}')
        await page.screenshot(path=str(OUT / f'{DEVICE}-05-leg.png'))
        await page.evaluate("App.sheet.snap('half')"); await page.wait_for_timeout(400)
        rb = page.locator('.route-btn', has_text='路線圖').first
        await rb.scroll_into_view_if_needed()
        b3 = await rb.bounding_box()
        await t.tap(b3['x'] + 30, b3['y'] + b3['height'] / 2); await page.wait_for_timeout(1500)
        ride = await page.evaluate("document.querySelectorAll('.stations li.is-ride').length")
        record('F-3', '打開捷運路線圖：看得到即時資訊與這次搭乘區間', ride >= 2, f'搭乘區間 {ride} 站')
        await page.screenshot(path=str(OUT / f'{DEVICE}-06-metro.png'))
        pick = "(() => { const bar = document.querySelector('.tabbar').getBoundingClientRect().top; const s = [...document.querySelectorAll('.stations li.station')].find(e => { const r = e.getBoundingClientRect(); return r.top > 90 && r.top + r.height / 2 < bar - 10; }); if (!s) return null; const r = s.getBoundingClientRect(); return [r.left + 80, r.top + r.height / 2]; })()"
        sp = await page.evaluate(pick)
        if not sp:  # 矮螢幕：車站都在底部分頁列下面 → 面板拉高再點
            await page.evaluate("App.sheet.snap('full')"); await page.wait_for_timeout(450)
            sp = await page.evaluate(pick)
        await t.tap(*sp); await page.wait_for_timeout(1500)
        board = await page.evaluate("!!document.querySelector('#view-sheet .board, #view-sheet .board-list, #view-sheet [data-board]') || /看板|下一班|往/.test(document.getElementById('view-sheet').textContent)")
        depth = await page.evaluate('App.nav.depth()')
        record('F-4', '點路線圖上的車站 → 車站看板', board and depth >= 3, f'看板 {board}、返回層數 {depth}')
        await page.screenshot(path=str(OUT / f'{DEVICE}-07-station.png'))
        await page.go_back(); await page.wait_for_timeout(1200)
        back1 = await page.evaluate("document.querySelectorAll('.stations li.station').length > 0 && !document.getElementById('view-sheet').hidden")
        await page.go_back(); await page.wait_for_timeout(800)
        back2 = await page.evaluate("!!document.querySelector('#journey-results .detail') && !document.getElementById('view-search').hidden")
        record('F-5', '返回：車站看板 → 捷運路線圖 → 行程詳細', back1 and back2, f'路線圖 {back1}、行程詳細 {back2}')
        await page.go_back(); await page.wait_for_timeout(800)
        lst = await page.evaluate("document.querySelectorAll('.journey-card').length")
        record('F-6', '返回：行程詳細 → 所有方案（原卡片仍在）', lst > 0 and await page.evaluate(f"document.activeElement && document.activeElement.dataset.id === '{first_id}'"), f'方案 {lst} 個，焦點回到原卡片')
        # 切換到公車方案
        cards = page.locator('.journey-card')
        bus_i = await page.evaluate("[...document.querySelectorAll('.journey-card')].findIndex(c => /免轉乘/.test(c.textContent))")
        cb = await cards.nth(max(bus_i, 1)).bounding_box()
        await page.evaluate(f"document.querySelectorAll('.journey-card')[{max(bus_i, 1)}].scrollIntoView({{block:'center'}})"); await page.wait_for_timeout(200)
        cb = await cards.nth(max(bus_i, 1)).bounding_box()
        await t.tap(cb['x'] + 60, cb['y'] + 30); await page.wait_for_timeout(800)
        bb = page.locator('.route-btn', has_text='路線動態').first
        await bb.scroll_into_view_if_needed()
        b5 = await bb.bounding_box()
        await t.tap(b5['x'] + 30, b5['y'] + b5['height'] / 2); await page.wait_for_timeout(1800)
        plates = await page.evaluate("document.querySelectorAll('#view-sheet .bus-tag').length")
        empty = await page.evaluate("(document.querySelector('#view-sheet .bus-fleet.is-empty')||{}).textContent || ''")
        stops = await page.evaluate("document.querySelectorAll('#view-sheet li.stop').length")
        ridec = await page.evaluate("document.querySelectorAll('#view-sheet li.stop.is-ride').length")
        record('F-7', '切換公車方案 → 公車路線動態：站牌、車牌（沒有車時說清楚）、搭乘區間', stops > 0 and (plates > 0 or empty), f'站牌 {stops}、車牌 {plates}、說明「{empty[:20]}」、搭乘區間 {ridec} 站')
        await page.screenshot(path=str(OUT / f'{DEVICE}-08-bus.png'))
        grab = await center(page, '#sheet-grab')
        await t.drag(grab[0], grab[1], 0, 400, steps=10)
        await page.wait_for_timeout(450)
        record('F-8', '拖把手收合面板', await page.evaluate('App.sheet.current()') == 'peek', await page.evaluate('App.sheet.current()'))
        pb = await box(page, '#panel')
        await t.pinch(W / 2, pb[1] - 140, 1.8); await page.wait_for_timeout(400)
        record('F-9', '收合後雙指縮放地圖：網頁不放大', await vscale(page) == 1, f'scale {await vscale(page)}')
        grab = await center(page, '#sheet-grab')
        await t.tap(grab[0], grab[1]); await page.wait_for_timeout(450)
        record('F-10', '點把手重新展開', await page.evaluate('App.sheet.current()') == 'half', await page.evaluate('App.sheet.current()'))
        for _ in range(3):
            if await page.evaluate("!document.getElementById('view-sheet').hidden || !!document.querySelector('#journey-results .detail') || document.querySelectorAll('.journey-card').length"):
                await page.go_back(); await page.wait_for_timeout(800)
        home = await page.evaluate("[...document.querySelectorAll('.search-card input[role=combobox]')].map(i => i.value)")
        on_site = page.url.endswith('index.html')
        record('F-11', '一路返回到搜尋首頁：不離開網站、起訖還在', on_site and all(home) and len(home) == 2, f'輸入框 {home}、網址 {page.url.split("/")[-1]}')
        await page.screenshot(path=str(OUT / f'{DEVICE}-09-home-back.png'))

RECT = "(s => { const e = typeof s === 'string' ? document.querySelector(s) : s; if (!e || !e.getClientRects().length) return null; const r = e.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)]; })"

async def plan(page):
        await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
          App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit(); }""")
        await page.wait_for_timeout(2600)

async def r5_tests(page, t, W, H):
        await plan(page)
        # 1) 面板在最低時，在清單上往上滑：面板拉高（以前要拉小橫條才行）
        await page.evaluate("App.sheet.snap('peek')"); await page.wait_for_timeout(450)
        body = await box(page, '#panel-body')
        h0 = await panel_h(page)
        await t.drag(W / 2, body[1] + 70, 0, -220, steps=12)
        await page.wait_for_timeout(500)
        snap1 = await page.evaluate('App.sheet.current()')
        record('R5-1', '面板在最低時，在方案清單上往上滑：面板跟著拉高', snap1 in ('half', 'full'), f'peek（{h0}px）→ {snap1}（{await panel_h(page)}px）')
        # 2) 中間高度、清單在最上面：往上滑先把面板拉到最高
        await page.evaluate("App.sheet.snap('half'); document.getElementById('panel-body').scrollTop = 0"); await page.wait_for_timeout(450)
        body = await box(page, '#panel-body')
        await t.drag(W / 2, body[1] + 90, 0, -200, steps=12)
        await page.wait_for_timeout(500)
        snap2 = await page.evaluate('App.sheet.current()')
        record('R5-2', '面板在中間時往上滑：先把面板拉到最高', snap2 == 'full', snap2)
        # 3) 再往上滑幾次：清單捲到底，最後一張卡片整個露出來（在底部分頁列上面）
        for _ in range(8):
            body = await box(page, '#panel-body')
            await t.drag(W / 2, min(body[1] + body[3] - 140, H - 160), 0, -260, steps=12)
            await page.wait_for_timeout(350)
        info = await page.evaluate("""(() => { const b = document.getElementById('panel-body'); const items = [...b.querySelectorAll('#journey-results > *')].filter(e => e.offsetParent);
          const last = items.pop(); const r = last.getBoundingClientRect(); const bar = document.querySelector('.tabbar').getBoundingClientRect();
          return {st: Math.round(b.scrollTop), max: b.scrollHeight - b.clientHeight, last: Math.round(r.bottom), bar: Math.round(bar.top), cls: last.className}; })()""")
        await page.screenshot(path=str(OUT / f'{DEVICE}-r5-list-bottom.png'))
        record('R5-3', '方案清單可以滑到最下面，最後一項不被底部分頁列擋住', info['st'] >= info['max'] - 2 and info['last'] <= info['bar'], f"捲 {info['st']}/{info['max']}px，最後一項（{info['cls']}）下緣 {info['last']}、分頁列上緣 {info['bar']}")

        # 4) 指定抵達：24 小時制
        await page.evaluate("document.getElementById('panel-body').scrollTop = 0; App.sheet.snap('half')"); await page.wait_for_timeout(300)
        edit = await center(page, '.search-sum .btn-secondary')
        await t.tap(*edit); await page.wait_for_timeout(500)
        seg = page.locator('.seg[aria-label="時間"] button', has_text='指定抵達')
        sb = await seg.bounding_box()
        await t.tap(sb['x'] + sb['width'] / 2, sb['y'] + sb['height'] / 2); await page.wait_for_timeout(400)
        hours = await page.evaluate("[...document.querySelectorAll('.when-h option')].map(o => o.textContent)")
        await page.select_option('.when-h', '13'); await page.select_option('.when-m', '00')
        when = await page.evaluate('App.search.when')
        text = await page.evaluate("document.querySelector('.when').textContent")
        ok24 = hours == [f'{h:02d}' for h in range(24)] and '上午' not in text and '下午' not in text and when.endswith('T13:00')
        record('R5-4', '指定時間是 24 小時制（時 00–23），選 13:00 就是 13:00', ok24, f"時的選項 {hours[0]}…{hours[-1]}（{len(hours)} 個），選完 {when}")
        # 5) 搜尋行程按鈕整個看得到
        btn = await page.evaluate(RECT + "('#search-btn')")
        top = await page.evaluate(RECT + "('#mobile-top')")
        await page.screenshot(path=str(OUT / f'{DEVICE}-r5-arrive.png'))
        record('R5-5', '修改查詢時「搜尋行程」按鈕整個看得到（不被切掉）', btn and top and btn[3] <= top[3] - 2 and btn[1] >= top[1], f'按鈕 {btn}、搜尋列 {top}')
        await t.tap((btn[0] + btn[2]) / 2, (btn[1] + btn[3]) / 2); await page.wait_for_timeout(2600)
        q = await page.evaluate("App.search.whenText ? document.querySelector('.search-sum-when') && document.querySelector('.search-sum-when').textContent : ''")
        record('R5-6', '查詢摘要用 24 小時制顯示', '13:00' in (q or ''), q)

        # 6) 點地圖上的公車：資訊框移到看得到的地圖中間（不被上面的搜尋列擋住）
        #    像截圖那樣：公車在搜尋列正下方，資訊框往上開會被搜尋列蓋住
        await page.evaluate("App.sheet.snap('half')"); await page.wait_for_timeout(450)
        tb = await page.evaluate(RECT + "('#mobile-top')")
        how = await page.evaluate("""(ty) => { const m = window.__map; let f = null;
          for (const l of m.layers) { if (!l.source || !l.visible) continue; for (const x of l.source.features) if (x.get('live') === 'bus') { f = x; break; } if (f) break; }
          if (!f) return null; window.__bus = f; const mr = m.getTargetElement().getBoundingClientRect(); const px = m.pixelOf(f); const c = m.getPixelFromCoordinate(m.getView().getCenter());
          m.getView().setCenter(m.getCoordinateFromPixel([c[0] + px[0] - innerWidth * 0.42, c[1] + px[1] - (ty - mr.top)])); return m.pixelOf(f); }""", tb[3] + 36)
        if not how:
            record('R5-7', '點公車後資訊框在可見地圖中間', False, '找不到公車')
            return
        await page.screenshot(path=str(OUT / f'{DEVICE}-r5-popup-before.png'))
        mr = await page.evaluate(RECT + "('#map')")
        # 地圖一動公車圖層會重抓（測試環境的假資料可能變空），所以直接用剛剛那台車觸發「點到車」
        await page.evaluate("""() => { const m = window.__map, f = window.__bus; const px = m.pixelOf(f);
          window.__tapAt = [px[0], px[1]]; App.emit('feature-click', f, f.getGeometry().getCoordinates()); }""")
        await page.wait_for_timeout(1400)
        g = await page.evaluate("""(() => { const p = document.querySelector('.ol-popup'); if (!p || !p.offsetParent) return null; const r = p.getBoundingClientRect();
          const top = document.getElementById('mobile-top').getBoundingClientRect(); const pan = document.getElementById('panel').getBoundingClientRect();
          const tools = document.querySelector('.map-tools').getBoundingClientRect(); const m = window.__map;
          const mr = m.getTargetElement().getBoundingClientRect(); const v = m.pixelOf(window.__bus);
          return {pop: [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)], topB: Math.round(top.bottom), panT: Math.round(pan.top), toolsL: Math.round(tools.left),
            veh: [Math.round(mr.left + v[0]), Math.round(mr.top + v[1])], before: [Math.round(mr.left + __tapAt[0]), Math.round(mr.top + __tapAt[1])], snap: App.sheet.current()}; })()""")
        await page.screenshot(path=str(OUT / f'{DEVICE}-r5-popup.png'))
        if not g:
            record('R5-7', '點公車後資訊框在可見地圖中間', False, '沒有出現資訊框')
            return
        inside = g['pop'][1] >= g['topB'] and g['veh'][1] <= g['panT'] - 6 and g['pop'][2] <= g['toolsL'] and g['pop'][0] >= 0
        mid = (g['topB'] + g['panT']) / 2
        blockmid = (g['pop'][1] + g['veh'][1]) / 2
        record('R5-7', '點公車後資訊框整個在看得到的地圖裡（不被搜尋列、面板、右邊按鈕擋到）', inside, f"車子從 {g['before']} 移到 {g['veh']}；框 {g['pop']}、搜尋列下緣 {g['topB']}、面板上緣 {g['panT']}、按鈕左緣 {g['toolsL']}")
        record('R5-8', '資訊框和車子在看得到的地圖正中間、面板先降到最低', abs(blockmid - mid) <= 24 and g['snap'] == 'peek', f"可見地圖中線 {round(mid)}、框＋車的中線 {round(blockmid)}；面板 {g['snap']}")
        close = await center(page, '.ol-popup-close')
        await t.tap(*close); await page.wait_for_timeout(500)
        record('R5-9', '關掉資訊框：面板回到原本高度', await page.evaluate('App.sheet.current()') == 'half', await page.evaluate('App.sheet.current()'))

async def after_flow(browser, errors, W, H):
        # ---------- 5. 快速連續操作 ----------
        ctx, page, t = await new_page(browser, errors)
        t0 = await page.evaluate('performance.now()')
        tabs = ['search', 'map', 'trips']
        for i in range(24):
            tb = await center(page, f'.tab[data-tab="{tabs[i % 3]}"]')
            await t.tap(*tb)
        await page.wait_for_timeout(300)
        lag = await page.evaluate('new Promise(r => { const a = performance.now(); setTimeout(() => r(performance.now() - a), 0); })')
        record('M1-8', '快速連點分頁 24 次：沒有卡死', lag < 100, f'主執行緒延遲 {round(lag)}ms')
        await ctx.close()

        # ---------- 6. 背景、前景 ----------
        ctx, page, t = await new_page(browser, errors)
        await page.evaluate("document.querySelector('.tab[data-tab=\"map\"]').click()")
        await page.wait_for_timeout(1500)
        cnt = {'n': 0}
        page.on('request', lambda r: '/api/' in r.url and cnt.__setitem__('n', cnt['n'] + 1))
        await page.evaluate("Object.defineProperty(document, 'hidden', {configurable: true, get: () => true}); Object.defineProperty(document, 'visibilityState', {configurable: true, get: () => 'hidden'}); document.dispatchEvent(new Event('visibilitychange'))")
        cnt['n'] = 0
        await page.wait_for_timeout(25000)
        hidden_n = cnt['n']
        await page.evaluate("Object.defineProperty(document, 'hidden', {configurable: true, get: () => false}); Object.defineProperty(document, 'visibilityState', {configurable: true, get: () => 'visible'}); document.dispatchEvent(new Event('visibilitychange'))")
        cnt['n'] = 0
        await page.wait_for_timeout(2500)
        back_n = cnt['n']
        record('M7-1', '進入背景後不再更新、回到前景馬上重抓', hidden_n == 0 and back_n > 0, f'背景 25 秒 {hidden_n} 次、回前景 2.5 秒 {back_n} 次')
        await ctx.close()

        # ---------- 7. r5：24 小時制、點車子後置中、清單拉到底、搜尋按鈕 ----------
        ctx, page, t = await new_page(browser, errors)
        try:
          await r5_tests(page, t, W, H)
        except Exception as e:
          record('R5-x', 'r5 測試中斷', False, str(e).splitlines()[0][:160])
        await ctx.close()

        record('M0', '整個測試沒有 JS 錯誤', not errors, errors[:3])
        (OUT / f'{DEVICE}-results.json').write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))
        print(f"通過 {sum(r['ok'] for r in RESULTS)} 項，失敗 {sum(not r['ok'] for r in RESULTS)} 項（{DEVICE}）")

asyncio.run(main())
