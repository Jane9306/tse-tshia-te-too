// 規則的測試：node tests/js/test_rules.js（也會在 TZ=America/New_York 下再跑一次，確認不受裝置時區影響）
'use strict';
const assert = require('assert');
const R = require('../../image/src/js/rules.js');

let pass = 0, fail = 0;
function test(name, fn) {
  try { fn(); pass++; console.log('PASS ' + name); } catch (e) { fail++; console.log('FAIL ' + name + '：' + e.message); }
}
const T = (s) => new Date(s).getTime();  // 台灣時間字串 → 毫秒

test('第二節 B：等車、旅程用同一個 now 截到分鐘，加起來等於從現在到抵達', () => {
  // 上線時看到的情況：出發前 3 小時 18 分 + 旅程 22 分，卻顯示「從現在到抵達 3 小時 39 分」
  // 舊算法各自四捨五入：等車 3:17:40（→18）、TDX 旅程 21 分 40 秒（→22）、合計 3:39:20（→39）
  const now = T('2026-12-20T02:30:20+08:00');
  const depart = T('2026-12-20T05:48:00+08:00');
  const arrive = T('2026-12-20T06:10:00+08:00');
  const old = { wait: Math.round((depart - now) / 60000), trip: Math.round(1300 / 60), total: Math.round((depart - now + 1300 * 1000) / 60000) };
  assert.notStrictEqual(old.wait + old.trip, old.total, '舊算法應該重現對不上的情況');
  const s = R.split(now, depart, arrive);
  assert.deepStrictEqual([s.wait, s.trip, s.total], [198, 22, 220]);
  assert.strictEqual(s.wait + s.trip, s.total);
  assert.strictEqual(R.minutesText(s.wait), '3 小時 18 分');
  assert.strictEqual(R.minutesText(s.total), '3 小時 40 分');
});

test('同一分鐘內不同秒數讀到的 now：結果都一樣（卡片、詳情、返回一致）', () => {
  const depart = T('2026-12-20T05:48:00+08:00'), arrive = T('2026-12-20T06:10:00+08:00');
  const a = R.split(T('2026-12-20T02:30:01+08:00'), depart, arrive);
  const b = R.split(T('2026-12-20T02:30:59+08:00'), depart, arrive);
  assert.deepStrictEqual(a, b);
});

test('已過出發時間：departed = true，等車是負的', () => {
  const s = R.split(T('2026-12-20T05:49:10+08:00'), T('2026-12-20T05:48:00+08:00'), T('2026-12-20T06:10:00+08:00'));
  assert.strictEqual(s.departed, true);
  assert.strictEqual(s.wait, -1);
  const on = R.split(T('2026-12-20T05:48:59+08:00'), T('2026-12-20T05:48:00+08:00'), T('2026-12-20T06:10:00+08:00'));
  assert.strictEqual(on.departed, false, '出發那一分鐘內還沒算開走');
});

test('跨日：23:59 查、00:20 出發', () => {
  const s = R.split(T('2026-12-20T23:59:30+08:00'), T('2026-12-21T00:20:00+08:00'), T('2026-12-21T00:41:00+08:00'));
  assert.deepStrictEqual([s.wait, s.trip, s.total], [21, 21, 42]);
});

test('轉乘緩衝：規格的例子（14:32 到、14:35 開、步行 2 分 → 1 分；再晚 2 分 → 差 1 分）', () => {
  const t1 = R.transfer(T('2026-12-20T14:32:00+08:00'), T('2026-12-20T14:35:00+08:00'), 120);
  assert.strictEqual(t1.level, 'tight');
  assert.strictEqual(R.transferText(t1), '轉乘只剩 1 分，很緊迫');
  assert.strictEqual(R.transferShort(t1), '轉乘只剩 1 分');
  assert.strictEqual(R.transferSteps(t1, Date.parse('2026-11-25T14:32:00+08:00'), Date.parse('2026-11-25T14:35:00+08:00')), '14:32 抵達 → 走 2 分 → 14:35 發車');
  const t2 = R.transfer(T('2026-12-20T14:34:00+08:00'), T('2026-12-20T14:35:00+08:00'), 120);
  assert.strictEqual(t2.level, 'miss');
  assert.strictEqual(R.transferText(t2), '預計趕不上，差 1 分');
});

test('轉乘緩衝的邊界：−1、0、119、120、299、300 秒', () => {
  const at = (sec) => R.transfer(0, sec * 1000, 0);
  assert.deepStrictEqual([-1, 0, 119, 120, 299, 300].map((x) => at(x).level), ['miss', 'tight', 'tight', 'ok', 'ok', 'roomy']);
  assert.strictEqual(R.transferText(at(-1)), '預計趕不上，差不到 1 分', '負幾秒不能說成還有 1 分');
  assert.strictEqual(R.transferShort(at(-1)), '預計差不到 1 分');
  assert.strictEqual(R.transferText(at(0)), '沒有緩衝，很緊迫', '剛好 0 秒');
  assert.strictEqual(R.transferText(at(30)), '剩不到 1 分，很緊迫');
  assert.strictEqual(R.transferText(at(119)), '轉乘只剩 1 分，很緊迫');
  assert.strictEqual(R.transferText(at(120)), '轉乘緩衝 2 分，要留意');
  assert.strictEqual(R.transferText(at(299)), '轉乘緩衝 4 分，要留意');
  assert.strictEqual(R.transferText(at(300)), '轉乘緩衝 5 分，較充裕');
  assert.strictEqual(R.tightest([null, at(300), at(119), at(200)]).index, 2, '最緊的一處');
  assert.strictEqual(R.tightest([null, null]), null);
});

test('轉乘緩衝跨日：23:58 到、00:04 開、步行 3 分 → 3 分', () => {
  const t = R.transfer(T('2026-12-20T23:58:00+08:00'), T('2026-12-21T00:04:00+08:00'), 180);
  assert.strictEqual(t.level, 'ok');
  assert.strictEqual(R.transferText(t), '轉乘緩衝 3 分，要留意');
});

test('換車間隔 28 分其中 4 分步行：寫成 4＋24，不會變成 56 分', () => {
  const t = R.transfer(0, 28 * 60000, 4 * 60);
  assert.strictEqual(R.gapText(t), '換車間隔 28 分（步行、進出站 4 分＋等車 24 分）');
  assert.strictEqual(Math.round(t.buffer / 60), 24);
});

test('缺時刻：無法評估', () => {
  assert.strictEqual(R.transfer(null, 1000, 0).level, 'unknown');
  assert.strictEqual(R.transferText(R.transfer(null, 1000, 0)), '轉乘時間無法評估（缺少時刻）');
});

test('台灣時間：不受裝置時區影響（UTC 16:30 = 台灣 00:30 星期一）', () => {
  const p = R.taipei(Date.UTC(2026, 11, 20, 16, 30, 0));
  assert.deepStrictEqual([p.hm, p.wd, p.d], ['00:30', 1, 21]);
});

test('第二節 D：松山新店線免轉乘，中山下車後出站 2 分、走 850 公尺 10 分 → 要寫出來', () => {
  const legs = [
    { mode: 'walk', duration: 300, distance: 350, from: { name: '起點' }, to: { name: '公館' } },
    { mode: 'metro', duration: 1500, from: { name: '公館' }, to: { name: '中山' } },
    { mode: 'station', duration: 120, distance: 0 },
    { mode: 'walk', duration: 600, distance: 850 }
  ];
  assert.deepStrictEqual(R.lastWalk(legs), { stop: '中山', sec: 720, station: 120, walk: 600, m: 850 });
  assert.strictEqual(R.lastWalkText(R.lastWalk(legs), (m) => m + ' 公尺'), '中山下車，出站 2 分後步行 10 分（850 公尺）');
  assert.strictEqual(R.lastWalk([{ mode: 'bus', from: {}, to: { name: '臺北車站' } }, { mode: 'walk', duration: 120, distance: 150 }]), null, '走 2 分不用特別提醒');
  assert.strictEqual(R.lastWalk([{ mode: 'walk', duration: 3000, distance: 4000 }]), null, '全程步行另外處理');
});


// r12：出門時間過了 ≠ 車開走了
test('驗收單 P1：建議出門時間過了、車還沒開，不說「開走了」', () => {
  const t = (hm) => T('2026-12-21T' + hm + ':00+08:00');
  assert.strictEqual(R.departState(t('23:14'), t('23:15'), t('23:18'), false), 'upcoming', '23:14：還沒到出門時間');
  assert.strictEqual(R.departState(t('23:16'), t('23:15'), t('23:18'), false), 'late-start', '23:16：出門時間過了，車 23:18 才開');
  assert.strictEqual(R.departState(t('23:18') + 30000, t('23:15'), t('23:18'), false), 'late-start', '23:18:30：還在開車那一分鐘內');
  assert.strictEqual(R.departState(t('23:19'), t('23:15'), t('23:18'), false), 'scheduled-gone', '23:19：照時刻表已開走（沒有確認）');
  assert.strictEqual(R.departState(t('23:16'), t('23:15'), t('23:18'), true), 'gone', '即時資料確認離站');
  assert.strictEqual(R.departState(t('23:16'), t('23:15'), null, false), 'scheduled-gone', '全程步行：出門時間過了就算');
});
console.log(`通過 ${pass} 項，失敗 ${fail} 項（TZ=${process.env.TZ || '系統預設'}）`);
process.exit(fail ? 1 : 0);
