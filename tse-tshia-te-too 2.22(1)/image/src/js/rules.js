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

  /** 緩衝的文字：正的無條件捨去到分（119 秒＝1 分）；負的寫差多少（無條件進位，−1 秒＝差不到 1 分） */
  R.transferText = function (t) {
    if (!t || t.level === 'unknown') return '轉乘時間無法評估（缺少時刻）';
    if (t.level === 'miss') {
      var late = -t.buffer;
      return '預計趕不上：' + (late < 60 ? '差不到 1 分' : '差 ' + Math.ceil(late / 60) + ' 分');
    }
    var m = Math.floor(t.buffer / 60);
    var head = '轉乘緩衝 ' + (m < 1 ? '不到 1 分' : m + ' 分');
    return head + (t.level === 'roomy' ? '，充裕' : t.level === 'ok' ? '，要留意' : '，很緊迫');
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

  if (typeof module !== 'undefined' && module.exports) module.exports = R;
  else (root.App = root.App || {}).rules = R;
})(typeof window !== 'undefined' ? window : this);
