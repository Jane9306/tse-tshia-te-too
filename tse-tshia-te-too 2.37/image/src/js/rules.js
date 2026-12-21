// 純計算的規則：時間分項、轉乘緩衝、台灣時間的「現在」。
// 瀏覽器和 node 測試（tests/js/test_rules.js）用同一份程式，規則改了測試一起跑。
// 不碰畫面、不呼叫 API；輸入都是毫秒時間戳（Date.getTime()），輸出是數字和文字。
(function (root) {
  'use strict';

  var R = {};
  var MIN = 60000;

  // ---------- 台灣時間 ----------
  var partsFmt = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Taipei', hour12: false, weekday: 'short',
    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
  var WD = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };

  /** 台灣時間的時、分、星期（0 是星期日）：裝置設成別的時區也一樣 */
  R.taipei = function (ms) {
    var p = {};
    partsFmt.formatToParts(new Date(ms)).forEach(function (x) { p[x.type] = x.value; });
    var hh = +p.hour % 24;
    return { y: +p.year, mo: +p.month, d: +p.day, hh: hh, mm: +p.minute, ss: +p.second, wd: WD[p.weekday],
      hm: (hh < 10 ? '0' : '') + hh + ':' + p.minute };
  };

  // ---------- 時間分項：出發前等、旅程、從現在到抵達 ----------
  /** 截到分鐘：畫面上的時間都是 HH:MM，分項都用同樣截過的時間算，加起來才會剛好對得上 */
  R.floorMinute = function (ms) { return Math.floor(ms / MIN) * MIN; };

  /**
   * 用「同一個」現在時間算三個數字（分鐘，整數）：
   *   wait = 出發 − 現在、trip = 抵達 − 出發、total = 抵達 − 現在 = wait + trip（一定相等）
   * departed：這班已經開走（出發時間早於現在這一分鐘）
   */
  R.split = function (nowMs, departMs, arriveMs) {
    var n = R.floorMinute(nowMs), d = R.floorMinute(departMs), a = R.floorMinute(arriveMs);
    return { wait: (d - n) / MIN, trip: (a - d) / MIN, total: (a - n) / MIN, departed: d < n };
  };

  /** 分鐘 → 「1 小時 10 分」「22 分」「0 分」 */
  R.minutesText = function (m) {
    m = Math.round(m);
    if (m < 60) return m + ' 分';
    var h = Math.floor(m / 60), r = m % 60;
    return r ? h + ' 小時 ' + r + ' 分' : h + ' 小時';
  };

  // ---------- 轉乘緩衝 ----------
  /** 門檻（秒）：5 分以上充裕、2–5 分留意、0–2 分緊迫、負的趕不上 */
  R.BUFFER = { roomy: 300, ok: 120 };

  /**
   * 轉乘緩衝（秒）＝ 下一班預計出發 − 前一段預計抵達 − 中間必要的步行、進出站（秒）
   * 等車時間不扣（那就是緩衝本身）；分級用沒有取整的秒數，避免「負幾秒」被說成還有 1 分。
   */
  R.transfer = function (prevArriveMs, nextDepartMs, needSec) {
    if (prevArriveMs == null || nextDepartMs == null || !isFinite(prevArriveMs) || !isFinite(nextDepartMs)) return { level: 'unknown' };
    var gap = (nextDepartMs - prevArriveMs) / 1000;
    var need = Math.max(0, needSec || 0);
    var buffer = gap - need;
    var level = buffer >= R.BUFFER.roomy ? 'roomy' : buffer >= R.BUFFER.ok ? 'ok' : buffer >= 0 ? 'tight' : 'miss';
    return { level: level, buffer: buffer, gap: gap, need: need };
  };

  /**
   * 緩衝的文字（分級用沒取整的秒數）：
   *   5 分以上「轉乘緩衝 N 分，較充裕」；2–未滿 5 分「轉乘緩衝 N 分，要留意」；
   *   0–未滿 2 分「轉乘只剩 N 分，很緊迫」，剛好 0 秒「沒有緩衝」，不到 1 分「剩不到 1 分」；
   *   負的「預計趕不上，差 N 分」（無條件進位，−1 秒＝「預計差不到 1 分」）
   */
  R.transferText = function (t) {
    if (!t || t.level === 'unknown') return '轉乘時間無法評估（缺少時刻）';
    if (t.level === 'miss') {
      var late = -t.buffer;
      return late < 60 ? '預計趕不上，差不到 1 分' : '預計趕不上，差 ' + Math.ceil(late / 60) + ' 分';
    }
    var m = Math.floor(t.buffer / 60);
    if (t.level === 'tight') return (t.buffer === 0 ? '沒有緩衝' : m < 1 ? '剩不到 1 分' : '轉乘只剩 ' + m + ' 分') + '，很緊迫';
    return '轉乘緩衝 ' + m + ' 分，' + (t.level === 'roomy' ? '較充裕' : '要留意');
  };

  /** 很短的說法（卡片、手機摘要用）：「轉乘只剩 1 分」「沒有緩衝」「預計差 1 分」 */
  R.transferShort = function (t) {
    if (!t || t.level === 'unknown') return '轉乘無法評估';
    if (t.level === 'miss') return -t.buffer < 60 ? '預計差不到 1 分' : '預計差 ' + Math.ceil(-t.buffer / 60) + ' 分';
    var m = Math.floor(t.buffer / 60);
    if (t.buffer === 0) return '沒有轉乘緩衝';
    if (m < 1) return '轉乘剩不到 1 分';
    return (t.level === 'roomy' ? '轉乘緩衝 ' : '轉乘只剩 ') + m + ' 分';
  };

  /** 一處轉乘怎麼算的：「14:32 抵達 → 走 2 分 → 14:35 發車」 */
  R.transferSteps = function (t, arriveMs, departMs) {
    if (!t || t.level === 'unknown' || arriveMs == null || departMs == null) return '';
    var a = R.taipei(arriveMs), b = R.taipei(departMs);
    var needM = Math.round((t.need || 0) / 60);
    return a.hm + ' 抵達' + (needM > 0 ? ' → 走 ' + needM + ' 分' : '') + ' → ' + b.hm + ' 發車';
  };

  /** 好幾處轉乘裡最緊的那一處（沒有就回傳 null） */
  R.tightest = function (list) {
    var best = null;
    (list || []).forEach(function (t, i) {
      if (t && t.level !== 'unknown' && (!best || t.buffer < best.t.buffer)) best = { t: t, index: i };
    });
    return best;
  };

  /** 換車間隔怎麼組成：「換車間隔 28 分（步行、進出站 4 分＋等車 24 分）」—— 不會把兩者再加一次 */
  R.gapText = function (t) {
    if (!t || t.level === 'unknown' || t.gap == null) return '';
    var gapM = Math.round(t.gap / 60), needM = Math.round(t.need / 60);
    if (needM <= 0 || t.buffer < 0) return '換車間隔 ' + gapM + ' 分';
    return '換車間隔 ' + gapM + ' 分（步行、進出站 ' + needM + ' 分＋等車 ' + Math.max(0, gapM - needM) + ' 分）';
  };

  // ---------- 下車後還要走多遠 ----------
  var QUIET = { walk: 1, station: 1, wait: 1 };
  /**
   * 最後一次下車之後的步行（含出站）：{ stop, sec, m }；太短（5 分鐘內、400 公尺內）回傳 null。
   * 「免轉乘」的方案要寫清楚在哪裡下車、還要走多久，不讓人以為車子直接開到目的地。
   */
  R.lastWalk = function (legs) {
    var last = -1;
    legs.forEach(function (l, i) { if (!QUIET[l.mode]) last = i; });
    if (last < 0) return null;
    var after = legs.slice(last + 1).filter(function (l) { return l.mode === 'walk' || l.mode === 'station'; });
    var sec = after.reduce(function (a, l) { return a + (l.duration || 0); }, 0);
    var station = after.filter(function (l) { return l.mode === 'station'; }).reduce(function (a, l) { return a + (l.duration || 0); }, 0);
    var m = after.reduce(function (a, l) { return a + (l.distance || 0); }, 0);
    if (sec < 300 && m < 400) return null;
    return { stop: legs[last].to && legs[last].to.name || '終點站', sec: sec, station: station, walk: sec - station, m: m };
  };
  /** 「中山下車，出站 2 分後步行 10 分（850 公尺）」 */
  R.lastWalkText = function (w, dist) {
    if (!w) return null;
    var walk = Math.max(1, Math.round(w.walk / 60)), d = w.m && dist ? '（' + dist(w.m) + '）' : '';
    return w.station >= 60 ? w.stop + '下車，出站 ' + Math.round(w.station / 60) + ' 分後步行 ' + walk + ' 分' + d
      : w.stop + '下車後步行 ' + walk + ' 分' + d;
  };

  /**
   * 這班車現在是什麼狀況（驗收單 P1「提早宣告開走」）。分清楚三種，不把「出門時間過了」說成「車開走了」：
   *   'upcoming'：還沒到建議出門時間
   *   'late-start'：建議出門時間過了，但第一班車還沒開（在路上的話可能還趕得上；不知道你人在哪，不下結論）
   *   'scheduled-gone'：照時刻表第一班車已經開了 1 分鐘以上（沒有即時資料確認）
   *   'gone'：即時資料確認已經離站
   * leaveMs：建議出門時間；boardMs：第一班車開車時間（沒有搭車傳 null）；confirmed：即時資料確認已離站
   */
  R.departState = function (nowMs, leaveMs, boardMs, confirmed) {
    if (confirmed) return 'gone';
    if (boardMs != null && nowMs >= boardMs + MIN) return 'scheduled-gone';
    if (leaveMs != null && R.floorMinute(nowMs) > R.floorMinute(leaveMs)) return boardMs == null ? 'scheduled-gone' : 'late-start';
    return 'upcoming';
  };

  if (typeof module !== 'undefined' && module.exports) module.exports = R;
  else (root.App = root.App || {}).rules = R;
})(typeof window !== 'undefined' ? window : this);
