# r10 修改前後對照截圖與量測：python3 tests/ui/r10_shots.py http://127.0.0.1:8090 輸出資料夾 [情境...]
# 同一份測試資料、同一個時間（2026-11-25 07:58）、同樣的視窗大小，修改前（r9）、修改後各跑一次。
# 限制：Chromium 模擬；地圖是 OpenLayers 替身（不畫底圖、不做真的 declutter），量的是版面與互動，不是真實地圖渲染。
import sys, os, json, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
ONLY = set(sys.argv[3:])
OUT.mkdir(parents=True, exist_ok=True)
HERE = Path(__file__).parent
STUB = (HERE / 'ol-stub.js').read_text()
JQ = Path('/usr/share/javascript/jquery/jquery.min.js').read_text()
NANGANG = "localStorage.setItem('ttm.map-center', JSON.stringify({lon:121.607,lat:25.055,zoom:14}));"  # 遠離查詢的起始視野（南港）
LAYERS = "localStorage.setItem('ttm.live-layers', JSON.stringify(['bus','metro','tra','thsr','bike']));"
DEVICES = {
    'd1366': dict(viewport={'width': 1366, 'height': 768}),
    'd1363': dict(viewport={'width': 1363, 'height': 936}),
    'd1280': dict(viewport={'width': 1280, 'height': 720}),
    'm384': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True),
    'm384dark': dict(viewport={'width': 384, 'height': 688}, device_scale_factor=2.8125, is_mobile=True, has_touch=True, color_scheme='dark'),
    'm390': dict(viewport={'width': 390, 'height': 844}, device_scale_factor=3, is_mobile=True, has_touch=True),
}
RESULTS = {}

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/css' if url.endswith('.css') else 'text/plain')

async def search(page):
    await page.evaluate("""() => { App.search.setFrom({id: 'busgroup:公館@25.01453,121.53433', name: '公館', kind: 'bus', lat: 25.0145, lon: 121.5343});
      App.search.setTo({id: 'tra:1000', name: '臺北', kind: 'tra', lat: 25.0478, lon: 121.5170}); App.search.submit(); }""")
    await page.wait_for_timeout(2600)

# 量測：前幾張方案卡完整看得到、行程有沒有在看得到的地圖裡、哪些東西互相重疊
VISIBLE_CARDS = """(() => { const box = document.getElementById('panel-body').getBoundingClientRect(); const bar = document.querySelector('.tabbar');
  const bottom = Math.min(box.bottom, innerWidth < 900 && bar ? bar.getBoundingClientRect().top : box.bottom);
  const cards = [...document.querySelectorAll('#journey-results .journey-card')];
  return {full: cards.filter(c => { const r = c.getBoundingClientRect(); return r.top >= box.top && r.bottom <= bottom; }).length,
    timesVisible: cards.filter(c => { const r = c.querySelector('.jc-top, .jc-row1').getBoundingClientRect(); return r.top >= box.top && r.bottom <= bottom; }).length,
    heights: cards.slice(0, 3).map(c => Math.round(c.getBoundingClientRect().height))}; })()"""
ROUTE_IN_VIEW = """(() => { const m = window.__map; const L = m.layers.find(l => l.source && l.source.features.some(f => f.get('leg')));
  if (!L) return {legs: 0};
  const pad = m.getView().padding || [0, 0, 0, 0]; const size = m.getSize();
  let n = 0, inside = 0;
  for (const f of L.source.features) for (const c of f.getGeometry().getCoordinates()) { const p = m.getPixelFromCoordinate(c); n++;
    if (p[0] >= pad[3] && p[0] <= size[0] - pad[1] && p[1] >= pad[0] && p[1] <= size[1] - pad[2]) inside++; }
  return {legs: L.source.features.length, points: n, inside: inside, ratio: n ? +(inside / n).toFixed(2) : 0}; })()"""
OVERLAP = """((a, b) => { const A = document.querySelector(a), B = document.querySelector(b); if (!A || !B || !A.getClientRects().length || !B.getClientRects().length) return null;
  const r = A.getBoundingClientRect(), s = B.getBoundingClientRect(); return Math.max(0, Math.min(r.bottom, s.bottom) - Math.max(r.top, s.top)) * (r.right > s.left && s.right > r.left ? 1 : 0); })"""

async def s_home(page, dev):
    await page.wait_for_timeout(800)
    mapv = await page.evaluate("""(() => { const top = document.getElementById('mobile-top'); const bar = document.querySelector('.tabbar');
      if (innerWidth >= 900) return null; const t = top && top.getClientRects().length ? top.getBoundingClientRect().bottom : 0;
      const b = bar ? bar.getBoundingClientRect().top : innerHeight; return +((b - t) / innerHeight).toFixed(2); })()""")
    return {'map_visible_ratio': mapv, 'tools_over_tabbar_px': await page.evaluate(OVERLAP + "('.map-tools', '.tabbar')")}

async def s_results(page, dev):
    await search(page)
    return await page.evaluate(VISIBLE_CARDS)

async def s_results3(page, dev):
    """測試資料只有 2 個大眾運輸方案：複製成 4 個（時間往後推），量「前三個方案」是否一次看得到（模擬資料）"""
    await search(page)
    await page.evaluate("""() => { const S = App.journey._state; const base = S.res.journeys.slice();
      base.forEach((j, k) => { const c = JSON.parse(JSON.stringify(j)); const sh = (k + 1) * 600000;
        c.id = j.id + '-x'; const mv = t => t ? new Date(new Date(t).getTime() + sh).toISOString() : t; c.depart = mv(c.depart); c.arrive = mv(c.arrive);
        c.legs.forEach(l => { if (l.from) l.from.time = mv(l.from.time); if (l.to) l.to.time = mv(l.to.time); }); S.res.journeys.push(c); });
      S.res.custom = []; App.journey.renderList(); }""")
    await page.wait_for_timeout(600)
    await page.evaluate("document.getElementById('panel-body').scrollTop = 0")
    await page.wait_for_timeout(200)
    return await page.evaluate(VISIBLE_CARDS)

async def s_detail(page, dev):
    await search(page)
    await page.evaluate("document.querySelector('.journey-card').click()")
    await page.wait_for_timeout(1500)
    first = await page.evaluate("""(() => { const box = document.getElementById('panel-body').getBoundingClientRect(); const s = document.querySelector('.timeline li[data-leg]') || document.querySelector('.timeline li');
      const d = document.querySelector('.detail-first');  // r10：第一步寫在標頭
      return s ? {first_step_top: Math.round((d || s).getBoundingClientRect().top), first_step_text: d ? d.innerText.replace(/\\s+/g, ' ') : null, panel_bottom: Math.round(box.bottom)} : null; })()""")
    return {'route': await page.evaluate(ROUTE_IN_VIEW), 'first_step': first}

async def s_sheet(page, dev):
    await search(page)
    await page.evaluate("document.querySelector('.journey-card').click()")
    await page.wait_for_timeout(800)
    await page.evaluate("(document.querySelector('.timeline .route-btn') || {click(){}}).click()")
    await page.wait_for_timeout(1500)
    await page.evaluate("document.getElementById('panel-body').scrollTop += 220")
    await page.wait_for_timeout(300)
    return {'sticky_text': await page.evaluate("(document.querySelector('#view-sheet .sheet-top') || {}).innerText")}

async def s_formlayers(page, dev):
    if dev.startswith('d'):
        return None
    await page.wait_for_timeout(600)
    await page.evaluate("(document.querySelector('.search-sum .btn-secondary') || {click(){}}).click()")
    await page.evaluate("(document.querySelector('.sc-bar') || {click(){}}).click()")  # r10：首頁先是一條「你想去哪裡？」，點開才是整張表單
    await page.evaluate("[...document.querySelectorAll('button')].find(b => b.textContent.trim().startsWith('選項') && b.offsetParent) ?.click()")
    await page.wait_for_timeout(400)
    await page.evaluate("[...document.querySelectorAll('.map-tools button')].find(b => b.getAttribute('aria-label') === '圖層與圖例').click()")
    await page.wait_for_timeout(700)
    last = await page.evaluate("""(() => { const pop = document.querySelector('.layer-pop'); if (!pop || !pop.getClientRects().length) return {pop: false};
      const sc = pop.querySelector('.layer-pop-body') || pop; sc.scrollTop = sc.scrollHeight;
      const items = [...sc.querySelectorAll('button, label, input, select, li')].filter(e => e.getClientRects().length); const last = items[items.length - 1]; const r = last.getBoundingClientRect(); const pr = pop.getBoundingClientRect();
      const hit = document.elementFromPoint(r.left + r.width / 2, Math.min(r.top + r.height / 2, innerHeight - 1));
      return {pop_bottom: Math.round(pr.bottom), viewport: innerHeight, last_hittable: !!(hit && (last === hit || last.contains(hit) || hit.contains(last))), form_open: !!document.querySelector('#mobile-top .search-card') && document.getElementById('mobile-top').getBoundingClientRect().height > 200}; })()""")
    return last

SCENES = {'home': s_home, 'results': s_results, 'results3': s_results3, 'detail': s_detail, 'sheet': s_sheet, 'formlayers': s_formlayers}

async def main():
    async with async_playwright() as p:
        b = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        for dev, prof in DEVICES.items():
            for name, fn in SCENES.items():
                if ONLY and name not in ONLY and dev not in ONLY:
                    continue
                ctx = await b.new_context(**prof)
                page = await ctx.new_page()
                errors = []
                page.on('pageerror', lambda e: errors.append(str(e)))
                await page.route('**/*', route)
                await page.add_init_script(NANGANG + LAYERS)
                await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
                await page.goto(BASE + '/index.html')
                await page.wait_for_timeout(900)
                try:
                    res = await fn(page, dev)
                except Exception as e:
                    res = {'error': str(e).splitlines()[0][:160]}
                if res is None:
                    await ctx.close()
                    continue
                await page.screenshot(path=str(OUT / f'{dev}-{name}.png'))
                RESULTS[f'{dev}-{name}'] = {'measure': res, 'errors': errors[:3]}
                print(f'{dev}-{name}', json.dumps(res, ensure_ascii=False), errors[:2])
                await ctx.close()
        await b.close()
    (OUT / 'measure.json').write_text(json.dumps(RESULTS, ensure_ascii=False, indent=1))

asyncio.run(main())
