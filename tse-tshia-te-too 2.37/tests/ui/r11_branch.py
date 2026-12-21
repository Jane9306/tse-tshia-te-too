# r11.2：有分岔的捷運線（中和新蘆線）路線圖：先選支線、再選方向
# python3 tests/ui/r11_branch.py http://127.0.0.1:8090 輸出資料夾 desktop|galaxy
# 測試伺服器的資料沒有中和新蘆線，所以 metro_line.php 的回應換成一份假的分岔線（格式和後端 metro_line_sheet 一樣）
import sys, json, asyncio
from pathlib import Path
from playwright.async_api import async_playwright

BASE, OUT = sys.argv[1], Path(sys.argv[2])
DEVICE = sys.argv[3] if len(sys.argv) > 3 else 'desktop'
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

TRUNK = [('O01', '南勢角'), ('O02', '景安'), ('O03', '頂溪'), ('O04', '古亭'), ('O05', '東門'), ('O06', '忠孝新生'), ('O07', '松江南京'),
         ('O08', '行天宮'), ('O09', '中山國小'), ('O10', '民權西路'), ('O11', '大橋頭')]
HUILONG = [('O12', '台北橋'), ('O13', '菜寮'), ('O14', '三重'), ('O15', '先嗇宮'), ('O16', '頭前庄'), ('O17', '新莊'), ('O18', '輔大'), ('O19', '丹鳳'), ('O21', '迴龍')]
LUZHOU = [('O50', '三重國小'), ('O51', '三和國中'), ('O52', '徐匯中學'), ('O53', '三民高中'), ('O54', '蘆洲')]

def direction(seq, first_eta):
    sts = [{'id': i, 'name': n, 'lon': 121.5 - k * 0.004, 'lat': 25.0 + k * 0.004, 'eta': (first_eta + k * 90) % 400, 'eta_live': False,
            'eta_src': 'estimate', 'typical': 2} for k, (i, n) in enumerate(seq)]
    return {'headsign': seq[-1][1], 'stations': sts, 'trains': [{'pos': 2.4, 'at': False, 'next': 3, 'headsign': seq[-1][1], 'source': 'estimate', 'crowd': None}],
            'first_train': '06:00', 'last_train': '00:00', 'headway_min': 5, 'headway_assumed': False, 'origin': seq[0][1], 'service': 'running',
            'service_basis': 'schedule', 'has_eta': True}

def branch(label, seq, e0):
    return {'label': label, 'directions': [direction(seq, e0), direction(list(reversed(seq)), e0 + 40)]}

BR = [branch('南勢角－迴龍', TRUNK + HUILONG, 30), branch('南勢角－蘆洲', TRUNK + LUZHOU, 200)]
SHEET = {'operator': 'TRTC', 'operator_name': '臺北捷運', 'line': 'O', 'name': '中和新蘆線', 'color': '#F8B61C', 'directions': BR[0]['directions'],
         'branches': BR, 'live': False, 'updated': '2026-11-25T07:58:00+08:00'}

async def route(r):
    url = r.request.url
    if 'jquery' in url:
        return await r.fulfill(body=JQ, content_type='application/javascript')
    if 'ol@' in url and url.endswith('.js'):
        return await r.fulfill(body=STUB, content_type='application/javascript')
    if 'metro_line.php' in url and 'line=O' in url:
        return await r.fulfill(body=json.dumps(SHEET, ensure_ascii=False), content_type='application/json')
    if url.startswith(BASE):
        return await r.continue_()
    return await r.fulfill(body='', content_type='text/plain')

SEL = "(sel => [...document.querySelectorAll(sel)].filter(b => b.getAttribute('aria-selected') === 'true').map(b => b.textContent)[0] || null)"

async def state(page):
    return await page.evaluate(f"""({{branch: {SEL}('#sheet-body .seg-branch .seg-btn'), dir: {SEL}('#sheet-body .seg:not(.seg-branch) .seg-btn'),
      names: [...document.querySelectorAll('#sheet-body .station-label')].map(e => e.textContent)}})""")

async def click(page, sel, text):
    await page.evaluate(f"[...document.querySelectorAll({json.dumps(sel)})].find(b => b.textContent === {json.dumps(text)}).click()")
    await page.wait_for_timeout(500)

async def open_sheet(page, params):
    await page.evaluate("history.length > 1 && document.getElementById('view-sheet') && !document.getElementById('view-sheet').hidden ? history.back() : null")
    await page.wait_for_timeout(500)
    await page.evaluate(f"App.emit('sheet', {json.dumps(dict({'kind': 'metro', 'operator': 'TRTC', 'line': 'O'}, **params), ensure_ascii=False)})")
    await page.wait_for_timeout(1200)

async def main():
    async with async_playwright() as p:
        browser = await p.chromium.launch(executable_path='/usr/bin/google-chrome')
        ctx = await browser.new_context(**PROFILES[DEVICE])
        page = await ctx.new_page()
        errors = []
        page.on('pageerror', lambda e: errors.append(str(e)))
        await page.route('**/*', route)
        await page.clock.set_fixed_time('2026-11-25T07:58:00+08:00')
        await page.goto(BASE + '/index.html'); await page.wait_for_timeout(1000)

        await open_sheet(page, {'headsign': '蘆洲'})
        s = await state(page)
        await page.screenshot(path=str(OUT / f'{DEVICE}-o-line-luzhou.png'))
        record('B-1', '點往蘆洲的列車打開：上面一排選支線，先顯示「南勢角－蘆洲」「往 蘆洲」', s['branch'] == '南勢角－蘆洲' and s['dir'] == '往 蘆洲', s['branch'] + '｜' + str(s['dir']))
        record('B-2', '蘆洲支線的站都列出來（三重國小…蘆洲），沒有迴龍那段', '三重國小' in s['names'] and s['names'][-1] == '蘆洲' and '新莊' not in s['names'], s['names'][-6:])
        await click(page, '#sheet-body .seg-branch .seg-btn', '南勢角－迴龍')
        s = await state(page)
        record('B-3', '切到「南勢角－迴龍」：方向跟著變成「往 迴龍」，站換成迴龍那段', s['branch'] == '南勢角－迴龍' and s['dir'] == '往 迴龍' and s['names'][-1] == '迴龍', s['branch'] + '｜' + str(s['dir']))
        await click(page, '#sheet-body .seg:not(.seg-branch) .seg-btn', '往 南勢角')
        await click(page, '#sheet-body .seg-branch .seg-btn', '南勢角－蘆洲')
        s = await state(page)
        record('B-4', '選了「往 南勢角」再換支線：還是「往 南勢角」（從蘆洲出發）', s['dir'] == '往 南勢角' and s['names'][0] == '蘆洲', s['branch'] + '｜' + str(s['dir']) + '｜' + s['names'][0])
        await page.screenshot(path=str(OUT / f'{DEVICE}-o-line-to-nanshijiao.png'))

        await open_sheet(page, {'headsign': '蘆洲', 'ride': {'from': '大橋頭', 'to': '蘆洲'}})
        s = await state(page)
        tags = await page.evaluate("[...document.querySelectorAll('#sheet-body .ride-tag')].map(t => t.textContent)")
        record('B-5', '從行程（大橋頭 → 蘆洲）點進來：直接是蘆洲支線、往蘆洲，標出上車、下車', s['branch'] == '南勢角－蘆洲' and s['dir'] == '往 蘆洲' and tags == ['上車', '下車'], f"{s['branch']}｜{s['dir']}｜{tags}")
        await open_sheet(page, {'headsign': '南勢角'})
        s = await state(page)
        record('B-6', '點往南勢角的列車（兩個支線都有）：顯示第一個支線、往南勢角', s['branch'] == '南勢角－迴龍' and s['dir'] == '往 南勢角', s['branch'] + '｜' + str(s['dir']))

        # 驗收單 P0-01：自己捲動之後，自動更新、從車站看板返回都不能把畫面捲走
        await page.evaluate("document.getElementById('panel-body').scrollTop = 0")
        await page.wait_for_timeout(200)
        await page.evaluate("(() => { const pb = document.getElementById('panel-body'); pb.scrollTop = Math.min(pb.scrollHeight - pb.clientHeight, 640); })()")
        await page.wait_for_timeout(300)
        before = await page.evaluate("document.getElementById('panel-body').scrollTop")
        await page.wait_for_timeout(16500)  # 捷運路線圖每 15 秒自動更新一次
        after = await page.evaluate("document.getElementById('panel-body').scrollTop")
        record('B-9', '自己往下捲之後，15 秒自動更新：停在原本的位置', before > 100 and abs(after - before) <= 2, f'{before} → {after}')
        await page.evaluate("[...document.querySelectorAll('#sheet-body li.station')][12].click()")
        await page.wait_for_timeout(1500)
        await page.evaluate("document.querySelector('.sheet-back').click()")
        await page.wait_for_timeout(1500)
        back = await page.evaluate("document.getElementById('panel-body').scrollTop")
        record('B-10', '點一站看板再返回：回到原本捲到的位置', abs(back - after) <= 2, f'{after} → {back}')

        await page.evaluate("history.back()"); await page.wait_for_timeout(500)
        await page.evaluate("App.emit('sheet', {kind: 'metro', operator: 'TRTC', line: 'BL'})"); await page.wait_for_timeout(1500)
        nb = await page.evaluate("document.querySelectorAll('#sheet-body .seg-branch').length")
        record('B-7', '沒有分岔的線（板南線）不多一排支線按鈕', nb == 0, nb)
        if DEVICE != 'desktop':
            small = await page.evaluate("[...document.querySelectorAll('#sheet-body .seg-btn')].filter(b => b.getBoundingClientRect().height < 44).length")
            record('B-8', '手機上的支線、方向按鈕高度至少 44px', small == 0, small)
        record('B-0', '沒有 JS 錯誤', not errors, errors[:2])
        await browser.close()
    ok = sum(r['ok'] for r in RESULTS)
    print(f'通過 {ok} 項，失敗 {len(RESULTS) - ok} 項（{DEVICE}）')

asyncio.run(main())
