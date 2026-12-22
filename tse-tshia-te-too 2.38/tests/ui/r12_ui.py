# r12：開場畫面、規劃中畫面、驗收單 P1（焦點、儲存行程換行、全程步行、範圍外方案、開走狀態、站碼、時刻表星期、候選參考點）
# python3 tests/ui/r12_ui.py http://127.0.0.1:8090 輸出資料夾 desktop|galaxy
# 伺服器要用 PHP_CLI_SERVER_WORKERS=4 啟動（規劃中要同時查進度）
import sys, json, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
DEVICE = sys.argv[3] if len(sys.argv) > 3 else 'desktop'
MOBILE = DEVICE != 'desktop'
OUT.mkdir(parents=True, exist_ok=True)
HERE = Path(__file__).parent
STUB = (HERE / 'ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
PROFILES = {'desktop': dict(viewport={'width': 1366, 'height': 768}),
            'galaxy': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True)}
RESULTS = []


def record(code, name, ok, detail):
    RESULTS.append({'code': code, 'name': name, 'ok': bool(ok), 'detail': detail})
    print(('PASS ' if ok else 'FAIL ') + code + ' ' + name + '：' + str(detail), flush=True)


def router(ol_delay=0, ol_fail=False, journeys_delay=0, progress=None, sheet_patch=None, seen=None, patches=None):
    """progress：plan_progress.php 依呼叫次數回傳的假進度（None＝用伺服器真的進度）"""
    calls = {'progress': 0}

    async def route(r):
        url = r.request.url
        if seen is not None:
            seen.append(url)
        if 'jquery' in url:
            return await r.fulfill(body=JQ, content_type='application/javascript')
        if 'ol@' in url and url.endswith('.js'):
            if ol_fail:
                return await r.fulfill(status=404, body='', content_type='text/plain')
            if ol_delay:
                await asyncio.sleep(ol_delay)
            return await r.fulfill(body=STUB, content_type='application/javascript')
        if 'plan_progress.php' in url and progress is not None:
            k = min(calls['progress'], len(progress) - 1)
            calls['progress'] += 1
            return await r.fulfill(body=json.dumps(progress[k], ensure_ascii=False), content_type='application/json')
        if 'journeys.php' in url and journeys_delay:
            res = await r.fetch()
            body = await res.body()
            await asyncio.sleep(journeys_delay)
            try:
                return await r.fulfill(response=res, body=body)
            except Exception:
                return
        for key, fn in (patches or {}).items():  # 換掉某個 API 的回應：fn(原本的資料) 或固定的資料
            if key in url:
                if callable(fn):
                    res = await r.fetch()
                    try:
                        data = json.loads(await res.text())
                    except Exception:
                        data = {}
                    data = fn(data) or data
                else:
                    data = fn
                return await r.fulfill(body=json.dumps(data, ensure_ascii=False), content_type='application/json')
        if 'bus_sheet.php' in url and sheet_patch:
            res = await r.fetch()
            data = json.loads(await res.text())
            sheet_patch(data)
            return await r.fulfill(body=json.dumps(data, ensure_ascii=False), content_type='application/json')
        if url.startswith(BASE):
            return await r.continue_()
        return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')
    return route


async def new_page(browser, errors, wait=1500, **kw):
    ctx = await browser.new_context(**PROFILES[DEVICE])
    page = await ctx.new_page()
    page.on('pageerror', lambda e: errors.append(str(e)))
    await page.route('**/*', router(**kw))
    await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
    await page.goto(BASE + '/index.html', wait_until='commit')
    if wait:
        await page.wait_for_timeout(wait)
    return ctx, page

SET_OD = """() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
  App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); }"""


async def main():
    errors = []
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path='/usr/bin/google-chrome', args=['--no-sandbox'])

        # ---------- 開場畫面 ----------
        ctx, page = await new_page(browser, errors, wait=0, ol_delay=1.6)
        await page.wait_for_selector('#boot', timeout=5000)
        await page.wait_for_timeout(500)
        st = await page.evaluate("""(() => { const b = document.getElementById('boot'); if (!b) return null; const r = b.getBoundingClientRect();
          return { now: +b.getAttribute('aria-valuenow'), step: b.querySelector('.boot-step').textContent, land: !!b.querySelector('.boot-land'),
            full: r.width >= innerWidth - 1 && r.height >= innerHeight - 1, bar: b.querySelector('.boot-bar i').style.width }; })()""")
        await page.screenshot(path=str(OUT / f'boot-loading-{DEVICE}.png'))
        record('BOOT-1', '還沒載完：全螢幕臺灣底圖＋進度條，寫出正在做什麼', st and st['land'] and st['full'] and st['now'] == 22 and st['step'] == '載入地圖程式', st)
        await page.wait_for_timeout(3500)
        gone = await page.evaluate("!document.getElementById('boot')")
        usable = await page.evaluate("!!document.querySelector('#search-form button, #mobile-top button')")
        record('BOOT-2', '地圖程式、底圖載完：開場畫面淡出移除，畫面可以用', gone and usable, {'gone': gone, 'usable': usable})
        await ctx.close()

        ctx, page = await new_page(browser, errors, wait=1200, ol_fail=True)
        st = await page.evaluate("""(() => { const b = document.getElementById('boot'); return b && { err: !b.querySelector('.boot-err').hidden,
          text: b.querySelector('.boot-err-text').textContent, btn: !!b.querySelector('.boot-err button') }; })()""")
        await page.screenshot(path=str(OUT / f'boot-fail-{DEVICE}.png'))
        record('BOOT-3', '地圖程式下載失敗：說是哪個檔案、給「重新整理」', st and st['err'] and 'OpenLayers' in st['text'] and st['btn'], st)
        await ctx.close()
        errors.clear()  # 故意讓 ol.js 失敗，畫面上的錯誤是預期的

        # ---------- 規劃中畫面 ----------
        prog = [{'stage': 'query', 'detail': '向交通部 TDX 查詢', 'steps': {'query': 0.1}},
                {'stage': 'check', 'detail': '找到 6 個方案，排除 1 個接不上的轉乘', 'steps': {'query': 0.1, 'check': 1.2}},
                {'stage': 'fare', 'detail': '', 'steps': {'query': 0.1, 'check': 1.2, 'live': 1.4, 'fare': 1.5}}]
        ctx, page = await new_page(browser, errors, journeys_delay=3.5, progress=prog)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(350)
        first = await page.evaluate("""(() => ({ run: !!document.querySelector('.plan-run'), steps: [...document.querySelectorAll('.pr-step')].map(li => li.className.replace('pr-step', '').trim()),
          names: [...document.querySelectorAll('.pr-name')].map(e => e.textContent), from: document.querySelector('.pr-end.is-from') && document.querySelector('.pr-end.is-from').textContent,
          skel: document.querySelectorAll('.skeleton-card').length,
          layer: (window.__map.layers.find(l => l.zIndex === 90) || {source: {features: []}}).source.features.length }))()""")
        record('PLAN-1', '按搜尋：規劃中畫面（起訖點、5 個步驟、第一步進行中、骨架卡片）', first['run'] and len(first['steps']) == 5 and first['steps'][0] == 'is-now'
               and first['from'] == '公館' and first['skel'] == 3, first)
        await page.wait_for_timeout(1500)
        mid = await page.evaluate("""(() => ({ steps: [...document.querySelectorAll('.pr-step')].map(li => li.className.replace('pr-step', '').trim()),
          detail: (document.querySelector('.pr-step.is-now .pr-detail') || {}).textContent, current: (document.querySelector('[aria-current="step"] .pr-name') || {}).textContent }))()""")
        await page.screenshot(path=str(OUT / f'plan-running-{DEVICE}.png'))
        record('PLAN-2', '照伺服器回報的步驟打勾：前面的打勾、目前這步寫出細節', mid['steps'][:3] in (['is-done', 'is-now', ''], ['is-done', 'is-done', 'is-done'])
               and mid['steps'][0] == 'is-done' and mid['current'] is not None, mid)
        txt = await page.evaluate("document.querySelector('.plan-run').textContent")
        record('PLAN-2b', '步驟只寫名稱，沒有「向交通部 TDX 查詢」這類小字', 'TDX' not in txt and '找到' not in txt, txt)
        lay = await page.evaluate("""(() => { const L = window.__map.layers.find(l => l.zIndex === 90);
          return L ? L.source.features.length : 0; })()""")
        record('PLAN-3', '地圖上起點到終點畫虛線和移動的小點', lay == 2, lay)
        await page.wait_for_timeout(2500)
        done = await page.evaluate("""(() => ({ run: !!document.querySelector('.plan-run'), cards: document.querySelectorAll('.journey-card').length,
          layer: (() => { const L = window.__map.layers.find(l => l.zIndex === 90); return L ? L.source.features.length : 0; })() }))()""")
        record('PLAN-4', '結果出來：規劃中畫面、虛線收掉，換成方案卡片', not done['run'] and done['cards'] >= 1 and done['layer'] == 0, done)
        await ctx.close()

        ctx, page = await new_page(browser, errors, journeys_delay=12)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(10800)
        slow = await page.evaluate("(() => { const s = document.querySelector('.pr-slow'); return s && !s.hidden ? s.textContent : null; })()")
        record('PLAN-5', '超過 10 秒：說明在等交通資料、經過幾秒', slow is not None and '還在等交通資料' in slow, slow)
        await page.click('.pr-cancel')
        await page.wait_for_timeout(300)
        can = await page.evaluate("(() => ({ text: document.getElementById('journey-results').textContent, busy: document.getElementById('search-btn') && document.getElementById('search-btn').textContent }))()")
        record('PLAN-6', '按取消：停止規劃，給「再查一次」', '已取消規劃' in can['text'] and '再查一次' in can['text'], can)
        await ctx.close()

        # ---------- 焦點（鍵盤） ----------
        ctx, page = await new_page(browser, errors)
        if not MOBILE:
            await page.evaluate("[...document.querySelectorAll('.seg [role=radio]')].find(b => b.textContent === '指定抵達').focus()")
            await page.keyboard.press('Enter')
            await page.wait_for_timeout(200)
            f1 = await page.evaluate("(() => { const a = document.activeElement; return { text: a.textContent, checked: a.getAttribute('aria-checked'), tag: a.tagName }; })()")
            record('FOCUS-1', '鍵盤切換「指定抵達」：表單重畫後焦點還在這個按鈕', f1['text'] == '指定抵達' and f1['checked'] == 'true', f1)
            await page.evaluate("document.querySelector('.opts-toggle').focus()")
            await page.keyboard.press('Enter')
            await page.wait_for_timeout(200)
            f2 = await page.evaluate("(() => { const a = document.activeElement; return { cls: a.className, expanded: a.getAttribute('aria-expanded') }; })()")
            record('FOCUS-2', '鍵盤展開「選項」：焦點留在選項按鈕', 'opts-toggle' in f2['cls'] and f2['expanded'] == 'true', f2)
        if not MOBILE:
            await page.evaluate("[...document.querySelectorAll('.seg [role=radio]')].find(b => b.textContent === '現在出發').click()")
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(2500)
        await page.evaluate("document.querySelector('.journey-card').click()")
        await page.wait_for_timeout(500)
        if not MOBILE:
            opened = await page.evaluate("""(() => { const b = document.querySelector('.route-btn'); if (!b) return null; b.focus(); return b.textContent; })()""")
            await page.keyboard.press('Enter')
            await page.wait_for_timeout(1500)
            await page.evaluate("document.querySelector('.sheet-back').focus()")
            await page.keyboard.press('Enter')
            await page.wait_for_timeout(600)
            f3 = await page.evaluate("(() => { const a = document.activeElement; return { cls: a.className, text: a.textContent }; })()")
            record('FOCUS-3', '從路線圖返回：焦點回到打開它的按鈕（不是頁首）', opened and 'route-btn' in f3['cls'] and f3['text'] == opened, {'opened': opened, **f3})

        # ---------- 儲存行程不換行 ----------
        save = await page.evaluate("""(() => { const b = [...document.querySelectorAll('.detail-actions .btn-secondary')].find(x => /儲存行程|已儲存/.test(x.textContent));
          if (!b) return null; const s = b.querySelector('span:last-child'); const lh = parseFloat(getComputedStyle(s).lineHeight) || 20;
          return { lines: Math.round(s.getBoundingClientRect().height / lh), h: Math.round(b.getBoundingClientRect().height), w: Math.round(b.getBoundingClientRect().width) }; })()""")
        await page.screenshot(path=str(OUT / f'detail-actions-{DEVICE}.png'))
        record('SAVE-1', '詳情「儲存行程」一行顯示', save and save['lines'] == 1, save)

        # ---------- 開走狀態 ----------
        st = await page.evaluate("""(() => { const S = App.journey._state; const j = JSON.parse(JSON.stringify(S.res.journeys[0]));
          const ride = j.legs.find(l => ['bus','metro','tra','thsr','lightrail','ferry'].includes(l.mode));
          j.id = 'late-start'; j.depart = '2026-11-25T07:55:00+08:00'; ride.from.time = '2026-11-25T08:03:00+08:00'; S.res.journeys = [j]; App.journey.renderList();
          const w = document.querySelector('.journey-card .jc-wait'); return { text: w && w.textContent, cls: w && w.className, faded: document.querySelector('.journey-card').classList.contains('is-gone') }; })()""")
        record('GONE-1', '建議出門時間過了、車還沒開：寫「建議出門時間已過・08:03 開車」，卡片不淡掉', st['text'] and '建議出門時間已過' in st['text'] and '08:03' in st['text'] and not st['faded'], st)
        st = await page.evaluate("""(() => { const S = App.journey._state; const j = S.res.journeys[0]; const ride = j.legs.find(l => l.from && l.from.time && l.mode !== 'walk');
          j.id = 'gone'; j.depart = '2026-11-25T07:40:00+08:00'; ride.from.time = '2026-11-25T07:50:00+08:00'; App.journey.renderList();
          const w = document.querySelector('.journey-card .jc-wait'); return { text: w && w.textContent, faded: document.querySelector('.journey-card').classList.contains('is-gone') }; })()""")
        record('GONE-2', '照時刻表已經開走（沒有即時確認）：寫「照時刻表 07:50 這班應該已經開了」', st['text'] and '照時刻表' in st['text'] and st['faded'], st)

        # ---------- 範圍外方案、全程步行、站碼 ----------
        st = await page.evaluate("""(() => { const S = App.journey._state; const j = JSON.parse(JSON.stringify(S.res.journeys[0])); j.id = 'early-1';
          S.res.early = [j]; S.res.when = '2026-11-25T08:30:00+08:00'; S.res.arrive_by = false; App.journey.renderList();
          const box = document.querySelector('.outside-box'); return box && { open: box.open, sum: box.querySelector('summary').textContent, tag: (box.querySelector('.tag') || {}).textContent }; })()""")
        record('OUT-1', '指定出發以前的方案另外一組、預設收起來、標「要提早出門」', st and not st['open'] and '要比 08:30 早出門' in st['sum'] and st['tag'] == '要提早出門', st)
        st = await page.evaluate("""(() => { const S = App.journey._state; const w = { id: 'walk-only', depart: '2026-11-25T08:00:00+08:00', arrive: '2026-11-25T08:20:00+08:00', duration: 1200,
          transfers: 0, walk_m: 1500, fare: null, legs: [{ mode: 'walk', from: { name: '公館', lat: 25.0145, lon: 121.5343, time: '2026-11-25T08:00:00+08:00' },
          to: { name: '台大', lat: 25.017, lon: 121.539, time: '2026-11-25T08:20:00+08:00' }, distance: 1500, duration: 1200 }] };
          S.res.journeys.push(w); App.journey.renderList(); const card = document.querySelector('.journey-card[data-id="walk-only"]');
          const t1 = card ? card.textContent : ''; card.click(); const d = document.querySelector('.detail-head').textContent; return { card: t1, detail: d }; })()""")
        record('WALK-1', '全程步行：卡片、詳情都不寫「免轉乘」「查不到票價」', '免轉乘' not in st['card'] + st['detail'] and '查不到票價' not in st['card'] + st['detail'] and '步行' in st['detail'], st)
        st = await page.evaluate("""(() => { const S = App.journey._state; const j = JSON.parse(JSON.stringify(S.res.journeys[0])); const ride = j.legs.find(l => l.mode === 'metro' || l.mode === 'bus');
          ride.from.name = '中正紀念堂'; ride.from.codes = ['G10', 'R08']; j.id = 'codes'; S.res.journeys = [j]; App.journey.renderList(); document.querySelector('.journey-card').click();
          const c = [...document.querySelectorAll('.code-chip')].map(e => e.textContent); const place = [...document.querySelectorAll('.tl-place')].find(e => e.textContent.indexOf('中正紀念堂') === 0);
          return { chips: c, name: place && place.firstChild.textContent }; })()""")
        record('CODE-1', '站碼放在站名旁邊的小標籤，站名不含「_G10_R08」', st['chips'][:2] == ['G10', 'R08'] and st['name'] == '中正紀念堂', st)
        await ctx.close()

        # ---------- 公車時刻表：依台灣今天星期幾 ----------
        def patch(data):
            data['timetable'] = {'0': [{'day': '星期日', 'days': [7], 'times': ['07:00', '09:00']}, {'day': '平日', 'days': [1, 2, 3, 4, 5], 'times': ['06:00', '08:10', '09:30']},
                                       {'day': '週六', 'days': [6], 'times': ['06:30']}],
                                 '1': [{'day': '週一至週五', 'times': ['06:10']}]}
        ctx, page = await new_page(browser, errors, sheet_patch=patch)
        await page.evaluate("App.emit('sheet', { kind: 'bus', city: 'Taipei', route: '307', routeId: '' })")
        await page.wait_for_timeout(1800)
        st = await page.evaluate("""(() => { const t = document.querySelector('.tt'); if (!t) return null; return { sum: t.querySelector('summary').textContent,
          on: (t.querySelector('.tt-day.is-on') || {}).textContent, days: [...t.querySelectorAll('.tt-day')].map(b => b.textContent) }; })()""")
        record('TT-1', '時刻表預設「平日」（2026-11-25 是週三），寫出今天星期幾；星期日不再是預設', st and st['on'] == '平日・今天' and '今天週三' in st['sum'], st)
        await ctx.close()

        # ---------- 候選清單：參考另一端選好的地點 ----------
        seen = []
        ctx, page = await new_page(browser, errors, seen=seen)
        await page.evaluate("""() => App.search.setFrom({id: 'metro:TMRT:G3', name: '文心崇德', kind: 'metro', lat: 24.1724, lon: 120.6847})""")
        inp = page.locator('#search-form input').nth(1)
        await inp.click()
        await inp.fill('市政府')
        await page.wait_for_timeout(800)
        q = [u for u in seen if 'search.php' in u and 'near_lat' in u]
        record('NEAR-1', '目的地候選：帶出發地的位置（同名的站先列同一個生活圈的）', bool(q) and 'near_lat=24.172' in q[-1], q[-1:] if q else seen[-3:])
        await ctx.close()

        # ---------- 公車：轉乘圖示、時速、低地板；站牌頁 ----------
        XF = [{'kind': 'metro', 'name': '公館', 'distance': 80, 'lines': [{'code': 'G', 'name': '松山新店線', 'color': '#008659'}]},
              {'kind': 'tra', 'name': '臺北', 'distance': 200}, {'kind': 'bike', 'name': 'YouBike', 'count': 2, 'distance': 40}]

        def bus_patch(data):
            st = data['directions'][0]['stops'][0]
            st['transfers'] = XF
            st['buses'] = [{'plate': 'KKA-1234', 'at': True, 'speed': 28, 'car_type': '低地板'}]
            return data
        ctx, page = await new_page(browser, errors, patches={'bus_sheet.php': bus_patch})
        await page.evaluate("App.emit('sheet', { kind: 'bus', city: 'Taipei', route: '307', routeId: '' })")
        await page.wait_for_timeout(1800)
        st = await page.evaluate("""(() => { const li = document.querySelector('#sheet-body li.stop'); if (!li) return null;
          const x = li.querySelector('.xfer'); return { lines: [...li.querySelectorAll('.xf-line')].map(e => [e.textContent, getComputedStyle(e).backgroundColor]),
            modes: [...li.querySelectorAll('.xf-mode')].map(e => e.textContent), label: x && x.getAttribute('aria-label'),
            icons: [...li.querySelectorAll('.xf-mode.is-icon')].map(b => { const r = b.getBoundingClientRect();
              return { w: Math.round(r.width), h: Math.round(r.height), title: b.getAttribute('title'), glyph: !!b.querySelector('svg, canvas, img'), text: b.textContent }; }),
            tag: (li.querySelector('.bus-tag') || {}).textContent, fleet: (document.querySelector('.bus-fleet .bus-tag') || {}).textContent }; })()""")
        await page.screenshot(path=str(OUT / f'bus-transfers-{DEVICE}.png'))
        record('XF-1', '路線頁每一站：轉乘的捷運線（線色＋代碼）、臺鐵、YouBike 圖示', st and st['lines'] == [['G', 'rgb(0, 134, 89)']] and len(st['icons']) == 2
               and '松山新店線' in (st['label'] or '') and '臺鐵臺北' in (st['label'] or '') and 'YouBike 2 站' in (st['label'] or ''), st)
        ic = (st or {}).get('icons') or []
        record('XF-2', '臺鐵、YouBike 只放圖示（不寫字），站名、站數、距離放在提示文字', len(ic) == 2 and all(i['glyph'] and i['w'] <= 20 and i['text'] == '' for i in ic)
               and '臺鐵 臺北' in ic[0]['title'] and 'YouBike 2 站' in ic[1]['title'], ic)
        record('BUS-1', '車牌旁邊寫時速、低地板（站上、行駛中清單都有）', st and '28 km/h' in st['tag'] and '低地板' in st['tag'] and '28 km/h' in (st['fleet'] or ''), st)
        board = {'place': {'id': 'busgroup:公館@25.01453,121.53433', 'name': '公館', 'kind': 'busgroup', 'operator': '', 'lines': ['0東', '307'], 'lat': 25.0145, 'lon': 121.5343},
                 'kind': 'busgroup', 'updated': '2026-11-25T07:58:00+08:00', 'transfers': XF,
                 'bus': [{'route': '0東', 'route_id': 'TPE10785', 'city': 'Taipei', 'direction': 0, 'headsign': '臺北車站', 'seconds': 120, 'status': 0, 'plate': 'KKA-1234', 'car_type': '低地板'},
                         {'route': '307', 'route_id': 'TPE10132', 'city': 'Taipei', 'direction': 1, 'headsign': '撫遠街', 'seconds': 540, 'status': 0}]}
        await page.route('**/api/board.php*', lambda r: r.fulfill(body=json.dumps(board, ensure_ascii=False), content_type='application/json'))
        await page.evaluate("document.querySelector('#sheet-body li.stop').click()")
        await page.wait_for_timeout(1500)
        st = await page.evaluate("""(() => ({ title: (document.querySelector('#sheet-body .sheet-title h2') || {}).textContent,
          xf: !!document.querySelector('#sheet-body .board-xfer .xf-line'), rows: [...document.querySelectorAll('#sheet-body .bus-board .board-row')].map(li => li.textContent) }))()""")
        await page.screenshot(path=str(OUT / f'bus-stop-board-{DEVICE}.png'))
        record('STOP-1', '路線頁點站名：站牌頁列出經過的路線、幾分到、來車車牌、低地板，上面有轉乘圖示', st['title'] == '公館' and st['xf'] and len(st['rows']) == 2
               and '來車 KKA-1234・低地板' in st['rows'][0] and '將到站' in st['rows'][0] and '9 分' in st['rows'][1], st)
        icons = await page.evaluate("""(async () => { const px = async (url) => { const im = new Image(); im.src = url; await im.decode(); const c = document.createElement('canvas');
            c.width = im.width; c.height = im.height; const g = c.getContext('2d'); g.drawImage(im, 0, 0); const d = g.getImageData(Math.round(im.width * 0.22), Math.round(im.height * 0.5), 1, 1).data; return [d[0], d[1], d[2]]; };
          return { stop: await px(App.vehicles.placeUrl('bus', App.modes.info('bus').color, '#FFFFFF')), metro: await px(App.vehicles.placeUrl('metro', App.modes.info('metro').color, '#FFFFFF')) }; })()""")
        record('ICON-1', '公車站牌是白底方牌（公車本身是實心色塊），一眼分得出站和車', min(icons['stop']) > 235 and min(icons['metro']) < 200, icons)
        await ctx.close()

        # ---------- 捷運路線圖：轉乘圖示不能擋到站名 ----------
        def metro_patch(data):
            names = ['中正紀念堂', '台北101/世貿', '南港軟體園區', '忠孝新生', '公館']
            for d in data.get('directions', []):
                for k, st in enumerate(d['stations']):
                    st['name'] = names[k % len(names)]
                    st['typical'] = 1
                    st['transfers'] = [{'kind': 'metro', 'name': st['name'], 'distance': 20, 'lines': [{'code': 'R', 'name': '淡水信義線', 'color': '#E3002C'},
                                       {'code': 'O', 'name': '中和新蘆線', 'color': '#F8B61C'}]},
                                       {'kind': 'tra', 'name': '臺北', 'distance': 150}, {'kind': 'thsr', 'name': '台北', 'distance': 160},
                                       {'kind': 'air', 'name': '松山機場', 'distance': 250}, {'kind': 'bike', 'name': 'YouBike', 'count': 5, 'distance': 30}]
            return data
        ctx, page = await new_page(browser, errors, patches={'metro_line.php': metro_patch})
        await page.evaluate("App.emit('sheet', {kind: 'metro', operator: 'TRTC', line: 'BL'})")
        await page.wait_for_timeout(1800)
        st = await page.evaluate("""(() => [...document.querySelectorAll('#sheet-body li.station')].map(li => {
            const lab = li.querySelector('.station-label'), x = li.querySelector('.xfer'), xr = x ? x.getBoundingClientRect() : null;
            const icons = x ? [...x.children] : [];
            const shown = icons.filter(i => { const r = i.getBoundingClientRect(); return r.top >= xr.top - 1 && r.bottom <= xr.bottom + 1 && r.right <= xr.right + 1; });
            const partial = icons.filter(i => { const r = i.getBoundingClientRect(); return r.top < xr.bottom - 1 && r.bottom > xr.top + 1 && r.right > xr.right + 1 && r.left < xr.right - 1; });
            return { name: lab.textContent, cut: lab.scrollWidth > lab.clientWidth + 1, shown: shown.length, total: icons.length, partial: partial.length,
              overlap: xr ? xr.left < lab.getBoundingClientRect().right - 1 : false };
          }))()""")
        await page.screenshot(path=str(OUT / f'metro-transfers-{DEVICE}.png'))
        record('XF-3', '捷運路線圖：站名完整（不被轉乘圖示擋住或變成「中正紀…」），放不下的圖示整個藏起來、不露半個',
               st and all(not r['cut'] and not r['overlap'] and r['partial'] == 0 for r in st) and all(r['shown'] >= 1 for r in st),
               [(r['name'], r['shown'], r['total'], r['cut'], r['partial']) for r in st[:5]])
        await ctx.close()

        # ---------- 公共自行車圖層開著：點 YouBike 站要打得開站點頁 ----------
        seen2 = []
        ctx, page = await new_page(browser, errors, seen=seen2)
        await page.evaluate("App.setTab('map')")
        await page.wait_for_timeout(400)
        await page.evaluate("[...document.querySelectorAll('.live-chip')].find(b => /公共自行車/.test(b.textContent)).click()")
        await page.wait_for_timeout(2500)
        await page.evaluate("(() => { const L = window.__map.layers.find(l => l.source && l.source.features.some(f => f.get('live') === 'bike')); const f = L.source.features[0]; App.emit('feature-click', f, f.getGeometry().getCoordinates()); })()")
        await page.wait_for_timeout(1800)
        st = await page.evaluate("""(() => ({ popup: (document.querySelector('.ol-popup') || {}).textContent || '', title: (document.querySelector('#view-sheet h2') || {}).textContent,
          body: (document.getElementById('sheet-body') || {}).textContent || '' }))()""")
        await page.screenshot(path=str(OUT / f'bike-station-{DEVICE}.png'))
        record('BIKE-1', '公共自行車圖層開著，點 YouBike 站：直接打開站點頁（可借、可還、從這裡出發），不是只有小視窗', st['title'] and '可借' in st['body'] and '從這裡出發' in st['body']
               and '可借' not in st['popup'], {k: v[:60] if isinstance(v, str) else v for k, v in st.items()})
        await page.evaluate("history.back()")
        await page.wait_for_timeout(500)
        seen2.clear()
        await page.evaluate("(() => { const v = window.__map.getView(); v.setZoom(17); })()")
        await page.wait_for_timeout(1500)
        q = [u for u in seen2 if 'in_view.php' in u]
        record('BIKE-2', '圖層開著時，車站圖層不再重複畫 YouBike 站（只畫圖層那個有車數的）', bool(q) and 'bike' not in q[-1].split('kinds=')[-1], q[-1:] if q else seen2[-3:])
        await ctx.close()

        # ---------- 捷運站頁：每個方向的列車動態，接到整條線 ----------
        ctx, page = await new_page(browser, errors)
        await page.evaluate("App.emit('board', {id: 'metro:TRTC:BL12', name: '台北車站', kind: 'metro', lat: 25.04612, lon: 121.51703})")
        await page.wait_for_timeout(1800)
        st = await page.evaluate("""(() => ({ rows: [...document.querySelectorAll('#sheet-body .metro-dir')].map(li => li.textContent),
          codes: [...document.querySelectorAll('#sheet-body .metro-codes .code-chip')].map(e => e.textContent), xf: !!document.querySelector('#sheet-body .board-xfer') }))()""")
        await page.screenshot(path=str(OUT / f'metro-station-{DEVICE}.png'))
        record('MST-1', '捷運站頁：每條線、每個方向一列（往哪裡、下一站、幾分到或首末班），同一站的站碼都列', len(st['rows']) >= 1 and all('往' in r and '整條線' in r for r in st['rows'])
               and 'BL12' in st['codes'], st)
        await page.evaluate("document.querySelector('#sheet-body .metro-dir').click()")
        await page.wait_for_timeout(1800)
        st2 = await page.evaluate("""(() => ({ title: (document.querySelector('#sheet-body .sheet-title h2') || {}).textContent, here: (document.querySelector('#sheet-body li.station.is-here .station-label') || {}).textContent }))()""")
        record('MST-2', '點一列：接到整條線的列車動態，標出「這一站」', st2['here'] and '這一站' in st2['here'] and '台北車站' in st2['here'], st2)
        await page.evaluate("document.querySelector('.sheet-back').click()")
        await page.wait_for_timeout(1500)
        back = await page.evaluate("document.querySelectorAll('#sheet-body .metro-dir').length")
        record('MST-3', '從整條線返回：回到車站頁', back >= 1, back)
        await ctx.close()

        # ---------- 路線動態做成按鈕 ----------
        ctx, page = await new_page(browser, errors)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(2600)
        await page.evaluate("document.querySelector('.journey-card').click()")
        await page.wait_for_timeout(700)
        st = await page.evaluate("""(() => [...document.querySelectorAll('.timeline .route-btn')].map(b => { const r = b.getBoundingClientRect(); const cs = getComputedStyle(b);
          return { text: b.textContent, h: Math.round(r.height), border: cs.borderTopWidth, ico: !!b.querySelector('.route-btn-ico') }; }))()""")
        await page.evaluate("document.querySelector('.timeline .route-btn').scrollIntoView({block: 'center'})")
        await page.wait_for_timeout(300)
        await page.screenshot(path=str(OUT / f'route-button-{DEVICE}.png'))
        record('RBTN-1', '行程詳情的「路線動態」是按鈕（有框、圖示、標題＋說明、至少 44px 高）', st and all(x['h'] >= 44 and x['border'] != '0px' and x['ico'] for x in st)
               and any('路線動態' in x['text'] for x in st), st)
        await ctx.close()

        # ---------- 出發地預設「我的位置」 ----------
        ctx = await browser.new_context(**PROFILES[DEVICE], permissions=['geolocation'], geolocation={'latitude': 25.0145, 'longitude': 121.5343, 'accuracy': 15})
        page = await ctx.new_page()
        page.on('pageerror', lambda e: errors.append(str(e)))
        await page.route('**/*', router())
        await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
        await page.goto(BASE + '/index.html')
        await page.wait_for_timeout(2000)
        st = await page.evaluate("(() => ({ from: App.search.from && { name: App.search.from.name, lat: App.search.from.lat, pending: !!App.search.from.pending } }))()")
        record('HERE-1', '一打開：出發地預設「我的位置」；已經允許定位就直接有座標', st['from'] and st['from']['name'] == '我的位置' and st['from']['lat'] and not st['from']['pending'], st)
        await ctx.close()
        ctx, page = await new_page(browser, errors)  # 還沒允許定位：先填「我的位置」，按搜尋時才問
        st = await page.evaluate("(() => ({ from: App.search.from && { name: App.search.from.name, pending: !!App.search.from.pending } }))()")
        await page.evaluate("App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit();")
        await page.wait_for_timeout(1500)
        miss = await page.evaluate("(() => ({ text: (document.getElementById('search-miss') || {}).textContent, from: App.search.from, busy: App.search.busy }))()")
        record('HERE-2', '還沒允許定位：先寫「我的位置」，按搜尋才問；拒絕就說清楚、請輸入出發地', st['from'] and st['from']['pending'] and miss['from'] is None and not miss['busy']
               and '定位' in (miss['text'] or ''), {'start': st, 'after': miss})
        await ctx.close()

        # ---------- 臺鐵車次、YouBike 起點／終點分開 ----------
        seen3 = []
        ctx, page = await new_page(browser, errors, seen=seen3)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(2600)
        st = await page.evaluate("""(() => { const S = App.journey._state; const j = JSON.parse(JSON.stringify(S.res.journeys[0])); const ride = j.legs.find(l => l.mode === 'bus' || l.mode === 'metro');
          ride.mode = 'tra'; ride.line = '基隆-嘉義'; ride.name = '基隆-嘉義'; ride.train_no = '152'; ride.train_type = '自強'; ride.train_type_full = '自強(推拉式自強號且無自行車車廂)';
          ride.train_via = '山線'; ride.train_route = '基隆－嘉義'; j.id = 'tra-152'; S.res.journeys = [j]; App.journey.renderList();
          const card = document.querySelector('.journey-card').textContent; document.querySelector('.journey-card').click();
          return { card: card, chip: (document.querySelector('.timeline .line-chip') || {}).textContent, facts: (document.querySelector('.train-facts') || {}).textContent }; })()""")
        await page.evaluate("document.querySelector('.train-facts') && document.querySelector('.train-facts').scrollIntoView({block: 'center'})")
        await page.wait_for_timeout(300)
        await page.screenshot(path=str(OUT / f'train-leg-{DEVICE}.png'))
        record('TRAIN-1', '臺鐵段寫車種＋車次（自強 152 次），詳情有車次、經由、全程', '自強 152 次' in st['card'] and st['chip'] == '自強 152 次'
               and '山線' in (st['facts'] or '') and '基隆－嘉義' in (st['facts'] or ''), st)
        await ctx.close()

        # ---------- r12.2：趕不上的班次沉到最下面、標籤只比還趕得上的 ----------
        ctx, page = await new_page(browser, errors)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(2600)
        st = await page.evaluate("""(() => { const S = App.journey._state; const base = S.res.journeys[0];
          const mv = (j, min) => { const c = JSON.parse(JSON.stringify(j)); const sh = min * 60000; const f = t => t ? new Date(new Date(t).getTime() + sh).toISOString() : t;
            c.depart = f(c.depart); c.arrive = f(c.arrive); c.legs.forEach(l => { if (l.from) l.from.time = f(l.from.time); if (l.to) l.to.time = f(l.to.time); }); return c; };
          const gone = mv(base, -20); gone.id = 'gone-early';          // 07:45 出門、07:50 開車：現在 07:58 已經開走，但最早到
          const ok1 = mv(base, 5); ok1.id = 'ok-1';
          const ok2 = mv(base, 15); ok2.id = 'ok-2';
          const bike = mv(base, 0); bike.id = 'bike-first';            // 第一段騎 YouBike（07:50 借車），後面的車還沒開
          bike.legs.unshift({ mode: 'bike', line: '', name: 'YouBike', from: { name: '起點', time: new Date(new Date(bike.legs[0].from.time).getTime() - 12 * 60000).toISOString() },
            to: { name: bike.legs[0].from.name, time: bike.legs[0].from.time }, duration: 600, geometry: [] });
          bike.depart = bike.legs[0].from.time;
          S.res.journeys = [gone, bike, ok1, ok2]; App.journey.renderList();
          const cards = [...document.querySelectorAll('#journey-results .journey-card')];
          return { order: cards.map(c => c.dataset.id), goneTags: (cards.find(c => c.dataset.id === 'gone-early') || {}).textContent || '',
            bikeLine: ((cards.find(c => c.dataset.id === 'bike-first') || {}).querySelector || (() => null)).call(cards.find(c => c.dataset.id === 'bike-first'), '.jc-wait')?.textContent || '' }; })()""")
        await page.screenshot(path=str(OUT / f'gone-last-{DEVICE}.png'))
        mine = [x for x in st['order'] if x in ('gone-early', 'bike-first', 'ok-1', 'ok-2')]
        record('LATE-1', '趕不上的方案排到最後（大眾運輸方案之間），「最早抵達」標籤給還趕得上的', mine[-1] == 'gone-early' and '最早抵達' not in st['goneTags'], mine)
        record('LATE-2', '第一段騎 YouBike：不把借車時間當成「這班應該已經開了」，改寫後面那班車幾點開', '應該已經開了' not in st['bikeLine'] and '08:10 開車' in st['bikeLine'], st['bikeLine'])
        await ctx.close()
        if not MOBILE:
            seen4 = []
            ctx, page = await new_page(browser, errors, seen=seen4)
            await page.evaluate("document.querySelector('.opts-toggle').click()")
            await page.wait_for_timeout(300)
            labels = await page.evaluate("[...document.querySelectorAll('.opts-switch')].map(x => x.textContent)")
            await page.evaluate("[...document.querySelectorAll('.opts-switch')].find(x => /終點騎/.test(x.textContent)).querySelector('input').click()")
            await page.wait_for_timeout(300)
            await page.evaluate(SET_OD)
            await page.evaluate("App.search.submit()")
            await page.wait_for_timeout(2500)
            q = [u for u in seen4 if 'journeys.php' in u]
            summary = await page.evaluate("(document.querySelector('.search-sum-when') || {}).textContent")
            record('BIKE-3', 'YouBike 分成「起點騎」「終點騎」兩個開關；只開終點騎：只送終點騎', len(labels) == 2 and '起點騎 YouBike' in labels[0] and '終點騎 YouBike' in labels[1]
                   and q and 'bike_start=0' in q[-1] and 'bike_end=1' in q[-1] and '終點騎 YouBike' in (summary or ''), {'labels': labels, 'q': q[-1][-80:] if q else None, 'summary': summary})
            await page.evaluate("App.store.save('search-options', App.search.DEFAULT_OPTIONS)")
            await ctx.close()

        # ---------- 自己組路線：臺鐵、高鐵；公車從站牌找 ----------
        ctx, page = await new_page(browser, errors)
        await page.evaluate(SET_OD)
        await page.evaluate("App.search.submit()")
        await page.wait_for_timeout(2600)
        await page.evaluate("document.querySelector('.custom-add').click()")
        await page.wait_for_timeout(900)
        modes = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-mode button')].map(b => b.textContent)")
        await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-mode button')].find(b => b.textContent === '臺鐵').click()")
        await page.wait_for_timeout(900)
        st = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('select')].map(s => s.selectedOptions[0] && s.selectedOptions[0].textContent)")
        record('CB-1', '自己組路線多了臺鐵、高鐵；臺鐵段預設上車站是出發地附近、下車站是目的地附近', '臺鐵' in modes and '高鐵' in modes and len(st) == 2 and st[1].startswith('臺北'),
               {'modes': modes, 'stations': st})
        await page.locator('.cb-leg').nth(0).locator('.cb-search').nth(0).fill('萬華')
        await page.wait_for_timeout(900)
        await page.evaluate("document.querySelector('.cb-preview-btn').click()")
        await page.wait_for_timeout(1500)
        summ = await page.evaluate("(document.querySelector('.cb-sum') || {}).textContent || ''")
        err = await page.evaluate("(document.querySelector('.builder .cb-error') || {}).textContent || ''")
        record('CB-2', '上車站可以打字找（萬華），臺鐵段可以預覽時間', '→' in summ and '分' in summ, {'summary': summ, 'error': err})
        await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-mode button')].find(b => /公車/.test(b.textContent)).click()")
        await page.wait_for_timeout(500)
        await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-by button')].find(b => b.textContent === '從站牌找').click()")
        await page.wait_for_timeout(1200)
        groups = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-stop-group')].map(g => g.textContent)")
        await page.evaluate("document.querySelector('.cb-leg .cb-route-chip') && document.querySelector('.cb-leg .cb-route-chip').click()")
        await page.wait_for_timeout(1200)
        pair = await page.evaluate("[...document.querySelectorAll('.cb-leg')[0].querySelectorAll('.cb-pair select')].map(s => s.selectedOptions[0] && s.selectedOptions[0].textContent)")
        await page.screenshot(path=str(OUT / f'builder-stop-{DEVICE}.png'))
        record('CB-3', '公車「從站牌找」：列出附近站牌和經過的路線，點一條就帶入方向、上車站', bool(groups) and '公館' in groups[0] and len(pair) == 2 and pair[0] == '公館',
               {'groups': groups[:2], 'pair': pair})
        await ctx.close()

        # ---------- 航空：沒在飛的航班也查得到定期班表 ----------
        sched = [{'flight': 'B78601', 'airline': '立榮航空', 'airline_id': 'B7', 'dep': 'TSA', 'dep_name': '台北松山', 'arr': 'MZG', 'arr_name': '澎湖', 'dep_time': '07:30', 'arr_time': '08:20',
                  'days': '1111111', 'days_text': '每天', 'today': True, 'valid_from': '2026-10-25', 'valid_to': '2027-03-28', 'scope': 'domestic', 'aircraft': 'ATR 72-600', 'codeshare': [], 'operated_by': None}]
        ctx, page = await new_page(browser, errors, patches={'line_search.php': lambda d: {**d, 'schedule': sched, 'flight': []},
                                                             'air_info.php': {'flight': 'B78601', 'airline': {'airline_id': 'B7', 'icao': 'UIA', 'name_zh': '立榮航空', 'country': '台灣'}, 'schedules': sched}})
        await page.evaluate("App.lookup.setMode('lookup')")
        await page.fill('#lookup-input', 'B7 8601')
        await page.wait_for_timeout(900)
        st = await page.evaluate("""(() => { const g = [...document.querySelectorAll('#lookup-results .lookup-group')].find(x => x.querySelector('h3').textContent === '航班班表');
          return g && [...g.querySelectorAll('li')].map(li => li.textContent); })()""")
        record('AIR-1', '查路線打航班號：沒在飛也列出定期班表（起降地、時間、今天有沒有飛、機型）', st and '台北松山 07:30 → 澎湖 08:20' in st[0] and '今天有飛' in st[0] and 'ATR 72-600' in st[0], st)
        await page.evaluate("[...document.querySelectorAll('#lookup-results .lookup-group')].find(x => x.querySelector('h3').textContent === '航班班表').querySelector('li').click()")
        await page.wait_for_timeout(1200)
        st = await page.evaluate("""(() => ({ title: (document.querySelector('#sheet-body h2') || {}).textContent, rows: [...document.querySelectorAll('#sheet-body .flight-plans li')].map(li => li.textContent) }))()""")
        await page.screenshot(path=str(OUT / f'flight-plan-{DEVICE}.png'))
        record('AIR-2', '點班表：航班頁（航空公司、每一段的時間、星期、期間、機型、今天有沒有飛）', st['title'] == 'B78601' and st['rows'] and '每天' in st['rows'][0] and '今天有飛' in st['rows'][0], st)
        await ctx.close()

        record('ERR', '頁面沒有 JavaScript 錯誤', not errors, errors[:5])
        await browser.close()
    (OUT / f'r12-{DEVICE}.json').write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))
    print(f"\n{DEVICE}：通過 {sum(r['ok'] for r in RESULTS)} / {len(RESULTS)}")

asyncio.run(main())
