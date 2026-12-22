# r10 六項互動與 P0 驗收：python3 tests/ui/r10_interact.py http://127.0.0.1:8090 輸出資料夾 desktop|galaxy|galaxydark|tablet
# 01 預覽、02 看全程、03 標籤避讓／行程模式、04 轉乘風險、05 資料依據、06 鍵盤，
# 加上 D1 選方案看全程、D2 卡片、D3 詳情首段、站序標頭、M1 首頁精簡搜尋列、M2 圖層面板與工具列。
# 限制：Chromium 模擬（不是三星實機、iOS Safari）；地圖是 OpenLayers 替身（不畫底圖，View.fit 不看 view.padding）。
import sys, json, asyncio, re
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
DEVICE = sys.argv[3] if len(sys.argv) > 3 else 'desktop'
OUT.mkdir(parents=True, exist_ok=True)
HERE = Path(__file__).parent
STUB = (HERE / 'ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
PROFILES = {
    'desktop': dict(viewport={'width': 1366, 'height': 768}),
    'tablet': dict(viewport={'width': 820, 'height': 1180}, device_scale_factor=2, is_mobile=True, has_touch=True),
    'galaxy': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True),
    'galaxydark': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True, color_scheme='dark'),
}
MOBILE = DEVICE != 'desktop'
NANGANG = "localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.607,lat:25.055,zoom:14}));"
LAYERS = "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr']));"
RESULTS = []

def record(code, name, ok, detail):
    RESULTS.append({'code': code, 'name': name, 'ok': bool(ok), 'detail': detail})
    print(('PASS ' if ok else 'FAIL ') + code + ' ' + name + '：' + str(detail), flush=True)

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')

async def new_page(browser, errors, geo=False):
    extra = dict(permissions=['geolocation'], geolocation={'latitude': 25.0145, 'longitude': 121.5343, 'accuracy': 15}) if geo else {}
    ctx = await browser.new_context(**PROFILES[DEVICE], **extra)
    page = await ctx.new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    await page.route('**/*', route)
    await page.add_init_script(NANGANG + LAYERS)
    await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
    await page.goto(BASE + '/index.html')
    await page.wait_for_timeout(1000)
    return ctx, page

async def plan(page, extra=True):
    await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
      App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit(); }""")
    await page.wait_for_timeout(2600)
    if extra:  # 測試資料只有 2 個大眾運輸方案：複製成 4 個（往後推 10、20 分），才測得到「上一個／下一個」「前三個」
        await page.evaluate("""() => { const S = App.journey._state; const base = S.res.journeys.slice();
          base.forEach((j, k) => { const c = JSON.parse(JSON.stringify(j)); const sh = (k + 1) * 600000; c.id = j.id + '-x';
            const mv = t => t ? new Date(new Date(t).getTime() + sh).toISOString() : t; c.depart = mv(c.depart); c.arrive = mv(c.arrive);
            c.legs.forEach(l => { if (l.from) l.from.time = mv(l.from.time); if (l.to) l.to.time = mv(l.to.time); }); S.res.journeys.push(c); });
          App.journey.renderList(); document.getElementById('panel-body').scrollTop = 0; }""")
        await page.wait_for_timeout(500)

async def tap(page, sel, nth=0):
    loc = page.locator(sel).nth(nth)
    await loc.scroll_into_view_if_needed()
    if MOBILE:
        await loc.tap()
    else:
        await loc.click()

RECT = "(s => { const e = typeof s === 'string' ? document.querySelector(s) : s; if (!e || !e.getClientRects().length) return null; const r = e.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)]; })"
ROUTE_IN_VIEW = """(() => { const m = window.__map; const L = m.layers.find(l => l.source && l.source.features.some(f => f.get('leg')));
  if (!L) return 0; const size = m.getSize(); let n = 0, inside = 0;
  for (const f of L.source.features) for (const c of f.getGeometry().getCoordinates()) { const p = m.getPixelFromCoordinate(c); n++;
    if (p[0] >= 0 && p[0] <= size[0] && p[1] >= 0 && p[1] <= size[1]) inside++; }
  return n ? +(inside / n).toFixed(2) : 0; })()"""
AWAY = "(() => { const m = window.__map; m.getView().setCenter(App.map.proj(121.65, 25.08)); m.getView().setZoom(15); })()"

async def main():
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        errors = []

        # ================= M1：首頁精簡搜尋列（手機） =================
        ctx, page = await new_page(browser, errors)
        if MOBILE and DEVICE != 'tablet':
            info = await page.evaluate("""(() => { const bar = document.querySelector('.sc-bar'); const top = document.getElementById('mobile-top'); const tab = document.querySelector('.tabbar');
              if (!bar) return null; const b = bar.getBoundingClientRect(); return {barH: Math.round(b.height), mapRatio: +((tab.getBoundingClientRect().top - top.getBoundingClientRect().bottom) / innerHeight).toFixed(2),
                lookup: !!document.querySelector('.sc-lookup'), form: !!document.querySelector('#mobile-top .search-card')}; })()""")
            record('M1-1', '手機首頁：一條 48–56px「你想去哪裡？」＋查路線，地圖露出 65% 以上', info and 48 <= info['barH'] <= 56 and info['mapRatio'] >= 0.65 and info['lookup'] and not info['form'], info)
            await page.screenshot(path=str(OUT / f'{DEVICE}-m1-home.png'))
            await tap(page, '.sc-bar'); await page.wait_for_timeout(500)
            st = await page.evaluate("({form: !!document.querySelector('#mobile-top .search-card'), focus: document.activeElement && document.activeElement.matches('.search-card input') ? [...document.querySelectorAll('.search-card input[role=combobox]')].indexOf(document.activeElement) : -1})")
            record('M1-2', '點「你想去哪裡？」展開整張表單、游標在目的地', st['form'] and st['focus'] == 1, st)
            await page.evaluate("document.activeElement && document.activeElement.blur()"); await page.wait_for_timeout(300)
            # 空白表單按搜尋：說缺哪一個
            await page.evaluate("document.getElementById('search-btn').click()"); await page.wait_for_timeout(300)
            miss = await page.evaluate("(() => { const m = document.getElementById('search-miss'); return m && !m.hidden ? m.textContent : ''; })()")
            dis = await page.evaluate("document.getElementById('search-btn').disabled")
            record('M2-5', '空白表單按「搜尋行程」：直接說缺什麼（r12.1 起出發地預設「我的位置」，所以說缺目的地；按鈕不是看不出原因的灰色）', miss in ('還沒選目的地', '請選出發地和目的地') and not dis, miss)
            await page.evaluate("document.activeElement && document.activeElement.blur()"); await page.wait_for_timeout(300)
            await tap(page, '.sc-collapse'); await page.wait_for_timeout(400)
            record('M1-3', '表單是空的：「收起，看地圖」回到一條搜尋列', await page.evaluate("!!document.querySelector('.sc-bar')"), '')
            # YouBike 開關狀態寫清楚
            await tap(page, '.sc-bar'); await page.wait_for_timeout(300)
            await page.evaluate("document.activeElement && document.activeElement.blur()")
            await page.evaluate("document.querySelector('.opts-toggle').click()"); await page.wait_for_timeout(300)
            s0 = await page.evaluate("document.querySelector('.opts-switch .opts-state').textContent")
            await page.evaluate("document.querySelector('.opts-switch input').click()"); await page.wait_for_timeout(300)
            s1 = await page.evaluate("[document.querySelector('.opts-switch .opts-state').textContent, document.querySelector('.opts-switch input').getAttribute('aria-checked')]")
            await page.evaluate("document.querySelector('.opts-switch input').click()"); await page.wait_for_timeout(200)
            record('M2-6', '「起點騎 YouBike」旁邊寫開／關（role=switch）', s0 == '關' and s1 == ['開', 'true'], f'{s0} → {s1}')
            # M2：表單開著時打開圖層：表單收起（草稿保留），面板在畫面內、最後一列點得到
            await page.evaluate("App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343})"); await page.wait_for_timeout(300)
            await page.evaluate("[...document.querySelectorAll('.map-tools button')].find(b => b.getAttribute('aria-label') === '圖層與圖例').click()"); await page.wait_for_timeout(700)
            lp = await page.evaluate("""(() => { const pop = document.querySelector('.layer-pop'); if (!pop) return null; const sc = pop.querySelector('.layer-pop-body'); sc.scrollTop = sc.scrollHeight;
              const items = [...sc.querySelectorAll('li, label, button, select')].filter(e => e.getClientRects().length); const last = items[items.length - 1]; const r = last.getBoundingClientRect();
              const hit = document.elementFromPoint(r.left + 10, r.top + r.height / 2); const pr = pop.getBoundingClientRect(); const head = pop.querySelector('.layer-pop-head').getBoundingClientRect();
              return {bottom: Math.round(pr.bottom), top: Math.round(pr.top), vh: innerHeight, lastOk: !!(hit && (hit === last || last.contains(hit))), title: pop.querySelector('h2').textContent,
                closeVisible: head.top >= 0, bar: (document.querySelector('.sc-text') || {}).textContent || '', formOpen: !!document.querySelector('#mobile-top .search-card')}; })()""")
            await page.screenshot(path=str(OUT / f'{DEVICE}-m2-layers.png'))
            record('M2-1', '表單開著時打開圖層：表單先收成一列（草稿「公館 → 目的地？」保留）', lp and not lp['formOpen'] and lp['bar'].startswith('公館'), lp and lp['bar'])
            record('M2-2', '圖層面板整個在畫面內，有標題和關閉，最後一列滑得到、點得到', lp and lp['bottom'] <= lp['vh'] and lp['top'] >= 0 and lp['lastOk'] and lp['closeVisible'] and lp['title'] == '圖層與圖例', lp)
            await page.evaluate("history.back()"); await page.wait_for_timeout(600)
            back = await page.evaluate("({pop: !!document.querySelector('.layer-pop'), form: !!document.querySelector('#mobile-top .search-card'), from: App.search.from && App.search.from.name})")
            record('M2-3', '返回鍵關掉圖層：表單展開回來、出發地還在', not back['pop'] and back['form'] and back['from'] == '公館', back)
            await page.evaluate("App.search.setFrom(null)")
            await page.evaluate("(document.querySelector('.sc-collapse') || {click(){}}).click()"); await page.wait_for_timeout(400)
            gap = await page.evaluate("(() => { const t = document.querySelector('.map-tools').getBoundingClientRect(); const b = document.querySelector('.tabbar').getBoundingClientRect(); return Math.round(b.top - t.bottom); })()")
            record('M2-4', '地圖工具在底部分頁列上方 8–12px，不重疊', 8 <= gap <= 12, f'間距 {gap}px')
        await ctx.close()

        # ================= 06 輸入框：方向鍵選建議、Esc 只關建議清單（不清空表單） =================
        if not MOBILE:
            ctx, page = await new_page(browser, errors)
            inp = page.locator('.search-card input[role="combobox"]').first
            await inp.click(); await inp.type('公館', delay=40); await page.wait_for_timeout(1200)
            op = await page.evaluate("document.querySelectorAll('.suggest:not([hidden]) [role=option]').length")
            await page.keyboard.press('ArrowDown'); await page.wait_for_timeout(150)
            act = await page.evaluate("(() => { const i = document.activeElement; const id = i.getAttribute('aria-activedescendant'); return id ? (document.getElementById(id) || {}).textContent : null; })()")
            await page.keyboard.press('Escape'); await page.wait_for_timeout(300)
            st = await page.evaluate("({open: document.querySelectorAll('.suggest:not([hidden]) [role=option]').length, val: document.querySelector('.search-card input[role=combobox]').value, form: !!document.querySelector('.search-card')})")
            record('06-9', '輸入框：↓ 移到建議、Esc 只關建議清單，打的字和表單都還在', op > 0 and act and st['open'] == 0 and st['val'] == '公館' and st['form'], f'建議 {op} 個、↓ 選到「{(act or "")[:12]}」、Esc 後 {st}')
            await ctx.close()

        # ================= 結果清單：D1、D2、01 預覽、04 轉乘風險、06 方向鍵 =================
        ctx, page = await new_page(browser, errors)
        await plan(page)
        hist0 = await page.evaluate('history.length')
        await page.screenshot(path=str(OUT / f'{DEVICE}-results.png'))
        trip_btn = await page.evaluate("(() => { const b = document.querySelector('.map-tools .tool-trip'); return b && !b.hidden; })()")
        record('02-1', '有選定方案才出現「看全程」（和我的位置、回到預設視野分開）', trip_btn, trip_btn)
        cards = await page.evaluate("""(() => { const c = document.querySelector('#journey-results .journey-card.jc2'); if (!c) return null;
          const rows = ['.jc-row1', '.ribbon', '.jc-row3', '.jc-row4'].map(s => !!c.querySelector(s));
          const nowrap = [...c.querySelectorAll('.jc-row4 > span, .jc-sum')].every(e => getComputedStyle(e).whiteSpace === 'nowrap');
          return {rows, nowrap, row3: c.querySelector('.jc-row3').innerText.replace(/\\s+/g, ' '), row4: c.querySelector('.jc-row4').innerText.replace(/\\s+/g, ' ')}; })()""")
        record('D2-1', '方案卡四行：時間／車程／票價 → 色帶 → 上車與搭法、轉乘 → 走路距離；數字和單位不拆行', cards and all(cards['rows']) and cards['nowrap'] and re.search(r'共走 \d', cards['row4']) and '下車後走' in cards['row4'], cards)
        risk = await page.evaluate("[...document.querySelectorAll('#journey-results .jc-risk')].map(e => e.className + '｜' + e.textContent)")
        record('04-1', '清單顯示最緊的一次轉乘（站名＋短句，緊迫用紅、留意用橘）', risk and re.search(r'is-(tight|ok|miss)｜.+・(轉乘只剩 \d+ 分|轉乘剩不到 1 分|沒有轉乘緩衝|預計差)', risk[0]), risk[:2])
        if not MOBILE:
            vis = await page.evaluate("""(() => { const box = document.getElementById('panel-body').getBoundingClientRect();
              return [...document.querySelectorAll('#journey-results .journey-card')].filter(c => { const r = c.getBoundingClientRect(); return r.top >= box.top && r.bottom <= box.bottom; }).length; })()""")
            record('D2-2', '1366×768：不捲動就看得到前三個方案（4 個方案的模擬資料）', vis >= 3, f'完整看得到 {vis} 張')
            # ---- 01 桌機：停 150 毫秒才預覽、不改已選、不捲動、不加歷史紀錄 ----
            sel0 = await page.evaluate('App.journey.previewState()')
            scroll0 = await page.evaluate("document.getElementById('panel-body').scrollTop")
            c2 = await page.evaluate(RECT + "(document.querySelectorAll('#journey-results .journey-card')[1])")
            c3 = await page.evaluate(RECT + "(document.querySelectorAll('#journey-results .journey-card')[2])")
            await page.mouse.move(c3[0] + 40, c3[1] + 20); await page.wait_for_timeout(60)
            await page.mouse.move(c2[0] + 40, c2[1] + 20); await page.wait_for_timeout(70)
            quick = await page.evaluate('App.journey.previewState()')
            await page.wait_for_timeout(200)
            st = await page.evaluate('App.journey.previewState()')
            pill = await page.evaluate("(() => { const p = document.getElementById('preview-pill'); return p && !p.hidden ? p.innerText.replace(/\\s+/g, ' ') : null; })()")
            await page.screenshot(path=str(OUT / f'{DEVICE}-01-hover.png'))
            ids = await page.evaluate("[...document.querySelectorAll('#journey-results .journey-card')].map(c => c.dataset.id)")
            record('01-1', '滑鼠快速滑過不預覽；停約 150 毫秒才預覽停下來的那張', quick['hover'] is None and st['hover'] == ids[1] and st['shown'] == ids[1], f'70ms：{quick["hover"]}；270ms：{st["hover"]}')
            record('01-2', '預覽時地圖上方顯示「預覽中」，寫清楚點方案才選定', pill and pill.startswith('預覽中') and '點方案才會選定' in pill, pill)
            same = (st['selected'] == sel0['selected']) and await page.evaluate("document.getElementById('panel-body').scrollTop") == scroll0 and await page.evaluate('history.length') == hist0
            record('01-3', '預覽不改已選方案、不捲動清單、不加歷史紀錄', same, f'已選 {sel0["selected"]} → {st["selected"]}')
            await page.mouse.move(900, 400); await page.wait_for_timeout(400)
            back = await page.evaluate('App.journey.previewState()')
            record('01-4', '滑鼠移開：地圖回到原本選的方案', back['hover'] is None and back['shown'] == sel0['shown'], back)
            await page.mouse.move(c2[0] + 40, c2[1] + 20); await page.wait_for_timeout(300)
            await page.keyboard.press('Escape'); await page.wait_for_timeout(200)
            esc = await page.evaluate("({s: App.journey.previewState(), detail: !!document.querySelector('#journey-results .detail')})")
            record('01-5', 'Esc 取消預覽（不關掉其他東西）', esc['s']['hover'] is None and esc['s']['shown'] == sel0['shown'] and not esc['detail'], esc)
            await page.mouse.move(900, 400); await page.wait_for_timeout(300)
            # 預覽的路線在畫面外：「看預覽全程」
            await page.evaluate(AWAY)
            await page.mouse.move(c2[0] + 40, c2[1] + 20); await page.wait_for_timeout(350)
            has_fit = await page.evaluate("!!document.querySelector('#preview-pill .pop-btn')")
            cam = await page.evaluate("window.__map.getView().getCenter().map(Math.round)")
            await page.evaluate("document.querySelector('#preview-pill .pop-btn') && document.querySelector('#preview-pill .pop-btn').click()"); await page.wait_for_timeout(700)
            ratio = await page.evaluate(ROUTE_IN_VIEW)
            record('01-6', '滑鼠預覽不移動地圖；路線在畫面外時給「看預覽全程」', has_fit and ratio >= 0.9, f'按鈕 {has_fit}、預覽前中心 {cam}、按後路線在畫面內 {ratio}')
            await page.mouse.move(900, 400); await page.wait_for_timeout(300)
            # ---- 06 鍵盤：Tab 到方案、方向鍵移動、焦點也預覽 ----
            await page.evaluate("document.querySelectorAll('#journey-results .journey-card')[0].focus()"); await page.keyboard.press('ArrowDown'); await page.wait_for_timeout(200)
            f1 = await page.evaluate("[...document.querySelectorAll('#journey-results .journey-card')].indexOf(document.activeElement)")
            await page.keyboard.press('End'); await page.wait_for_timeout(100)
            f2 = await page.evaluate("[...document.querySelectorAll('#journey-results .journey-card')].indexOf(document.activeElement)")
            await page.keyboard.press('Home'); await page.wait_for_timeout(100)
            await page.keyboard.press('ArrowDown'); await page.wait_for_timeout(150)
            kp = await page.evaluate('App.journey.previewState()')
            ring = await page.evaluate("getComputedStyle(document.activeElement).outlineStyle + ' ' + getComputedStyle(document.activeElement).outlineWidth")
            ncards = await page.evaluate("document.querySelectorAll('#journey-results .journey-card').length")
            record('06-1', '方向鍵在方案之間移動（↓ 下一個、End 最後、Home 第一）；移到哪張就預覽哪張', f1 == 1 and f2 == ncards - 1 and kp['hover'] == ids[1], f'↓→{f1}、End→{f2}、預覽 {kp["hover"]}')
            record('06-2', '鍵盤焦點有清楚的框（和已選取的樣子不同）', ring.startswith('solid 3'), ring)
            await page.keyboard.press('Enter'); await page.wait_for_timeout(1200)
            ent = await page.evaluate("({detail: !!document.querySelector('#journey-results .detail'), sel: App.journey.previewState().selected})")
            record('06-3', 'Enter 選定方案、打開詳情', ent['detail'] and ent['sel'] == ids[1], ent)
        else:
            # ---- 01 手機：卡片旁獨立的「預覽」按鈕 ----
            nested = await page.evaluate("!!document.querySelector('.journey-card .jc-preview, .journey-card button')")
            size = await page.evaluate(RECT + "('.jc-preview')")
            record('01-7', '手機每張卡片有獨立的「預覽」按鈕（不在卡片按鈕裡面），至少 44×44', not nested and size and size[2] - size[0] >= 44 and size[3] - size[1] >= 44, size)
            snap0 = await page.evaluate('App.sheet.current()')
            await page.evaluate("document.getElementById('panel-body').scrollTop = 60"); await page.wait_for_timeout(200)
            sc0 = await page.evaluate("document.getElementById('panel-body').scrollTop")
            sel0 = await page.evaluate('App.journey.previewState()')
            ids = await page.evaluate("[...document.querySelectorAll('#journey-results .journey-card')].map(c => c.dataset.id)")
            await page.evaluate("document.querySelectorAll('.jc-preview')[1].click()"); await page.wait_for_timeout(700)
            pv = await page.evaluate("""(() => { const b = document.getElementById('preview-bar'); if (!b) return null; const r = b.getBoundingClientRect();
              return {text: b.innerText.replace(/\\s+/g, ' '), bottom: Math.round(r.bottom), tab: Math.round(document.querySelector('.tabbar').getBoundingClientRect().top),
                btns: [...b.querySelectorAll('.pb-actions button, .pb-close')].map(x => x.getAttribute('aria-label') || x.textContent), panelHidden: document.getElementById('app').classList.contains('is-previewing'),
                st: App.journey.previewState()}; })()""")
            await page.screenshot(path=str(OUT / f'{DEVICE}-01-preview.png'))
            record('01-8', '按「預覽」：面板降下、出現預覽卡（上一個／下一個／看詳情／關閉預覽），在分頁列上方', pv and pv['panelHidden'] and pv['bottom'] <= pv['tab'] and all(x in pv['btns'] for x in ['‹ 上一個', '下一個 ›', '看詳情', '關閉預覽']) and pv['st']['mobile'] == ids[1], pv)
            await page.evaluate("[...document.querySelectorAll('.pb-actions button')].find(b => b.textContent.includes('下一個')).click()"); await page.wait_for_timeout(400)
            nx = await page.evaluate('App.journey.previewState()')
            record('01-9', '「下一個」換預覽下一個方案（已選的不變）', nx['mobile'] == ids[2] and nx['selected'] == sel0['selected'], nx)
            await page.evaluate("history.back()"); await page.wait_for_timeout(800)
            cl = await page.evaluate("({bar: !!document.getElementById('preview-bar'), snap: App.sheet.current(), scroll: document.getElementById('panel-body').scrollTop, st: App.journey.previewState()})")
            record('01-10', '返回鍵關閉預覽：面板高度、清單位置、已選方案都恢復', not cl['bar'] and cl['snap'] == snap0 and abs(cl['scroll'] - sc0) <= 2 and cl['st']['shown'] == sel0['shown'], cl)
            await page.evaluate("document.querySelectorAll('.jc-preview')[2].click()"); await page.wait_for_timeout(500)
            await page.evaluate("[...document.querySelectorAll('.pb-actions button')].find(b => b.textContent === '看詳情').click()"); await page.wait_for_timeout(1200)
            dt = await page.evaluate("({detail: !!document.querySelector('#journey-results .detail'), sel: App.journey.previewState().selected, bar: !!document.getElementById('preview-bar')})")
            record('01-11', '「看詳情」打開那個方案的詳情', dt['detail'] and dt['sel'] == ids[2] and not dt['bar'], dt)
            await page.evaluate("history.back()"); await page.wait_for_timeout(800)
        await ctx.close()

        # ================= D1、D3、02、05、站序標頭 =================
        ctx, page = await new_page(browser, errors)
        await plan(page, extra=False)
        await page.evaluate(AWAY); await page.wait_for_timeout(300)
        await page.evaluate("document.querySelectorAll('#journey-results .journey-card')[0].click()"); await page.wait_for_timeout(1500)  # 307 → 板南線（有轉乘）
        r1 = await page.evaluate(ROUTE_IN_VIEW)
        record('D1-1', '地圖在南港、點方案：直接縮放到整趟（不用再按「地圖」）', r1 >= 0.9, f'路線點在畫面內 {r1}（OpenLayers 替身）')
        head = await page.evaluate("""(() => { const d = document.querySelector('.detail-head'); const f = d.querySelector('.detail-first'); const c = d.querySelector('.detail-choose');
          return {first: f && f.innerText.replace(/\\s+/g, ' '), choose: c && c.textContent, chooseIsText: c && c.classList.contains('link-btn'), navi: !!d.querySelector('.navi-start'),
            firstTop: f && Math.round(f.getBoundingClientRect().top), vh: innerHeight}; })()""")
        record('D3-1', '詳情標頭直接寫第一步（「先走…至…站 → 時間 搭…往…」）', head['first'] and re.match(r'第一步 (先走 [\d,.]+ (公尺|公里)至.+ → |在.+ → )?\d\d:\d\d (搭 .+|借 YouBike)', head['first']), head['first'])
        record('D3-2', '「就搭這個」改成次要文字按鈕「我選這條・匿名回饋」，開始導航仍是主要按鈕', head['choose'] == '我選這條・匿名回饋' and head['chooseIsText'] and head['navi'], head)
        gaps = await page.evaluate("[...document.querySelectorAll('.tl-gap')].map(e => e.textContent)")
        record('04-2', '詳情的轉乘寫成「14:32 抵達 → 走 2 分 → 14:35 發車」＋資料依據', any(re.search(r'\d\d:\d\d 抵達 → (走 \d+ 分|同站轉乘) → \d\d:\d\d 發車・.+(依時刻表估算|含即時誤點)', g) for g in gaps), gaps[:2])
        basis = await page.evaluate("[...document.querySelectorAll('.timeline .basis-tag')].map(e => e.textContent)")
        record('05-1', '行程詳細每一段寫時間依據（依時刻表／時刻表＋即時誤點／依班距估算）', basis and all(b in ('依時刻表', '時刻表＋即時誤點', '時間依班距估算') for b in basis), basis)
        await page.screenshot(path=str(OUT / f'{DEVICE}-d3-detail.png'))
        # 02 看全程：地圖移走 → 按看全程 → 回到整趟
        await page.evaluate(AWAY); await page.wait_for_timeout(300)
        await page.evaluate("document.querySelector('.map-tools .tool-trip').click()"); await page.wait_for_timeout(900)
        r2 = await page.evaluate(ROUTE_IN_VIEW)
        snap = await page.evaluate("App.sheet.current()")
        record('02-2', '按「看全程」：完整的起點、步行、搭乘、轉乘、目的地回到畫面內' + ('（手機先把面板降到最低）' if MOBILE else ''), r2 >= 0.9 and (not MOBILE or DEVICE == 'tablet' or snap == 'peek'), f'在畫面內 {r2}、面板 {snap}')
        # 站序標頭
        if MOBILE:
            await page.evaluate("App.sheet.snap('half')"); await page.wait_for_timeout(400)
        # 測試資料的 307 站序對不到公館、西門（沒有上下車標籤）；用板南線那段的捷運路線圖
        await page.evaluate("(document.querySelectorAll('.timeline .route-btn')[1] || document.querySelector('.timeline .route-btn')).click()"); await page.wait_for_timeout(1500)
        sh = await page.evaluate("""(() => { const h = document.querySelector('.stops-head'); const j = document.getElementById('sheet-jump');
          return {head: h && h.innerText.replace(/\\s+/g, ' '), jump: j && !j.hidden ? [...j.querySelectorAll('button')].map(b => b.textContent) : []}; })()""")
        record('RS-1', '站序上方寫「各站下一班」與「各站可能是不同車輛，分鐘數不能相減」', sh['head'] == '各站下一班 各站可能是不同車輛，分鐘數不能相減', sh['head'])
        record('RS-2', '從行程點進來：有「回上車站」「看下車站」', sh['jump'] == ['回上車站', '看下車站'], sh['jump'])
        # 測試資料的路線很短、一頁放得下：後面墊高（只影響測試）才捲得動
        await page.evaluate("document.getElementById('sheet-body').appendChild(Object.assign(document.createElement('div'), {style: 'height:900px'}))")
        await page.evaluate("document.getElementById('panel-body').scrollTop += 400"); await page.wait_for_timeout(400)
        mini = await page.evaluate("(() => { const t = document.querySelector('#view-sheet .sheet-top'); return t ? {show: t.classList.contains('show-mini'), text: t.innerText.replace(/\\s+/g, ' ')} : null; })()")
        record('RS-3', '往下捲後上面還看得到路線名稱、方向、更新時間、資料依據', mini and mini['show'] and re.search(r'\S+ 往 .+ (即時到站預估|暫無即時・看時刻表|依時刻表|依班距推估).* \d\d:\d\d 更新', mini['text']), mini)
        await page.evaluate("([...document.querySelectorAll('#sheet-jump button')].find(b => b.textContent === '看下車站') || {click(){}}).click()"); await page.wait_for_timeout(900)
        off = await page.evaluate("""(() => { const t = [...document.querySelectorAll('#sheet-body .ride-tag')].find(x => x.textContent === '下車'); if (!t) return {row: [0, 0], bar: 1, bottom: 0}; const row = t.closest('li').getBoundingClientRect();
          const box = document.getElementById('panel-body').getBoundingClientRect(); const bar = document.querySelector('#view-sheet .sheet-top').getBoundingClientRect();
          const tab = document.querySelector('.tabbar'); const bottom = innerWidth < 900 ? Math.min(box.bottom, tab.getBoundingClientRect().top) : box.bottom;
          return {row: [Math.round(row.top), Math.round(row.bottom)], bar: Math.round(bar.bottom), bottom: Math.round(bottom)}; })()""")
        record('RS-4', '按「看下車站」：下車站捲到看得到的地方（不被黏住的標頭蓋住）', off['row'][0] >= off['bar'] and off['row'][1] <= off['bottom'], off)
        await page.screenshot(path=str(OUT / f'{DEVICE}-rs-sheet.png'))
        # r11 回報：從列車或行程點進來的路線圖，按另一個方向會被改回原本的方向（按不動）
        # 先模擬「在地圖上點一班往第二個方向的列車」打開路線圖（第一個方向那顆按鈕就是使用者按不動的那顆）
        hs = await page.evaluate("[...document.querySelectorAll('#sheet-body .seg-btn')].map(b => b.textContent.replace('往 ', ''))")
        if len(hs) >= 2:
            await page.evaluate("history.back()"); await page.wait_for_timeout(700)
            await page.evaluate(f"App.emit('sheet', {{kind: 'metro', operator: 'TRTC', line: 'BL', headsign: {json.dumps(hs[1])}}})"); await page.wait_for_timeout(1500)
            first_sel = await page.evaluate("(document.querySelector('#sheet-body .seg-btn[aria-selected=true]') || {}).textContent")
            record('RS-5', '在地圖上點列車打開路線圖：先顯示那班車的方向', first_sel == '往 ' + hs[1], first_sel)
        for rnd in range(2):
            sw = await page.evaluate("""(() => { const b = [...document.querySelectorAll('#sheet-body .seg-btn')]; if (b.length < 2) return null;
              const t = b.find(x => x.getAttribute('aria-selected') !== 'true'); t.click(); return t.textContent; })()""")
            await page.wait_for_timeout(700)
            now = await page.evaluate("(document.querySelector('#sheet-body .seg-btn[aria-selected=true]') || {}).textContent")
            record(f'RS-5{"ab"[rnd]}', '從行程（或列車）點進來的路線圖：按另一個方向切得過去、再按切得回來', sw and now == sw, f'按「{sw}」→ 選到「{now}」')
        # 06 Esc 只關最上層、焦點回到開啟它的按鈕
        if not MOBILE:
            await page.evaluate("history.back()"); await page.wait_for_timeout(800)
            await page.evaluate("document.querySelector('.timeline .route-btn').focus()")
            await page.keyboard.press('Enter'); await page.wait_for_timeout(1400)
            await page.keyboard.press('Escape'); await page.wait_for_timeout(700)
            e1 = await page.evaluate("({sheet: !document.getElementById('view-sheet').hidden, detail: !!document.querySelector('#journey-results .detail'), focus: document.activeElement && document.activeElement.className})")
            record('06-4', 'Esc 只關最上面一層（路線站序），行程詳細還在、焦點回到「路線」按鈕', not e1['sheet'] and e1['detail'] and 'route-btn' in (e1['focus'] or ''), e1)
            await page.evaluate("document.querySelector('.map-tools .tool-layers').focus()"); await page.keyboard.press('Enter'); await page.wait_for_timeout(500)
            await page.keyboard.press('Escape'); await page.wait_for_timeout(500)
            e2 = await page.evaluate("({pop: !!document.querySelector('.layer-pop'), detail: !!document.querySelector('#journey-results .detail'), focus: document.activeElement && document.activeElement.getAttribute('aria-label')})")
            record('06-5', 'Esc 關圖層面板，焦點回到「圖層與圖例」按鈕，詳情不受影響', not e2['pop'] and e2['detail'] and e2['focus'] == '圖層與圖例', e2)
            # 注音組字中按 Esc：不關任何東西
            await page.evaluate("document.querySelector('.map-tools .tool-layers').click()"); await page.wait_for_timeout(400)
            await page.evaluate("window.dispatchEvent(new KeyboardEvent('keydown', {key: 'Escape', isComposing: true, bubbles: true}))"); await page.wait_for_timeout(400)
            e3 = await page.evaluate("!!document.querySelector('.layer-pop')")
            record('06-6', '注音／中文輸入法組字中按 Esc：不關掉面板', e3, e3)
            await page.keyboard.press('Escape'); await page.wait_for_timeout(400)
        await ctx.close()

        # ================= 03 行程模式、05 車輛資料依據、圖例 =================
        ctx, page = await new_page(browser, errors)
        await plan(page, extra=False)
        await page.wait_for_timeout(1500)
        fs = await page.evaluate("({s: App.live.focusState(), chip: (document.getElementById('focus-chip') || {}).hidden === false ? document.getElementById('focus-chip').textContent : null})")
        record('03-1', '有選定行程：跟這趟無關的車淡化（行程模式），地圖上有「顯示全部動態」', fs['s']['on'] and not fs['s']['off'] and fs['chip'] == '顯示全部動態', fs)
        await page.evaluate("document.getElementById('focus-chip').click()"); await page.wait_for_timeout(300)
        fs2 = await page.evaluate("({s: App.live.focusState(), chip: document.getElementById('focus-chip').textContent})")
        await page.evaluate("document.getElementById('focus-chip').click()"); await page.wait_for_timeout(300)
        record('03-2', '「顯示全部動態」切換：全部清楚顯示／只強調這趟', fs2['s']['off'] and fs2['chip'] == '只強調這趟的車', fs2)
        lab = await page.evaluate("""(() => { const ov = (a, b) => a[0] < b[2] && a[2] > b[0] && a[1] < b[3] && a[3] > b[1];
          App.live.relabel(); const L1 = JSON.stringify(App.live.labelled()); App.live.relabel(); const L2 = JSON.stringify(App.live.labelled());
          const lay = App.live.labelLayout(); const shown = lay.items.filter(i => i.shown), hidden = lay.items.filter(i => !i.shown);
          let clash = 0; shown.forEach((a, i) => shown.slice(i + 1).forEach(b => { if (ov(a.box, b.box)) clash++; })); shown.forEach(a => lay.reserved.forEach(r => { if (ov(a.box, r)) clash++; }));
          const why = hidden.every(hd => shown.some(a => ov(hd.box, a.box)) || lay.reserved.some(r => ov(hd.box, r)));
          return {items: lay.items.length, shown: shown.length, hidden: hidden.length, reserved: lay.reserved.length, clash, why, stable: L1 === L2}; })()""")
        record('03-3', '車號標籤避讓：顯示的標籤互不重疊、不蓋到行程起訖／上下車站名；被收起的都是讓給更重要的；重算結果一樣（不閃爍）',
               lab['clash'] == 0 and lab['why'] and lab['stable'], lab)
        thin = await page.evaluate("""(() => { const m = window.__map; const v = m.getView(); const z0 = v.getZoom(); v.setZoom(11); App.live.relabel();
          const L = m.layers.find(l => l.source && l.source.features.some(f => f.get('live') === 'bus'));
          if (L) { const f0 = L.source.features.find(f => f.get('live') === 'bus'); const c0 = f0.getGeometry().getCoordinates();  // 測試資料只有 1 台公車：在旁邊複製 30 台（只影響測試）
            for (let i = 1; i <= 30; i++) { const c = new ol.Feature(Object.assign({}, f0.getProperties(), {_v: Object.assign({}, f0.get('_v'), {key: 'test' + i})})); c.setGeometry(new ol.geom.Point([c0[0] + (i % 6) * 60, c0[1] + Math.floor(i / 6) * 60])); L.source.addFeature(c); } App.live.relabel(); }
          const fs = L ? L.source.features.filter(f => f.get('live') === 'bus') : [];
          const cells = {}; let dup = 0; fs.filter(f => !f.get('_thin')).forEach(f => { const p = m.getPixelFromCoordinate(f.getGeometry().getCoordinates()); const k = Math.floor(p[0] / 12) + ':' + Math.floor(p[1] / 12); if (cells[k]) dup++; cells[k] = 1; });
          const r = {buses: fs.length, thinned: App.live.thinCount(), dupCells: dup}; v.setZoom(14); App.live.relabel(); r.after = App.live.thinCount(); v.setZoom(z0); App.live.relabel(); return r; })()""")
        record('M2-7', '拉遠（11 級）公車點變少：同一個 12px 格子只畫一台（跟行程有關的、選中的不受影響）；放大後全部畫出', thin['after'] == 0 and thin['thinned'] > 0 and thin['dupCells'] == 0, thin)
        tipr = await page.evaluate("""(() => { const m = window.__map; const fs = []; m.layers.forEach(l => l.source && l.source.features.forEach(f => { const v = f.get('_v'); if (v && v.label) fs.push(f); }));
          const L = App.live.labelled(); const f = fs.find(x => L[x.get('_v').key] !== true); if (!f) return {skip: true};
          const px = m.getPixelFromCoordinate(f.getGeometry().getCoordinates()); (m.listeners.pointermove || []).forEach(h => h({pixel: px, dragging: false}));
          const t = document.querySelector('.map-tip'); return {label: f.get('_v').label, tip: t && !t.hidden ? t.textContent : null}; })()""")
        if not MOBILE:
            record('03-5', '車號標籤被收起來的車：滑鼠移過去用小提示顯示車號', tipr.get('skip') or (tipr['tip'] or '').startswith(tipr['label']), tipr)
        bus = await page.evaluate("""(() => { const m = window.__map; let f = null;
          for (const l of m.layers) { if (!l.source) continue; for (const x of l.source.features) if (x.get('live') === 'bus') { f = x; break; } if (f) break; }
          if (!f) return null; App.emit('feature-click', f, f.getGeometry().getCoordinates()); return true; })()""")
        await page.wait_for_timeout(900)
        pb = await page.evaluate("(() => { const e = document.querySelector('.ol-popup .pop-basis'); return e ? e.className + '｜' + e.innerText.replace(/\\s+/g, ' ') : null; })()")
        record('05-2', '點公車：資訊框寫「GPS 定位」和觀測時間', bus and pb and 'is-gps' in pb and 'GPS 定位' in pb, pb)
        await page.screenshot(path=str(OUT / f'{DEVICE}-05-popup.png'))
        await page.keyboard.press('Escape'); await page.wait_for_timeout(300)
        await page.evaluate("document.querySelector('.map-tools .tool-layers').click()"); await page.wait_for_timeout(500)
        lg = await page.evaluate("[...document.querySelectorAll('.legend-basis .basis-tag')].map(e => e.textContent)")
        record('05-3', '圖例有「資料依據」：GPS 定位、位置推估、即時到站預估、依逐班時刻表推估、依班距推估', lg == ['GPS 定位', '位置推估', '即時到站預估', '依逐班時刻表推估', '依班距推估'], lg)
        lf = await page.evaluate("!!document.querySelector('.layer-pop .layer-focus')")
        record('03-4', '圖層面板也有「顯示全部動態」開關', lf, lf)
        await page.screenshot(path=str(OUT / f'{DEVICE}-05-legend.png'))
        await ctx.close()

        # ================= 02 導航中看全程：暫停跟隨、出現「繼續跟隨」 =================
        ctx, page = await new_page(browser, errors, geo=True)
        await plan(page, extra=False)
        await page.evaluate("document.querySelector('#journey-results .journey-card').click()"); await page.wait_for_timeout(1200)
        await page.evaluate("document.querySelector('.navi-start').click()"); await page.wait_for_timeout(1500)
        f0 = await page.evaluate("App.navi.following()")
        await page.evaluate("document.querySelector('.map-tools .tool-trip').click()"); await page.wait_for_timeout(900)
        nv = await page.evaluate("({on: App.navi.isOn(), follow: App.navi.following(), btn: (b => b && !b.hidden ? b.textContent : null)(document.querySelector('.navi-center'))})")
        record('02-3', '導航中按「看全程」：暫停跟隨（導航繼續），出現「繼續跟隨」', f0 and nv['on'] and not nv['follow'] and nv['btn'] == '繼續跟隨', nv)
        await page.keyboard.press('Escape'); await page.wait_for_timeout(400)
        record('06-7', 'Esc 不會結束導航', await page.evaluate("App.navi.isOn()"), '')
        await page.evaluate("document.querySelector('.navi-center').click()"); await page.wait_for_timeout(500)
        record('02-4', '按「繼續跟隨」回到跟著我的位置', await page.evaluate("App.navi.following()"), '')
        await page.screenshot(path=str(OUT / f'{DEVICE}-02-navi.png'))
        await page.evaluate("App.navi.stop && App.navi.stop()")
        await ctx.close()

        # ================= 觸控目標 44×44（手機） =================
        if MOBILE:
            ctx, page = await new_page(browser, errors)
            await plan(page)
            small = await page.evaluate("""(() => { const sel = ['.map-tools button', '.jc-preview', '.tabbar .tab', '.list-head .sort-select', '.list-head .page-btn', '.search-sum .btn-secondary'];
              const out = []; sel.forEach(s => document.querySelectorAll(s).forEach(e => { if (!e.getClientRects().length || getComputedStyle(e).display === 'none') return; const r = e.getBoundingClientRect();
                if (r.width < 44 || r.height < 44) out.push(s + ' ' + Math.round(r.width) + '×' + Math.round(r.height)); })); return out; })()""")
            record('06-8', '手機主要按鈕至少 44×44', not small, small or '全部符合')
            await ctx.close()

        record('M0', '整個測試沒有 JS 錯誤', not errors, errors[:3])
        await browser.close()
    ok = sum(r['ok'] for r in RESULTS)
    print(f'通過 {ok} 項，失敗 {len(RESULTS) - ok} 項（{DEVICE}）')
    (OUT / f'{DEVICE}-results.json').write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))

asyncio.run(main())
