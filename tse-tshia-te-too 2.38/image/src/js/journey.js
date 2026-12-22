// 路線規劃：結果清單（像 DB Navigator：大字時間、色帶、轉乘次數）、行程詳細（時間軸）、大家常這樣走、儲存的行程
// 後端：api/journeys.php（TDX 旅運規劃）、api/trip_choice.php（記下大家選了哪個方案）
(function (App) {
  'use strict';

  var S = { query: null, res: null, selected: null, busy: false, askedAt: 0, listScroll: 0, sort: 'default' };
  var canHover = window.matchMedia('(hover: hover) and (pointer: fine)');
  var layer = null;
  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }
  var M = App.modes;
  var F = App.fmt;

  function isRide(l) { return !M.isQuiet(l.mode); }

  // ---------- 地圖：畫出整趟行程 ----------
  var focused = null;  // 點了行程的某一段：地圖上強調那一段，其他段變淡
  function alpha(hex, a) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return hex;
    var n = parseInt(m[1], 16);
    return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
  }
  function styleLeg(f) {
    var stop = f.get('stop');
    if (stop) {  // 強調的那一段：沿途站（小圓點）、上下車站（大圓點＋站名）
      var c0 = M.legColor(focused || {});
      return new ol.style.Style({
        image: new ol.style.Circle({ radius: stop.end ? 7 : 4, fill: new ol.style.Fill({ color: '#FFFFFF' }), stroke: new ol.style.Stroke({ color: c0, width: stop.end ? 3 : 2 }) }),
        text: stop.end ? new ol.style.Text({ text: stop.name, offsetY: -16, font: '700 13px system-ui, sans-serif', fill: new ol.style.Fill({ color: '#13202B' }),
          stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 4 }) }) : undefined,
        zIndex: stop.end ? 30 : 20
      });
    }
    var leg = f.get('leg');
    if (!leg) return null;
    var dim = focused && leg !== focused;
    if (leg.mode === 'walk' || leg.mode === 'station' || leg.mode === 'wait') {
      return new ol.style.Style({ stroke: new ol.style.Stroke({ color: dim ? 'rgba(122,139,147,.35)' : '#7A8B93', width: leg === focused ? 6 : 4, lineDash: [2, 8], lineCap: 'round' }) });
    }
    var c = M.legColor(leg);
    var w = leg === focused ? 7 : 5;
    if (f.get('approx')) return new ol.style.Style({ stroke: new ol.style.Stroke({ color: dim ? alpha(c, 0.35) : c, width: 3, lineDash: [10, 8], lineCap: 'round' }) });
    return [new ol.style.Style({ stroke: new ol.style.Stroke({ color: dim ? 'rgba(255,255,255,.4)' : '#FFFFFF', width: w + 4, lineCap: 'round', lineJoin: 'round' }) }),
      new ol.style.Style({ stroke: new ol.style.Stroke({ color: dim ? alpha(c, 0.35) : c, width: w, lineCap: 'round', lineJoin: 'round' }) })];
  }

  var shown = null;
  function drawJourney(j, keepView, preview) {
    if (!layer) layer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), style: styleLeg, zIndex: 22 }));
    if (j !== shown) focused = null;
    shown = j;
    var src = layer.getSource();
    src.clear();
    var pts = [];
    (j ? j.legs : []).forEach(function (leg) {
      var g = leg.geometry || [], approx = false;
      // 沒有沿路形狀（尚無完整路線）：先畫上下車站之間的直線（較細、虛線），不要整段不見
      if (g.length < 2 && leg.from && leg.to && leg.from.lat != null && leg.to.lat != null) { g = [[leg.from.lon, leg.from.lat], [leg.to.lon, leg.to.lat]]; approx = true; }
      if (g.length < 2) return;
      src.addFeature(new ol.Feature({ geometry: new ol.geom.LineString(g.map(function (p) { return App.map.proj(p[0], p[1]); })), leg: leg, approx: approx }));
      pts = pts.concat(g);
    });
    if (pts.length && !keepView) App.map.fitPoints(pts);
    if (!preview && j && !j._shaped && !(j.source === 'walk' && j.legs[0] && j.legs[0].shaped)) shapeJourney(j);  // 步行路線本來就沿著路；預覽不另外查形狀
    // 行程模式（03）：跟這趟無關的車淡成小點；「看全程」（02）有行程才出現
    var onSearch = !App.state || App.state.tab === 'search';
    if (App.live && App.live.setFocus) App.live.setFocus(j && onSearch ? j.legs : null);
    if (App.map.setTripFit) App.map.setTripFit(j && onSearch ? function () { fitJourney(shown); } : null);
  }

  /** 這個方案在地圖上的所有點（路線形狀＋每一段的起訖） */
  function journeyPoints(j) {
    var pts = [];
    (j ? j.legs : []).forEach(function (l) {
      (l.geometry || []).forEach(function (p) { if (p && isFinite(p[0]) && isFinite(p[1])) pts.push(p); });
      if (l.from && l.from.lat != null) pts.push([l.from.lon, l.from.lat]);
      if (l.to && l.to.lat != null) pts.push([l.to.lon, l.to.lat]);
    });
    return pts;
  }
  /**
   * 看全程（02）：完整的起點、步行、搭乘、轉乘、目的地。不重查、不換方案、不清圖層。
   * 手機先把擋路的面板降到最低，等面板動完、看得到的範圍確定了再縮放一次；導航中只暫停跟隨（導航、提醒繼續）。
   */
  function fitJourney(j) {
    var pts = journeyPoints(j);
    if (!pts.length) return;
    if (App.navi && App.navi.isOn && App.navi.isOn() && App.navi.pauseFollow) App.navi.pauseFollow();
    if (App.sheet && !App.sheet.isWide() && !MP && App.sheet.current() !== 'peek') {
      App.sheet.snap('peek');
      setTimeout(function () { App.map.fitPoints(pts); }, 380);
    } else {
      App.map.fitPoints(pts);
    }
  }
  /** 搭車的每一段都有沿路的形狀嗎？沒有的話地圖只能畫上下車站之間的直線 */
  function hasFullShape(j) {
    return j.legs.filter(function (l) { return isRide(l); }).every(function (l) { return l.geometry && l.geometry.length > 2; });
  }
  /** 選定行程的起訖、上下車站名稱在畫面上佔的位置：車子的標籤要讓開（03，live.js 用） */
  function labelBoxes() {
    var map = App.map.ol;
    if (!shown || !map || !map.getPixelFromCoordinate) return [];
    var out = [];
    shown.legs.forEach(function (l) {
      if (!isRide(l)) return;
      [l.from, l.to].forEach(function (p) {
        if (!p || p.lat == null) return;
        var px = map.getPixelFromCoordinate(App.map.proj(p.lon, p.lat));
        if (px) out.push([px[0] - 16, px[1] - 18, px[0] + 16 + Math.min(120, (p.name || '').length * 13), px[1] + 18]);
      });
    });
    return out;
  }

  /** 每一段換成沿著道路、軌道的形狀（後端算，算好再重畫一次） */
  function shapeJourney(j) {
    j._shaped = true;
    var legs = j.legs.map(function (l) {
      if (l.mode === 'wait' || l.mode === 'station' || l.from.lat == null || l.to.lat == null) return null;
      return { mode: l.mode, line: l.line, from: { lat: l.from.lat, lon: l.from.lon }, to: { lat: l.to.lat, lon: l.to.lon },
        via: (l.via || []).filter(function (v) { return v.lat != null; }).map(function (v) { return { lat: v.lat, lon: v.lon }; }) };
    });
    App.api('journey_shapes.php', { legs: legs.map(function (l) { return l || { mode: 'skip' }; }) }, { method: 'POST', timeout: 60000 }).then(function (res) {
      res.shapes.forEach(function (g, i) { if (g && g.length >= 2 && legs[i]) j.legs[i].geometry = g; });
      if (shown === j) drawJourney(j, true);
    }, function () { j._shaped = false; });
  }

  // ---------- 小元件 ----------
  function ribbon(legs) {
    legs = legs.filter(function (l) { return l.mode !== 'wait'; });
    var secs = legs.map(function (l) { return Math.max(60, l.duration || F.secondsBetween(l.from.time, l.to.time) || 60); });
    var total = secs.reduce(function (a, b) { return a + b; }, 0) || 1;
    return h('div', { class: 'ribbon', role: 'img', 'aria-label': legs.map(function (l) { return M.legTitle(l); }).join('、') }, legs.map(function (l, i) {
      var share = secs[i] / total * 100;
      if (!isRide(l)) return h('span', { class: 'ribbon-walk', style: { flexGrow: share } });
      var c = M.chipBg(M.legColor(l)), ink = M.textOn(c);
      return h('span', { class: 'ribbon-ride', style: { flexGrow: share, background: c, color: ink } }, [
        share > 10 && App.vehicles.isVehicle(l.mode) ? App.vehicles.glyph(l.mode, ink, c, 9, true) : null,  // 正面圖示（跟車站、路線頁一樣）
        share > 22 ? h('span', { class: 'ribbon-label' }, M.legTitle(l)) : null
      ]);
    }));
  }

  function lineChip(l) {
    var c = M.chipBg(M.legColor(l)), ink = M.textOn(c);
    return h('span', { class: 'line-chip', style: { background: c, color: ink } }, [
      App.vehicles.isVehicle(l.mode) ? App.vehicles.glyph(l.mode, ink, c, 12, true) : h('span', { class: 'line-glyph', 'aria-hidden': 'true' }, M.info(l.mode).glyph),
      M.legTitle(l)
    ]);
  }

  function rtTime(iso, delay) {
    if (delay == null || !iso) return h('span', { class: 'rt-time' });
    return h('span', { class: 'rt-time ' + (delay > 0 ? 'is-late' : 'is-ok') }, F.time(new Date(new Date(iso).getTime() + delay * 60000).toISOString()));
  }

  /**
   * 比較方案的標籤：最早抵達、最快、少轉乘、少步行、低票價。
   * 只有「真的比別人好」才標（全部一樣就不標）；票價不知道的不參加比較，不當成 0 元。
   */
  function badges(js) {
    var out = {};
    if (js.length < 2) return out;
    function add(j, t) { if (j) (out[j.id] = out[j.id] || []).push(t); }
    function best(list, f, label) {
      list = list.filter(function (j) { return f(j) != null; });
      if (list.length < 2) return;
      var vals = list.map(f), min = Math.min.apply(null, vals), max = Math.max.apply(null, vals);
      if (min === max) return;
      add(list[vals.indexOf(min)], label);
    }
    best(js, function (j) { return j.arrive ? new Date(j.arrive).getTime() : null; }, '最早抵達');
    best(js, function (j) { return tripMin(j); }, '車程最短');
    best(js, function (j) { return j.transfers; }, '少轉乘');
    best(js, function (j) { return j.walk_m == null ? null : Math.round(j.walk_m / 50); }, '少步行');  // 差不到 50 公尺不算
    // 票價：只比「完整知道」的；有方案票價不明或只知道一部分，就寫「已知票價最低」
    var known = js.filter(function (j) { return j.fare != null && !j.fare_partial; });
    best(known, function (j) { return j.fare; }, known.length === js.length ? '票價最低' : '已知票價最低');
    return out;
  }

  /**
   * 時間分項（分鐘）：用「同一個現在時間」、截到分鐘的出發、抵達時間算（App.rules.split）
   * 現在出發：基準是現在（每分鐘更新一次畫面）；指定出發：基準是指定的時間；指定抵達：不算等車
   */
  function refNow() {
    if (S.query && S.query.timeMode === 'depart') return new Date(S.query.when).getTime();
    return Date.now();
  }
  function timing(j) {
    if (!j.depart || !j.arrive) return null;
    return App.rules.split(refNow(), new Date(j.depart).getTime(), new Date(j.arrive).getTime());
  }
  /** 旅程（車程）分鐘：出發到抵達，用畫面上顯示的分鐘算，和卡片上的時間對得起來 */
  function tripMin(j) {
    if (!j.depart || !j.arrive) return j.duration == null ? null : Math.round(j.duration / 60);
    return App.rules.split(0, new Date(j.depart).getTime(), new Date(j.arrive).getTime()).trip;
  }
  function waitBefore(j) {  // 秒（給分享、別的檔案用）
    var t = timing(j);
    return !t || S.query && S.query.timeMode === 'arrive' ? 0 : Math.max(0, t.wait * 60);
  }
  var LONG_WAIT_MIN = 15;  // 超過 15 分鐘才另外寫出「幾分後出發」
  /** 第一班車：{ time（毫秒）, leg, confirmed（即時資料確認已離站）} */
  function firstBoard(j) {
    // 第一班「車」：YouBike 隨時能借，不算（不然會寫成「15:59 這班應該已經開了」）
    var l = (j.legs || []).filter(function (x) { return isRide(x) && x.mode !== 'bike'; })[0];
    if (!l || !l.from.time) return null;
    var rt = l.realtime || {};
    return { time: new Date(l.from.time).getTime(), leg: l, confirmed: rt.status === 'departed' || rt.departed === true };
  }
  /** 出門時間過了／照時刻表開走了／確認離站（App.rules.departState） */
  function departState(j) {
    var b = firstBoard(j);
    return App.rules.departState(refNow(), j.depart ? new Date(j.depart).getTime() : null, b ? b.time : null, b ? b.confirmed : false);
  }
  function waitLine(j) {
    var t = timing(j);
    if (!t || (S.query && S.query.timeMode === 'arrive')) return null;
    var base = S.query && S.query.timeMode === 'depart' ? '指定時間' : '現在';
    if (base === '現在') {
      var st = departState(j), b = firstBoard(j);
      if (st === 'gone') return h('span', { class: 'jc-wait is-gone js-rel', 'data-id': j.id }, '這班已經開走了');
      if (st === 'scheduled-gone') return h('span', { class: 'jc-wait is-gone js-rel', 'data-id': j.id }, b ? '照時刻表 ' + F.time(b.leg.from.time) + ' 這班應該已經開了' : '建議出門時間已過');
      if (st === 'late-start') return h('span', { class: 'jc-wait is-late js-rel', 'data-id': j.id }, '建議出門時間已過・' + F.time(b.leg.from.time) + ' 開車');
    }
    if (t.wait < LONG_WAIT_MIN) return null;
    return h('span', { class: 'jc-wait js-rel', 'data-id': j.id }, App.rules.minutesText(t.wait) + '後出發・從' + base + '算起 ' + App.rules.minutesText(t.total) + '後抵達');
  }

  /** 免轉乘、但下車後還要走一段：摘要直接說清楚，不讓人以為車子直接開到目的地 */
  function walkNote(j) {
    return App.rules.lastWalkText(App.rules.lastWalk(j.legs), F.distance);
  }
  function transferLabel(j) { return j.transfers ? '轉乘 ' + j.transfers + ' 次' : '免轉乘'; }

  /** 搭乘的路線用文字串起來：「278 → BL 板南線」（色帶以外再寫一次，看得清楚也方便讀螢幕） */
  function pathText(legs) {
    var rides = legs.filter(isRide).map(function (l) { return M.legTitle(l); });
    return rides.length ? rides.join(' → ') : '全程步行';
  }

  // ---------- 查詢 ----------
  function params(q, when) {
    var p = { from: q.from.lat + ',' + q.from.lon, to: q.to.lat + ',' + q.to.lon, count: 5,
      modes: (q.options.modes || []).join(','), bike_start: q.options.bikeStart ? 1 : 0, bike_end: q.options.bikeEnd ? 1 : 0,
      bike: q.options.bikeStart || q.options.bikeEnd ? 1 : 0, min_transfer: q.options.minTransfer || 0,
      travel: q.options.travel === 'walk' ? 'walk' : 'transit', from_name: q.from.name || '', to_name: q.to.name || '' };
    if (when) p.when = when;
    else if (q.timeMode !== 'now') p.when = q.when;
    if (q.timeMode === 'arrive' && !when) p.arrive = 1;
    return p;
  }

  /** 失敗的種類分清楚：額度、連線、真的找不到 */
  function failText(err) {
    if (err.status === 429 || /額度/.test(err.message)) return { title: '查詢太頻繁', text: '交通資料的查詢額度暫時用完，大約一分鐘後再試。', retry: true };
    if (!err.status || err.status >= 500 || /連不上|太久沒回應/.test(err.message)) return { title: '交通資料服務暫時連不上', text: err.message, retry: true };
    if (err.status === 404) return { title: '找不到路線', text: err.message, retry: false };
    return { title: '路線規劃失敗', text: err.message, retry: true };
  }

  function search(q) {
    S.query = q;
    S.res = null;
    S.selected = null;
    S.listScroll = 0;
    S.askedAt = q.timeMode === 'now' ? Date.now() : new Date(q.when).getTime();
    App.search.setBusy(true);
    $('#search-error').prop('hidden', true);
    App.search.summary = q;
    App.search.render();
    // 規劃中畫面：照伺服器回報的實際步驟打勾；下面留著骨架（和方案卡片差不多大，結果出來畫面不會跳）
    var run = planRun(q);
    $('#journey-results').empty().append(run.el, h('div', { class: 'skeleton-list', 'aria-hidden': 'true' }, [0, 1, 2].map(function () {
      return h('div', { class: 'skeleton-card' }, [h('i', { class: 'sk-line is-wide' }), h('i', { class: 'sk-bar' }), h('i', { class: 'sk-line' })]);
    })));
    announce('正在規劃路線');
    App.map.setMarkers({ from: q.from, to: q.to });
    if (App.map.planning && q.options.travel !== 'walk') {
      App.map.planning(q.from, q.to);
      if (App.map.fitPoints) App.map.fitPoints([[q.from.lon, q.from.lat], [q.to.lon, q.to.lat]]);  // 起訖點都看得到（手機面板擋住的部分已經扣掉）
    }
    var signal = { onabort: null, abort: function () { if (this.onabort) this.onabort(); } };
    run.onCancel = function () { signal.abort(); };
    App.api('journeys.php', $.extend(params(q), { progress: run.token }), { timeout: 90000, signal: signal }).then(function (res) {
      run.stop();
      if (S.query !== q) return;
      S.res = res;
      S.res.custom = res.custom || [];
      S.sort = 'default';
      renderList();
      // 手機返回鍵：所有方案 → 搜尋首頁（起訖點保留，不會直接離開網站）
      App.nav.push('results', function () { backToSearch(); });
      announce(res.walk_only ? '步行路線準備好了' : res.journeys.length ? '找到 ' + res.journeys.length + ' 個大眾運輸方案' : '這個時間找不到可以搭的方案');
    }, function (err) {
      run.stop();
      if (S.query !== q) return;
      if (err.aborted) {  // 自己按了取消
        $('#journey-results').empty().append(h('div', { class: 'empty card' }, [h('p', null, h('b', null, '已取消規劃')),
          h('button', { type: 'button', class: 'pop-btn retry-btn', onclick: function () { search(q); } }, '再查一次')]));
        announce('已取消規劃');
        return;
      }
      var f = failText(err);
      $('#journey-results').empty().append(h('div', { class: 'empty card', role: 'alert' }, [
        h('p', null, h('b', null, f.title)), h('p', { class: 'muted' }, f.text),
        f.retry ? h('button', { type: 'button', class: 'pop-btn retry-btn', onclick: function () { search(q); } }, '再試一次') : null]));
      announce(f.title);
    }).then(function () { App.search.setBusy(false); });
  }

  /**
   * 「規劃中」：起訖點＋一行一行的步驟（查詢方案 → 檢查轉乘 → 即時動態 → 票價 → 整理結果）。
   * 步驟是伺服器真的做到哪裡（plan_progress.php 輪詢），不是假的計時動畫；超過 10 秒說明在等交通資料，可以取消。
   */
  var RUN_STEPS = [['query', '查詢大眾運輸方案'], ['check', '檢查轉乘接不接得上'], ['live', '加上即時動態'], ['fare', '計算票價'], ['extra', '整理結果']];
  var STAGE_AT = { start: 0, query: 0, more: 0, check: 1, live: 2, fare: 3, extra: 4 };
  function planRun(q) {
    var token = '';
    for (var i = 0; i < 16; i++) token += '0123456789abcdef'[Math.floor(Math.random() * 16)];
    if (window.crypto && crypto.getRandomValues) token = Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(8)), function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
    var walk = q.options && q.options.travel === 'walk';
    var steps = walk ? [['walk', '計算步行路線']] : RUN_STEPS;
    var items = steps.map(function (st) {
      return h('li', { class: 'pr-step', 'data-stage': st[0] }, [h('span', { class: 'pr-mark', 'aria-hidden': 'true' }), h('span', { class: 'pr-name' }, st[1])]);
    });
    var slow = h('p', { class: 'pr-slow', hidden: true });
    var cancel = h('button', { type: 'button', class: 'link-btn pr-cancel', onclick: function () { if (api.onCancel) api.onCancel(); } }, '取消');
    var el = h('section', { class: 'plan-run card', 'aria-label': '規劃中' }, [
      h('div', { class: 'pr-route' }, [h('span', { class: 'pr-end is-from' }, q.from.name || '出發地'), h('span', { class: 'pr-track', 'aria-hidden': 'true' }, h('i')),
        h('span', { class: 'pr-end is-to' }, q.to.name || '目的地')]),
      h('ol', { class: 'pr-steps', role: 'list' }, items), h('div', { class: 'pr-foot' }, [slow, cancel])]);
    var clock = window.performance && performance.now ? function () { return performance.now(); } : Date.now;  // 經過時間用單調時鐘（不受改系統時間影響）
    var started = clock(), at = 0, timer = null, stopped = false, last = {};
    function show(idx, detail) {
      at = Math.max(at, idx);
      items.forEach(function (li, i) {
        li.className = 'pr-step' + (i < at ? ' is-done' : i === at ? ' is-now' : '');
        if (i === at) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
      });
    }
    function tick() {
      if (stopped) return;
      var sec = Math.round((clock() - started) / 1000);
      if (sec >= 10) {
        slow.hidden = false;
        slow.textContent = '還在等交通資料（' + sec + ' 秒）';
      }
      if (walk) { timer = setTimeout(tick, 1000); return; }
      App.api('plan_progress.php', { token: token }, { timeout: 4000 }).then(function (p) {
        if (stopped || !p || !p.stage) return;
        if (p.stage === last.stage && p.detail === last.detail) return;
        last = p;
        show(STAGE_AT[p.stage] != null ? STAGE_AT[p.stage] : at, p.detail);
      }, function () {}).then(function () { if (!stopped) timer = setTimeout(tick, 700); });
    }
    show(0, '');
    timer = setTimeout(tick, 400);
    var api = { el: el, token: token, onCancel: null,
      stop: function () { stopped = true; clearTimeout(timer); if (App.map.planning) App.map.planning(null); } };
    return api;
  }

  function more(dir) {
    var js = S.res.journeys;
    if (!js.length) return;
    var when = dir === 'later' ? F.addMinutes(js[js.length - 1].depart, 1) : F.addMinutes(js[0].depart, -40);
    var q = S.query;
    var btn = $('.page-btn[data-dir="' + dir + '"]').prop('disabled', true).text('查詢中…');
    App.api('journeys.php', $.extend(params(q, when), { arrive: 0 }), { timeout: 90000 }).then(function (res) {
      if (S.query !== q) return;
      var seen = {};
      S.res.journeys = S.res.journeys.concat(res.journeys).filter(function (j) { if (seen[j.id]) return false; seen[j.id] = 1; return true; })
        .sort(function (a, b) { return (a.depart || '') < (b.depart || '') ? -1 : 1; });
      renderList();
    }, function () { btn.prop('disabled', false).text('再試一次'); });
  }

  // ---------- 結果清單 ----------
  /** 最後一次下車後還要走多遠（含出站）：{ stop, m, sec }；沒搭車或不到 100 公尺回傳 null */
  function lastWalkInfo(legs) {
    var last = -1;
    legs.forEach(function (l, i) { if (isRide(l)) last = i; });
    if (last < 0) return null;
    var m = 0, sec = 0;
    legs.slice(last + 1).forEach(function (l) { if (l.mode === 'walk' || l.mode === 'station') { m += l.distance || 0; sec += l.duration || 0; } });
    return m >= 100 ? { stop: legs[last].to.name, m: m, sec: sec } : null;
  }
  /** 最緊的一次轉乘（04）：{ t, at }；免轉乘、自訂路線（等車是估的）不算 */
  function riskOf(j) {
    if (j.source === 'custom' || !j.transfers) return null;
    var list = transfers(j.legs), best = App.rules.tightest(list);
    return best ? { t: best.t, at: j.legs[best.index].from.name } : null;
  }
  /** 「08:10 公館 搭 307 往板橋 → 板南線」 */
  function boardText(j) {
    var rides = j.legs.filter(isRide), first = rides[0];
    if (!first) return '全程步行';
    var names = rides.map(function (l, i) { return M.legTitle(l) + (i === 0 && l.headsign && l.mode !== 'bike' ? ' 往' + l.headsign : ''); });
    return F.time(first.from.time) + ' ' + (first.from.name || '起點') + (first.mode === 'bike' ? ' 借 YouBike' + (names.length > 1 ? ' → ' + names.slice(1).join(' → ') : '') : ' 搭 ' + names.join(' → '));
  }

  function card(j, tags) {
    var rides = j.legs.filter(isRide);
    var first = rides[0];
    var late = rides.some(function (l) { return l.realtime && l.realtime.delay > 0; });
    var tagList = (tags || []).slice();
    if (j.popular) tagList.unshift('常有人選');
    var tm = timing(j), lw = lastWalkInfo(j.legs), risk = riskOf(j);
    var gone = tm && (!S.query || S.query.timeMode === 'now') && /gone/.test(departState(j));  // 出門時間過了但車還沒開：不淡掉
    var riskText = risk && risk.t.level !== 'roomy' ? risk.at + '・' + App.rules.transferShort(risk.t) : '';
    var lwText = lw ? (lw.stop ? lw.stop + '下車後' : '下車後') + '走 ' + F.distance(lw.m) + '（' + Math.max(1, Math.round(lw.sec / 60)) + ' 分）' : '';
    var btn = h('button', { type: 'button', class: 'journey-card jc2' + (S.selected === j.id ? ' is-selected' : '') + (gone ? ' is-gone' : ''), 'data-id': j.id, onclick: function () { openDetail(j); },
      'aria-label': F.time(j.depart) + ' 出發，' + F.time(j.arrive) + ' 抵達，' + (walkOnly(j) ? '全程步行 ' + App.rules.minutesText(tripMin(j)) : '車程 ' + App.rules.minutesText(tripMin(j)) + '，' + fareText(j) + '，' + boardText(j) + '，' + transferLabel(j))
        + (j.walk_m > 0 ? '，共走 ' + F.distance(j.walk_m) : '') + (lwText ? '，' + lwText : '') + (riskText ? '，' + riskText : '') + (tagList.length ? '，' + tagList.join('、') : '') }, [
      h('span', { class: 'jc-row1' }, [
        h('span', { class: 'jc-times' }, [
          h('span', { class: 'jc-time' }, [h('b', null, F.time(j.depart)), rtTime(j.depart, first && first.realtime && first.realtime.delay)]),
          h('span', { class: 'jc-arrow-wrap', 'aria-hidden': 'true', html: '<svg class="jc-arrow" viewBox="0 0 20 10"><path d="M1 5h17M14 1l4 4-4 4"/></svg>' }),
          h('span', { class: 'jc-time' }, [h('b', null, F.time(j.arrive)), rtTime(j.arrive, rides.length && rides[rides.length - 1].realtime && rides[rides.length - 1].realtime.delay)])]),
        h('span', { class: 'jc-sum' }, [h('b', { class: 'jc-duration' }, App.rules.minutesText(tripMin(j))),
          walkOnly(j) ? null : h('span', { class: 'jc-fare' + (j.fare == null ? ' is-unknown' : ''), title: j.fare == null || j.fare_partial || hasBike(j) ? fareHelp(j) : '' }, fareText(j))])
      ]),
      ribbon(j.legs),
      walkOnly(j) ? null : h('span', { class: 'jc-row3' }, [h('span', { class: 'jc-path' }, boardText(j)), h('span', { class: 'jc-transfers' }, transferLabel(j))]),
      h('span', { class: 'jc-row4' }, [
        j.walk_m > 0 ? h('span', { class: 'jc-walk' }, '共走 ' + F.distance(j.walk_m)) : null,
        lwText ? h('span', { class: 'jc-lastwalk' }, lwText) : null,
        riskText ? h('span', { class: 'jc-risk is-' + risk.t.level }, riskText) : null,
        late ? h('span', { class: 'tag is-late' }, '有誤點') : null
      ].concat(tagList.map(function (t) {
        return h('span', { class: 'tag' + (t === '常有人選' ? ' is-popular' : t === '估計時間' ? ' is-estimate' : '') }, t);
      }))),
      waitLine(j)
    ]);
    // 01 電腦：滑鼠停約 150 毫秒、或用鍵盤移到方案上，地圖先預覽；移開、Esc 恢復原本選的；點了才選定
    if (canHover.matches) {
      btn.addEventListener('mouseenter', function () { hoverPreview(j); });
      btn.addEventListener('mouseleave', function () { hoverEnd(); });
    }
    btn.addEventListener('focus', function () { if (!canHover.matches || btn.matches(':focus-visible')) hoverPreview(j, true); });
    btn.addEventListener('blur', function () { hoverEnd(); });
    return btn;
  }
  /** 手機：卡片旁邊獨立的「預覽」按鈕（不和打開詳情的卡片巢狀） */
  function previewButton(j) {
    return h('button', { type: 'button', class: 'jc-preview', 'aria-label': '在地圖上預覽 ' + F.time(j.depart) + ' 出發的方案', onclick: function (e) { e.stopPropagation(); mobilePreview(j); } },
      [App.icon('M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z'), h('span', null, '預覽')]);
  }
  function cardItem(j, tags, sep) {
    return h('li', { class: 'jc-item' }, [sep || null, h('div', { class: 'jc-wrap' }, [card(j, tags), previewButton(j)])]);
  }

  // ---------- 01 預覽：電腦滑鼠停留／鍵盤焦點、手機「預覽」按鈕 ----------
  var hover = { timer: null, end: null, j: null, keep: false };
  function hoverPreview(j, now) {
    clearTimeout(hover.end);
    clearTimeout(hover.timer);
    hover.timer = setTimeout(function () { setPreview(j); }, now ? 0 : 150);  // 快速滑過好幾張：只預覽最後停下來的那張
  }
  function hoverEnd() {
    clearTimeout(hover.timer);
    clearTimeout(hover.end);
    hover.end = setTimeout(function () { if (!hover.keep) setPreview(null); }, 140);  // 移到「看預覽全程」時不要馬上消失
  }
  /** j = 要預覽的方案；null = 結束預覽，畫回已選的方案（不改已選、清單位置、歷史紀錄、導航、匿名統計） */
  function setPreview(j) {
    if (!S.res || $('#journey-results .detail').length || MP) j = null;
    var sel = selectedJourney();
    if (j && j === sel && !hover.j) return;
    if (j === hover.j) return;
    hover.j = j;
    if (j) { drawJourney(j, true, true); previewPill(j); }
    else { hidePill(); if (sel && shown !== sel && S.res) drawJourney(sel, true); }
  }
  function routeInView(j) {
    var map = App.map.ol;
    if (!map || !map.getSize || !map.getSize()) return true;
    var size = map.getSize(), pad = map.getView().padding || [0, 0, 0, 0];
    return journeyPoints(j).every(function (p) {
      var px = map.getPixelFromCoordinate(App.map.proj(p[0], p[1]));
      return px && px[0] >= pad[3] && px[0] <= size[0] - pad[1] && px[1] >= pad[0] && px[1] <= size[1] - pad[2];
    });
  }
  function previewPill(j) {
    var wrap = document.querySelector('.map-wrap');
    if (!wrap) return;
    var pill = document.getElementById('preview-pill');
    if (!pill) {
      pill = h('div', { id: 'preview-pill', class: 'preview-pill glass', role: 'status', 'aria-live': 'polite' });
      pill.addEventListener('mouseenter', function () { hover.keep = true; clearTimeout(hover.end); });
      pill.addEventListener('mouseleave', function () { hover.keep = false; hoverEnd(); });
      wrap.appendChild(pill);
    }
    var inView = routeInView(j);
    $(pill).empty().append(h('b', { class: 'pp-tag' }, '預覽中'),
      h('span', { class: 'pp-main' }, F.time(j.depart) + ' → ' + F.time(j.arrive) + '・' + pathText(j.legs)),
      inView ? null : h('button', { type: 'button', class: 'pop-btn', onclick: function () { fitJourney(j); } }, '看預覽全程'),
      hasFullShape(j) ? null : h('span', { class: 'pp-noshape' }, '尚無完整路線，先畫上下車站之間的直線'),
      h('span', { class: 'pp-hint' }, '點方案才會選定・Esc 取消'));
    pill.hidden = false;
  }
  function hidePill() { var p = document.getElementById('preview-pill'); if (p) p.hidden = true; hover.keep = false; }

  /** 手機預覽：面板降到最低、露出地圖和精簡摘要；上一個、下一個、看詳情、關閉預覽；關掉回到原本的面板高度、方案、捲動、地圖視野 */
  var MP = null;
  function previewList() { return S.res ? sorted(S.res.journeys).concat(S.res.custom || []) : []; }
  function mobilePreview(j) {
    var list = previewList(), i = list.indexOf(j);
    if (i < 0) return;
    if (MP) { MP.i = i; renderPreviewBar(); return; }
    MP = { list: list, i: i, snap: App.sheet ? App.sheet.current() : null, scroll: $('#panel-body').scrollTop(), view: App.map.saveView ? App.map.saveView() : null,
      opener: document.activeElement };
    document.getElementById('app').classList.add('is-previewing');
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('peek');
    App.nav.push('preview', function () { closeMobilePreview(true); });
    renderPreviewBar();
  }
  function renderPreviewBar() {
    var j = MP.list[MP.i];
    var app = document.getElementById('app');
    var bar = document.getElementById('preview-bar');
    if (!bar) { bar = h('section', { id: 'preview-bar', class: 'preview-bar glass', role: 'region', 'aria-label': '方案預覽' }); app.appendChild(bar); }
    var step = function (d) { return function () { MP.i = Math.max(0, Math.min(MP.list.length - 1, MP.i + d)); renderPreviewBar(); }; };
    var lw = lastWalkInfo(j.legs), risk = riskOf(j);
    $(bar).empty().append(
      h('div', { class: 'pb-head' }, [h('span', { class: 'pb-tag' }, '預覽 ' + (MP.i + 1) + '／' + MP.list.length),
        h('b', { class: 'pb-times' }, F.time(j.depart) + ' → ' + F.time(j.arrive)),
        h('span', { class: 'pb-sum' }, App.rules.minutesText(tripMin(j)) + '・' + fareText(j)),
        h('button', { type: 'button', class: 'pb-close', 'aria-label': '關閉預覽', onclick: function () { closeMobilePreview(); } }, App.icon('M6 6l12 12M18 6L6 18'))]),
      ribbon(j.legs),
      h('p', { class: 'pb-path' }, boardText(j) + '・' + transferLabel(j)),
      hasFullShape(j) ? null : h('p', { class: 'pb-note pp-noshape' }, '尚無完整路線，地圖先畫上下車站之間的直線'),
      lw || (risk && risk.t.level !== 'roomy') ? h('p', { class: 'pb-note' }, [lw ? (lw.stop || '') + '下車後走 ' + F.distance(lw.m) : null,
        risk && risk.t.level !== 'roomy' ? h('span', { class: 'jc-risk is-' + risk.t.level }, risk.at + '・' + App.rules.transferShort(risk.t)) : null]) : null,
      h('div', { class: 'pb-actions' }, [
        h('button', { type: 'button', class: 'btn-secondary', disabled: MP.i === 0 ? 'disabled' : null, onclick: step(-1) }, '‹ 上一個'),
        h('button', { type: 'button', class: 'btn-secondary', disabled: MP.i >= MP.list.length - 1 ? 'disabled' : null, onclick: step(1) }, '下一個 ›'),
        h('button', { type: 'button', class: 'btn-primary', onclick: function () { var jj = MP.list[MP.i]; closeMobilePreview(false, true); openDetail(jj); } }, '看詳情')
      ]));
    drawJourney(j, true, true);
    if (App.sheet && App.sheet.padMap) App.sheet.padMap();
    setTimeout(function () { if (MP) App.map.fitPoints(journeyPoints(j)); }, 60);  // 使用者主動按預覽：調整一次視野
  }
  function closeMobilePreview(fromNav, toDetail) {
    if (!MP) return;
    var m = MP;
    MP = null;
    $('#preview-bar').remove();
    document.getElementById('app').classList.remove('is-previewing');
    if (fromNav !== true) App.nav.done('preview');
    if (toDetail) return;
    if (App.sheet && m.snap) App.sheet.snap(m.snap);
    setTimeout(function () { $('#panel-body').scrollTop(m.scroll); }, 380);
    if (m.view && App.map.restoreView) App.map.restoreView(m.view);
    var sel = selectedJourney();
    if (sel) drawJourney(sel, true);
    if (m.opener && m.opener.isConnected) try { m.opener.focus({ preventScroll: true }); } catch (e) { /* 沒關係 */ }
  }

  function allJourneys() {
    return S.res ? S.res.journeys.concat(S.res.custom || [], S.res.walk ? [S.res.walk] : [], S.res.early || [], S.res.late || []) : [];
  }
  /**
   * 指定時間以外的方案（驗收單 P0-03、P0-04）：「要提早出門」「會晚到」另外一組，預設收起來；
   * 主要清單沒有方案時才打開。不參加「最早抵達」「車程最短」。
   */
  function outsideBox() {
    var arrive = !!S.res.arrive_by;
    var list = (arrive ? S.res.late : S.res.early) || [];
    if (!list.length) return null;
    var when = S.res.when ? F.time(S.res.when) : '';
    var label = arrive ? '會晚到' : '要提早出門';
    var box = h('details', { class: 'outside-box' }, [
      h('summary', null, [h('b', null, arrive ? '比 ' + when + ' 晚到的方案' : '要比 ' + when + ' 早出門的方案'), h('span', { class: 'muted' }, '（' + list.length + ' 個）')]),
      h('ol', { class: 'journey-list is-outside' }, list.map(function (j) { return cardItem(j, [label]); }))]);
    if (!S.res.journeys.length) box.open = true;
    return box;
  }
  /** 全程步行（沒有搭車）：不顯示轉乘、票價 */
  function walkOnly(j) {
    return j && j.legs && !j.legs.some(isRide);
  }
  function selectedJourney() {
    var js = allJourneys();
    return js.filter(function (x) { return x.id === S.selected; })[0] || js[0] || null;
  }
  // Esc：正在預覽就只取消預覽（不關掉後面的層）
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || e.defaultPrevented) return;
    if (hover.j) { e.preventDefault(); clearTimeout(hover.timer); setPreview(null); }
  });
  // 方向鍵：在方案之間移動（移到哪張就預覽哪張）；Home、End 到第一張、最後一張
  document.addEventListener('keydown', function (e) {
    var card0 = document.activeElement && document.activeElement.closest && document.activeElement.closest('#journey-results .journey-card');
    if (!card0 || ['ArrowDown', 'ArrowUp', 'Home', 'End'].indexOf(e.key) < 0) return;
    var cards = [].slice.call(document.querySelectorAll('#journey-results .journey-card'));
    var i = cards.indexOf(card0);
    var k = e.key === 'Home' ? 0 : e.key === 'End' ? cards.length - 1 : i + (e.key === 'ArrowDown' ? 1 : -1);
    if (k < 0 || k >= cards.length) return;
    e.preventDefault();
    cards[k].focus();
  });

  /** 使用者自訂路線：附近的人自己組、存起來的搭法（時間是估算）；最後一個按鈕自己組一條 */
  function customBox(list) {
    list = list || [];
    var add = h('button', { type: 'button', class: 'page-btn custom-add', onclick: function () { if (App.custom) App.custom.open(S.query); } },
      [App.icon('M12 5v14M5 12h14'), h('span', null, '自己組一條路線')]);
    if (!list.length) return h('section', { class: 'custom-box is-empty' }, [add]);
    return h('section', { class: 'custom-box' }, [
      h('h3', { class: 'custom-title' }, '使用者自訂路線'),
      h('ol', { class: 'journey-list' }, list.map(function (j) {
        var mine = App.custom && App.custom.isMine(j.custom.id);
        return cardItem(j, [mine ? '我存的' : '存了 ' + j.custom.saved + ' 次'].concat(j.custom.used ? ['走過 ' + j.custom.used + ' 次'] : []).concat(['估計時間']));
      })),
      add
    ]);
  }

  /** 大家常這樣走：之前有人從這附近到那附近選過的搭法 */
  function popularBox(list) {
    if (!list || !list.length) return null;
    return h('section', { class: 'popular card' }, [
      h('h3', { class: 'popular-title' }, '大家常這樣走'),
      h('ul', null, list.map(function (p) {
        return h('li', { class: 'popular-row' }, [
          h('span', { class: 'popular-rides' }, p.rides.length ? p.rides.reduce(function (acc, r, i) {
            if (i) acc.push(h('span', { class: 'popular-sep', 'aria-hidden': 'true' }, '›'));
            acc.push(lineChip(r));
            return acc;
          }, []) : h('span', { class: 'muted' }, '步行')),
          h('span', { class: 'popular-meta' }, '選過 ' + p.times + ' 次' + (p.minutes ? '・約 ' + p.minutes + ' 分' : ''))
        ]);
      }))
    ]);
  }

  /** 大眾運輸的結果上面放一張「走路要幾分」的小卡（5 公里內），點了看步行路線 */
  function walkCard(w, transit) {
    if (!w) return null;
    var wa = w.arrive ? new Date(w.arrive).getTime() : null;
    var earliest = wa != null && (transit || []).length && transit.every(function (j) { return !j.arrive || wa < new Date(j.arrive).getTime(); });
    return h('button', { type: 'button', class: 'walk-card' + (S.selected === w.id ? ' is-selected' : ''), onclick: function () { openDetail(w); },
      'aria-label': '全程步行 ' + F.duration(w.duration) + '，' + F.time(w.arrive) + ' 到' + (earliest ? '，比所有大眾運輸方案都早到' : '') }, [
      App.icon('M13 4.5a1.5 1.5 0 1 0 0-.01M10 21l2-6 3 3v3M8 12l2-4h4l2 4M12 15l-1-4'),
      h('span', { class: 'walk-main' }, [h('b', null, '走路 ' + F.duration(w.duration)), h('span', { class: 'muted' }, F.distance(w.walk_m) + (w.estimated ? '（估算）' : ''))]),
      h('span', { class: 'walk-arrive' }, [F.time(w.arrive) + ' 到', earliest ? h('span', { class: 'tag is-walk' }, '比大眾運輸都早到') : null])
    ]);
  }

  var SORTS = [['default', '建議順序'], ['arrive', '最早抵達'], ['trip', '車程最短'], ['transfers', '轉乘最少'], ['walk', '步行最少'], ['fare', '已知票價最低']];
  /** 這個方案已經趕不上了嗎（現在出發才算；開走了、照時刻表應該開了） */
  function isGone(j) {
    if (S.query && S.query.timeMode !== 'now' && S.query.timeMode) return false;
    var st = departState(j);
    return st === 'gone' || st === 'scheduled-gone';
  }
  /** 還趕得上的方案；全部都趕不上就全部 */
  function catchable(js) {
    var live = js.filter(function (j) { return !isGone(j); });
    return live.length ? live : js;
  }
  /** 排序：只在畫面上重排，不重新查詢；票價不明的排在最後（不當成 0 元）。r12.2：趕不上的一律排到最後 */
  function sorted(js) {
    var goneLast = function (list) {
      return list.filter(function (j) { return !isGone(j); }).concat(list.filter(isGone));
    };
    if (S.sort === 'default') return goneLast(js.slice());
    var key = {
      arrive: function (j) { return j.arrive ? new Date(j.arrive).getTime() : Infinity; },
      trip: function (j) { var m = tripMin(j); return m == null ? Infinity : m; },
      transfers: function (j) { return j.transfers == null ? Infinity : j.transfers; },
      walk: function (j) { return j.walk_m == null ? Infinity : j.walk_m; },
      fare: function (j) { return j.fare == null || j.fare_partial ? Infinity : j.fare; }
    }[S.sort];
    return goneLast(js.map(function (j, i) { return [j, i]; }).sort(function (a, b) {
      var x = key(a[0]), y = key(b[0]);
      return x < y ? -1 : x > y ? 1 : a[1] - b[1];  // 一樣就照原本順序
    }).map(function (x) { return x[0]; }));
  }
  function sortBar() {
    var sel = h('select', { class: 'sort-select', 'aria-label': '方案排序' }, SORTS.map(function (o) { return h('option', { value: o[0], selected: o[0] === S.sort }, o[1]); }));
    sel.addEventListener('change', function () { S.sort = sel.value; renderList(true, true); var s2 = document.querySelector('.sort-select'); if (s2) s2.focus(); });
    return h('div', { class: 'list-head' }, [
      h('p', { class: 'list-note', title: '「最早抵達」「車程最短」等標籤只在下面這些大眾運輸方案之間比較，不含上面的步行' }, '大眾運輸方案'),
      h('label', { class: 'sort-wrap' }, [h('span', { class: 'visually-hidden' }, '排序'), sel]),
      h('button', { type: 'button', class: 'page-btn is-inline', 'data-dir': 'earlier', onclick: function () { more('earlier'); } }, '更早的班次')
    ]);
  }

  function backToSearch() {
    S.selected = null;
    drawJourney(null);
    App.search.summary = null;
    App.search.render();
    $('#journey-results').empty();
    App.map.setMarkers({ from: App.search.from, to: App.search.to });
  }

  function renderList(restore, keepScroll) {
    focused = null;
    if (MP) closeMobilePreview(false, true);
    hover.j = null;
    hidePill();
    var all = S.res.journeys;
    var tags = badges(catchable(all));  // 「最早抵達」等標籤只在還趕得上的方案之間比
    var js = sorted(all);
    var sc = $('#panel-body').scrollTop();
    var $r = $('#journey-results').empty();
    if (S.res.walk_only) {  // 只要步行：直接打開步行路線
      if (js[0]) openDetail(js[0]);
      return;
    }
    $r.append(walkCard(S.res.walk, all));
    if (!js.length) {
      var outside = outsideBox();
      $r.append(h('div', { class: 'empty card' }, [h('p', null, S.res.arrive_by && outside ? '沒有能準時抵達的方案。' : '這個時間找不到可以搭的方案。'),
        h('p', { class: 'muted' }, S.res.warnings.join('；') || (S.res.walk ? '可以用上面的步行路線。' : '試試看換個出發時間，或選離車站近一點的起訖點。'))]));
      $r.append(outside);
      $r.append(customBox(S.res.custom));
      $r.append(popularBox(S.res.popular));
      if (S.res.walk) drawJourney(S.res.walk);
      return;
    }
    $r.append(sortBar());
    var list = h('ol', { class: 'journey-list' });
    // 全部都是今天：不用再寫「今天」（省一行，1366×768 也看得到前三個方案）；跨日才分日期
    var allToday = js.every(function (j) { return F.day(j.depart) === '今天'; });
    var prevDay = allToday ? '今天' : null;
    js.forEach(function (j) {
      var day = F.day(j.depart);
      // 照時間排時才分日期；其他排序在卡片上寫日期
      var sep = S.sort === 'default' || S.sort === 'arrive' ? (day !== prevDay ? h('p', { class: 'day-sep' }, day) : null) : null;
      list.appendChild(cardItem(j, tags[j.id], sep));
      prevDay = day;
    });
    // 清單最下面：更晚的班次；手機再放一個「修改查詢」（拇指搆得到，不用伸到最上面）
    $r.append(list, h('div', { class: 'list-foot' }, [
      h('button', { type: 'button', class: 'page-btn', 'data-dir': 'later', onclick: function () { more('later'); } }, '更晚的班次'),
      h('button', { type: 'button', class: 'page-btn only-mobile', onclick: function () { App.search.edit(); } }, '修改查詢')]));
    if (S.res.warnings.length) $r.append(h('p', { class: 'fineprint' }, S.res.warnings.join('；')));
    $r.append(outsideBox());
    $r.append(customBox(S.res.custom));
    $r.append(popularBox(S.res.popular));  // 參考用，放在方案後面，不擋住前幾個方案的比較
    if (keepScroll) {  // 換排序：留在原本的位置、原本選的方案
      $('#panel-body').scrollTop(sc);
      drawJourney(selectedJourney(), true);
    } else if (restore) {  // 從行程詳細按「所有方案」回來：回到原本捲到的位置、原本選的方案，焦點回到那張卡片
      $('#panel-body').scrollTop(S.listScroll || 0);
      drawJourney(selectedJourney(), true);
      var back = document.querySelector('.journey-card[data-id="' + (window.CSS && CSS.escape ? CSS.escape(String(S.selected)) : S.selected) + '"]');
      if (back) back.focus({ preventScroll: true });
    } else {
      drawJourney(js[0]);
    }
  }

  // ---------- 行程詳細 ----------
  /**
   * 轉乘緩衝 = 下一班預計出發 − 前一段預計抵達 − 中間必要的步行、進出站時間（等車時間不扣，那就是緩衝本身）。
   * 有即時誤點就用誤點後的時間。分級：5 分以上充裕、2–5 分留意、0–2 分緊迫、負的預計趕不上；缺時間就無法評估。
   */
  function legTime(l, end) {
    var t = end ? l.to.time : l.from.time;
    if (!t) return null;
    var d = l.realtime && l.realtime.delay > 0 ? l.realtime.delay * 60000 : 0;
    return new Date(t).getTime() + d;
  }
  function transfers(legs) {
    var out = legs.map(function () { return null; });
    var prev = -1;
    legs.forEach(function (l, i) {
      if (!isRide(l)) return;
      if (prev >= 0) {
        var a = legTime(legs[prev], true), b = legTime(l, false);
        var need = legs.slice(prev + 1, i).filter(function (x) { return x.mode === 'walk' || x.mode === 'station'; })
          .reduce(function (s, x) { return s + (x.duration || 0); }, 0);  // 秒
        out[i] = App.rules.transfer(a, b, need);
        out[i].a = a;
        out[i].b = b;
        out[i].estimated = !(legs[prev].realtime || l.realtime);  // 兩段都沒有即時資料：只是依時刻表估算
      }
      prev = i;
    });
    return out;
  }
  function transferText(t) { return App.rules.transferText(t); }

  /** 點行程的一段：地圖移到那一段（手機把面板放低，讓地圖看得到） */
  function focusLeg(l) {
    var pts = l.geometry && l.geometry.length > 1 ? l.geometry : [[l.from.lon, l.from.lat], [l.to.lon, l.to.lat]];
    pts = pts.filter(function (p) { return p && isFinite(p[0]) && isFinite(p[1]); });
    if (!pts.length) return;
    // 地圖：這一段變粗、其他段變淡；畫出上下車站（寫站名）和沿途的站
    focused = l;
    if (layer) {
      var src = layer.getSource();
      src.getFeatures().filter(function (f) { return f.get('stop'); }).forEach(function (f) { src.removeFeature(f); });
      var stops = [];
      if (isRide(l)) {
        (l.via || []).forEach(function (v) { if (v.lat != null) stops.push({ name: v.name, lat: v.lat, lon: v.lon, end: false }); });
        [l.from, l.to].forEach(function (s) { if (s.lat != null) stops.push({ name: s.name || '', lat: s.lat, lon: s.lon, end: true }); });
      }
      stops.forEach(function (s) { src.addFeature(new ol.Feature({ geometry: new ol.geom.Point(App.map.proj(s.lon, s.lat)), stop: s })); });
      layer.changed();
    }
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('peek');  // 面板放低，看得到這一段（面板擋住的地方 fit 時會扣掉）
    App.map.fitPoints(pts);
  }

  /** 行程裡的站名：找附近 150 公尺內同運具的站，打開它的看板 */
  function openStation(name, lat, lon, mode) {
    if (lat == null) return;
    App.api('nearby.php', { lat: (+lat).toFixed(6), lon: (+lon).toFixed(6), radius: 150 }).then(function (r) {
      var list = r.places || [];
      var want = mode === 'bus' ? ['bus', 'busgroup'] : mode === 'lightrail' ? ['lightrail', 'metro'] : [mode, 'hub'];
      var hit = list.filter(function (p) { return want.indexOf(p.kind) >= 0 && (!name || p.name.replace(/臺/g, '台').indexOf(name.replace(/臺/g, '台').replace(/站$/, '')) >= 0); })[0]
        || list.filter(function (p) { return want.indexOf(p.kind) >= 0; })[0];
      if (hit) App.emit('board', hit);
      else App.toast('附近找不到「' + (name || '這一站') + '」的看板');
    }, function () { App.toast('車站資料暫時讀不到，稍後再試'); });
  }
  /** 站名＋站碼小標籤（站碼另外放，不黏在站名裡：「中正紀念堂 G10 R08」） */
  function nameWithCodes(name, s) {
    var codes = s && s.codes && s.codes.length ? s.codes : null;
    if (!codes) return name;
    return [name].concat(codes.map(function (c) { return h('span', { class: 'code-chip' }, c); }));
  }
  function placeBtn(name, l, end) {
    var s = end ? l.to : l.from;
    if (!s || s.lat == null || !name) return h('span', { class: 'tl-place' }, nameWithCodes(name || (end ? '下車' : '上車'), s));
    return h('button', { type: 'button', class: 'tl-place tl-place-btn', 'aria-label': name + '：看車站資訊', onclick: function () { openStation(name, s.lat, s.lon, l.mode); } }, nameWithCodes(name, s));
  }

  /** 臺鐵、高鐵：車種、車次、經由、這班車的起訖站（r12.1：「基隆-嘉義」看不出是哪一班） */
  function trainFacts(l) {
    if ((l.mode !== 'tra' && l.mode !== 'thsr') || !l.train_no) return null;
    var items = [['車次', (l.train_type ? l.train_type + ' ' : '') + l.train_no + ' 次'], ['經由', l.train_via], ['全程', l.train_route],
      ['車種', l.train_type_full && l.train_type_full !== l.train_type ? l.train_type_full : null]];
    return h('dl', { class: 'train-facts' }, items.filter(function (x) { return x[1]; }).map(function (x) {
      return h('div', null, [h('dt', null, x[0]), h('dd', null, x[1])]);
    }));
  }
  /** 路線動態按鈕（r12.1 改成真的按鈕：路線色框、圖示、標題＋一行說明、箭頭） */
  function routeBtnEl(l, title, sub, onclick) {
    var color = M.legColor ? M.legColor(l) : null;
    return h('button', { type: 'button', class: 'route-btn', style: color ? { '--c': color } : null, onclick: onclick, 'aria-label': title + '：' + sub }, [
      h('span', { class: 'route-btn-ico', 'aria-hidden': 'true' }, App.vehicles ? App.vehicles.glyph(l.mode === 'lightrail' ? 'lightrail' : l.mode, '#FFFFFF', color || '#13202B', 14, true) : null),
      h('span', { class: 'route-btn-text' }, [h('b', null, title), h('span', null, sub)]),
      h('span', { class: 'route-btn-go', 'aria-hidden': 'true' }, '›')]);
  }
  function routeButton(l) {
    if ((l.mode === 'metro' || l.mode === 'lightrail') && l.metro) {
      return routeBtnEl(l, (l.mode === 'lightrail' ? '輕軌' : '捷運') + '路線圖', '列車位置、每一站到站倒數', function () {
        App.emit('sheet', { kind: 'metro', operator: l.metro.operator, line: l.metro.line, headsign: l.headsign || '', ride: rideOf(l) });
      });
    }
    if (l.mode === 'bus' && l.line) {
      return routeBtnEl(l, '路線動態', '每一站幾分鐘到、車在哪裡', function () {
        App.emit('sheet', { kind: 'bus', city: l.city || App.nearestCity(l.from.lat, l.from.lon), route: l.line.replace(/\s.*$/, ''), routeId: l.route_id || '', ride: rideOf(l) });
      });
    }
    var no = l.train_no || ((/(\d{1,4})\s*$/.exec(l.line || '') || [])[1]);
    if ((l.mode === 'tra' || l.mode === 'thsr') && no) {
      return routeBtnEl(l, '列車時刻表', '每一站的時間、誤點', function () { App.emit('sheet', { kind: 'train', system: l.mode, no: no, ride: rideOf(l) }); });
    }
    return null;
  }

  /** 站內、站牌提示（後端算好：捷運幾號出口最近、公車站牌在哪一邊） */
  function enterText(x) { return '從 ' + x.name + '進站最近'; }
  function exitText(x) { return '出站走 ' + x.name + '（到' + x.toward + '約 ' + F.distance(x.m) + (x.elevator ? '・有電梯' : '') + '）'; }
  function stopText(x) {
    return [x.address ? '站牌在 ' + x.address : null,
      x.heading ? '公車往' + x.heading + '開' + (x.side ? '，站牌在路的' + x.side + '側' : '') : null].filter(Boolean).join('・');
  }
  function hint(text, icon) {
    return text ? h('p', { class: 'tl-hint' }, [App.icon(icon || 'M12 2a7 7 0 0 0-7 7c0 5 7 13 7 13s7-8 7-13a7 7 0 0 0-7-7zM12 11.5a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z'), h('span', null, text)]) : null;
  }
  var EXIT_ICON = 'M10 3H5v18h5M14 8l4 4-4 4M18 12H9';
  var ENTER_ICON = 'M14 3h5v18h-5M10 8l4 4-4 4M14 12H4';

  function rideItem(l, first, last) {
    var info = M.info(l.mode);
    var rt = l.realtime ? h('span', { class: 'rt ' + (l.realtime.delay > 0 ? 'is-late' : 'is-ok') }, l.realtime.delay > 0 ? '誤點 ' + l.realtime.delay + ' 分' : '準點') : null;
    return h('li', { class: 'tl-ride', style: { '--leg': M.legColor(l) } }, [
      first ? null : h('div', { class: 'tl-stop is-board' }, [h('time', { class: 'tl-time' }, F.time(l.from.time)), h('span', { class: 'tl-node' }), placeBtn(l.from.name, l, false)]),
      h('div', { class: 'tl-body' }, [h('span', { class: 'tl-time' }), h('span', { class: 'tl-track' }), h('div', { class: 'tl-info' }, [
        h('p', { class: 'tl-line is-tappable', role: 'button', tabindex: '0', title: '在地圖上看這一段', onclick: function () { focusLeg(l); } },
          [lineChip(l), l.headsign ? h('span', { class: 'tl-headsign' }, '往 ' + l.headsign) : null, h('span', { class: 'tl-focus' }, '地圖')]),
        trainFacts(l),
        l.stop_hint ? hint(stopText(l.stop_hint)) : null,
        l.enter_hint ? hint(enterText(l.enter_hint), ENTER_ICON) : null,
        routeButton(l),
        h('p', { class: 'tl-sub' }, [h('span', null, info.label + (l.operator && l.operator !== info.label ? '（' + l.operator + '）' : '')),
          l.stops != null ? h('span', null, l.stops + ' 站') : null, l.duration != null ? h('span', null, F.duration(l.duration)) : null,
          l.fare != null ? h('span', { title: l.fare_note || '' }, l.fare === 0 && l.fare_note ? '不另收（' + l.fare_note + '）' : 'NT$' + l.fare + (l.fare_note ? '（' + l.fare_note + '）' : '')) : null, rt,
          h('span', { class: 'basis-tag is-' + legBasis(l).kind }, legBasis(l).text)]),
        App.tickets.forLeg(l),
        l.via && l.via.length ? h('details', { class: 'tl-via' }, [h('summary', null, '沿途經過 ' + l.via.length + ' 站'),
          h('ol', null, l.via.map(function (v) { return h('li', null, [h('time', null, F.time(v.time)), h('span', null, v.name)]); }))]) : null,
        l.exit_hint ? hint(exitText(l.exit_hint), EXIT_ICON) : null
      ])]),
      last ? null : h('div', { class: 'tl-stop is-alight' }, [h('time', { class: 'tl-time' }, F.time(l.to.time)), h('span', { class: 'tl-node' }), placeBtn(l.to.name, l, true)])
    ]);
  }

  /** 打開路線圖時帶過去的「這次搭乘」：上下車站，加上行程本身的沿途站（路線資料對不到時，路線圖先列這些） */
  function rideOf(l) {
    var stops = [{ name: l.from.name, time: l.from.time }].concat((l.via || []).map(function (v) { return { name: v.name, time: v.time }; }))
      .concat([{ name: l.to.name, time: l.to.time }]);
    return { from: l.from.name, to: l.to.name, stops: stops, headsign: l.headsign || '' };
  }

  /** 05：這一段時間怎麼來的 */
  function legBasis(l) {
    if (l.estimated) return { kind: 'headway', text: '時間依班距估算' };
    if (l.realtime && l.realtime.delay != null) return { kind: 'live-est', text: '時刻表＋即時誤點' };
    return { kind: 'timetable', text: '依時刻表' };
  }

  function quietItem(l, t) {
    var text = l.mode === 'wait' ? (l.estimated ? '等車約 ' + F.duration(l.duration) + '（估計）' : '等車 ' + F.duration(l.duration))
      : l.mode === 'station' ? (l.name || '進站') + ' ' + F.duration(l.duration)
        : '步行 ' + F.duration(l.duration) + (l.distance ? '（' + F.distance(l.distance) + '）' : '');
    return h('li', { class: 'tl-quiet is-' + l.mode }, [h('span', { class: 'tl-time' }), h('span', { class: 'tl-track' }),
      h('span', { class: 'tl-note' + (l.mode === 'walk' ? ' is-tappable' : ''), onclick: l.mode === 'walk' ? function () { focusLeg(l); } : null },
        [text, t ? h('span', { class: 'tl-transfer is-' + t.level }, transferText(t)) : null,
          t && t.level !== 'unknown' ? h('span', { class: 'tl-gap' }, App.rules.transferSteps(t, t.a, t.b) + '・' + App.rules.gapText(t) + (t.estimated ? '・依時刻表估算' : '・含即時誤點')) : null,
          t && t.level === 'miss' ? h('button', { type: 'button', class: 'link-btn', onclick: function () { replanNow(); } }, '用現在時間重新規劃') : null])]);
  }

  function openDetail(j) {
    if (!$('#journey-results .detail').length) S.listScroll = $('#panel-body').scrollTop();
    focused = null;
    S.selected = j.id;
    var legs = j.legs;
    var gaps = j.source === 'custom' ? legs.map(function () { return null; }) : transfers(legs);  // 自訂路線的等車是估的，不算轉乘緩衝
    var startRide = isRide(legs[0]), endRide = isRide(legs[legs.length - 1]);
    var saved = isSaved(j);
    var saveBtn = h('button', { type: 'button', class: 'btn-secondary' + (saved ? ' is-on' : ''), 'aria-pressed': saved ? 'true' : 'false', onclick: function () {
      toggleSave(j);
      var on = isSaved(j);
      App.toast(on ? '已儲存到「行程」分頁' : '已從「行程」移除');
      saveBtn.classList.toggle('is-on', on);
      saveBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      saveBtn.lastChild.textContent = on ? '已儲存' : '儲存行程';
    } }, [App.icon('M6 3h12v18l-6-4-6 4z'), h('span', null, saved ? '已儲存' : '儲存行程')]);
    // D3：匿名回饋降成次要的文字按鈕，名字直接說它做什麼
    var chooseBtn = h('button', { type: 'button', class: 'link-btn detail-choose', onclick: function () {
      chooseBtn.disabled = true;
      App.api('trip_choice.php', { from: { lat: S.query.from.lat, lon: S.query.from.lon }, to: { lat: S.query.to.lat, lon: S.query.to.lon }, journey: j },
        { method: 'POST' }).then(function () { chooseBtn.textContent = '已匿名記錄，謝謝'; }, function () { chooseBtn.disabled = false; });
      if (j.custom && App.custom) App.custom.used(j.custom.id);
    }, title: '匿名記一次這個搭法，只用在「大家常這樣走」，不會記錄你是誰' }, '我選這條・匿名回饋');
    var tl = h('ol', { class: 'timeline' });
    tl.appendChild(h('li', { class: 'tl-end is-start' + (startRide ? ' is-ride' : ''), style: startRide ? { '--leg': M.legColor(legs[0]) } : null }, [
      h('time', { class: 'tl-time' }, F.time(j.depart)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, startRide && legs[0].from.name ? legs[0].from.name : S.query.from.name)]));
    legs.forEach(function (l, i) {
      var item = isRide(l) ? rideItem(l, i === 0, i === legs.length - 1) : quietItem(l, i + 1 < legs.length && isRide(legs[i + 1]) ? gaps[i + 1] : null);
      item.setAttribute('data-leg', i);
      tl.appendChild(item);
    });
    tl.appendChild(h('li', { class: 'tl-end is-finish' + (endRide ? ' is-ride' : ''), style: endRide ? { '--leg': M.legColor(legs[legs.length - 1]) } : null }, [
      h('time', { class: 'tl-time' }, F.time(j.arrive)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, endRide && legs[legs.length - 1].to.name ? legs[legs.length - 1].to.name : S.query.to.name)]));
    var $r = $('#journey-results').empty().append(h('section', { class: 'detail' }, [
      S.res && S.res.walk_only ? null : h('button', { type: 'button', class: 'back-btn', onclick: function () { App.nav.done('detail'); renderList(true); } }, [App.icon('M15 5l-7 7 7 7'), '所有方案']),
      h('header', { class: 'detail-head' }, [
        h('div', { class: 'detail-top' }, [
          h('h2', { class: 'detail-times' }, F.time(j.depart) + ' – ' + F.time(j.arrive)),
          h('p', { class: 'detail-meta' }, walkOnly(j)
            ? [h('span', null, F.day(j.depart)), h('b', null, '步行 ' + App.rules.minutesText(tripMin(j))), h('span', null, F.distance(j.walk_m || j.legs.reduce(function (a, l) { return a + (l.distance || 0); }, 0)))]
            : [h('span', null, F.day(j.depart)), h('b', null, App.rules.minutesText(tripMin(j))), h('span', null, transferLabel(j)),
              h('span', { title: fareHelp(j) }, fareText(j))])]),
        firstStepLine(j),
        riskLine(j),
        !walkOnly(j) && (j.fare == null || j.fare_partial || hasBike(j)) ? h('p', { class: 'detail-farenote' }, fareHelp(j)) : null,
        !walkOnly(j) && walkNote(j) ? h('p', { class: 'detail-walknote' }, (j.transfers ? '' : '免轉乘・') + walkNote(j)) : null,
        departedBanner(j),
        breakdown(j),
        j.estimated ? h('p', { class: 'detail-estimate' }, '粗估：步行路線服務暫時連不上，這是直線距離 × 1.3 推算的時間，地圖上的線不是實際可以走的路') : null,
        j.popular ? h('p', { class: 'detail-multi' }, '這個搭法在附近被選過 ' + j.popular + ' 次') : null,
        j.custom ? customNote(j) : null,
        App.navi ? h('button', { type: 'button', class: 'btn-primary navi-start', onclick: function () { App.navi.start(j, S.query); } },
          [App.icon('M12 2l7 19-7-4-7 4z'), h('span', null, '開始導航')]) : null,
        h('div', { class: 'detail-actions' }, [saveBtn, App.share ? App.share.button(S.query, j) : null, App.map.setTripFit ? h('button', { type: 'button', class: 'btn-secondary detail-fit', onclick: function () { fitJourney(j); } },
          [App.icon('M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5'), h('span', null, '看全程')]) : null]),
        h('p', { class: 'detail-help' }, [chooseBtn, h('span', null, '只用在「大家常這樣走」・儲存只存在這台裝置')])
      ]),
      tl
    ]));
    $('#panel-body').scrollTop(0);
    drawJourney(j);
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('half');
    // 手機返回鍵：回到所有方案（只有步行時沒有清單可回）
    if (!(S.res && S.res.walk_only)) App.nav.push('detail', function () { if ($('#journey-results .detail').length) renderList(true); });
  }

  /**
   * 票價：TDX 規劃沒給、我們也查不到的段就不知道。YouBike 依騎乘時間計費，不算在總價裡。
   *   全部知道：NT$35；部分知道：約 NT$20 起；有騎 YouBike：後面加「＋YouBike」；都不知道：查不到票價
   */
  function hasBike(j) { return (j.legs || []).some(function (l) { return l.mode === 'bike'; }); }
  function fareText(j) {
    var bike = hasBike(j);
    var rides = (j.legs || []).filter(function (l) { return isRide(l) && l.mode !== 'bike'; });
    if (j.fare != null) return F.fare(j.fare, j.fare_partial) + (bike ? '＋YouBike' : '');
    if (bike && !rides.length) return 'YouBike 計時收費';
    return '查不到票價';
  }
  function fareHelp(j) {
    var miss = (j.legs || []).filter(function (l) { return isRide(l) && l.mode !== 'bike' && l.fare == null; })
      .map(function (l) { return M.legTitle(l); });
    var parts = [];
    if (miss.length) parts.push(miss.join('、') + '的票價 TDX 沒有提供，' + (j.fare != null ? '總價只算了知道的部分' : '所以算不出總價'));
    if (hasBike(j)) parts.push('YouBike 依騎乘時間計費，沒有算在總價裡');
    return parts.join('；') + (parts.length ? '。' : '');
  }

  /** 自訂路線：存了幾次、時間怎麼估的；本人可以刪除 */
  /** D3：第一個真正要做的動作：「先走 170 公尺至捷運公館站 → 20:44 搭 648 往臺北車站（青島）」 */
  function firstStepLine(j) {
    var legs = j.legs, i = 0, walk = 0, sec = 0;
    while (i < legs.length && !isRide(legs[i])) { if (legs[i].mode === 'walk' || legs[i].mode === 'station') { walk += legs[i].distance || 0; sec += legs[i].duration || 0; } i++; }
    var ride = legs[i];
    if (!ride) return null;
    var place = ride.from.name || '';
    var act = ride.mode === 'bike' ? F.time(ride.from.time) + ' 借 YouBike' : F.time(ride.from.time) + ' 搭 ' + M.legTitle(ride) + (ride.headsign ? ' 往' + ride.headsign : '');
    var pre = walk >= 30 ? '先走 ' + F.distance(walk) + '至' + place : place ? '在' + place : '';
    return h('p', { class: 'detail-first' }, [h('span', { class: 'df-label' }, '第一步'), h('span', null, (pre ? pre + ' → ' : '') + act)]);
  }
  /** D3、04：最緊的一次轉乘寫在標頭（較充裕就不佔位置） */
  function riskLine(j) {
    var r = riskOf(j);
    if (!r || r.t.level === 'roomy') return null;
    return h('p', { class: 'detail-risk jc-risk is-' + r.t.level }, r.at + '・' + App.rules.transferText(r.t) + (r.t.estimated ? '（依時刻表估算）' : ''));
  }

  function customNote(j) {
    var mine = App.custom && App.custom.isMine(j.custom.id);
    return h('div', { class: 'detail-custom' }, [
      h('p', null, [h('b', null, mine ? '你存的自訂路線' : '使用者自訂路線'), '・存了 ' + j.custom.saved + ' 次' + (j.custom.used ? '・走過 ' + j.custom.used + ' 次' : '')]),
      h('p', { class: 'muted' }, '時間是估算：公車每站約 75 秒、捷運依站間行駛時間、YouBike 時速約 13 公里；導航時會看即時到站。'),
      mine ? h('button', { type: 'button', class: 'link-btn', onclick: function (e) { App.custom.remove(j.custom.id, e.currentTarget); } }, '刪除這條路線') : null]);
  }

  /** 等車、搭乘、從現在算起：等很久的時候（例如凌晨查到清晨首班車）三個時間分開寫；三個數字用同一個基準，加起來一定對 */
  function breakdown(j) {
    var t = timing(j);
    if (!t || (S.query && S.query.timeMode === 'arrive') || t.departed || t.wait < LONG_WAIT_MIN) return null;
    var base = S.query && S.query.timeMode === 'depart' ? '指定時間' : '現在';
    return h('dl', { class: 'time-split js-rel-split', 'data-id': j.id }, [
      h('div', null, [h('dt', null, '出發前等'), h('dd', null, App.rules.minutesText(t.wait))]),
      h('div', null, [h('dt', null, '車程'), h('dd', null, App.rules.minutesText(t.trip))]),
      h('div', null, [h('dt', null, '從' + base + '到抵達'), h('dd', null, App.rules.minutesText(t.total))])
    ]);
  }

  /** 這班已經開走（看行程詳細時時間過了）：說清楚，給重新規劃的按鈕，原本的查詢保留 */
  function departedBanner(j) {
    var t = timing(j);
    if (!t || (S.query && S.query.timeMode !== 'now')) return null;
    var st = departState(j), b = firstBoard(j);
    if (st === 'upcoming') return null;
    var text = st === 'gone' ? '即時資料顯示這班已經離站。'
      : st === 'scheduled-gone' ? (b ? '照時刻表，' + F.time(b.leg.from.time) + ' 這班應該已經開了（沒有即時資料可以確認）。' : '建議出門時間已經過了。')
      : '建議 ' + F.time(j.depart) + ' 出門，已經過了；如果你已經在路上，' + F.time(b.leg.from.time) + ' 這班可能還趕得上。';
    return h('div', { class: 'detail-gone' + (st === 'late-start' ? ' is-late' : ''), role: 'status' }, [h('span', null, text),
      h('button', { type: 'button', class: 'link-btn', onclick: function () { replanNow(); } }, '用現在時間重新規劃')]);
  }
  function replanNow() {
    if (!S.query) return;
    var q = $.extend({}, S.query, { timeMode: 'now', when: F.localInput(new Date()) });
    App.emit('search', q);
  }

  /** 每分鐘更新「幾分後出發」：同一分鐘裡卡片和詳細用同一個現在時間 */
  var lastMinute = Math.floor(Date.now() / 60000);
  function relTick() {
    var m = Math.floor(Date.now() / 60000);
    if (m === lastMinute || document.hidden || !S.res) return;
    lastMinute = m;
    if (S.query && S.query.timeMode !== 'now') return;
    var byId = {};
    allJourneys().forEach(function (j) { byId[j.id] = j; });
    document.querySelectorAll('.js-rel').forEach(function (el) {
      var j = byId[el.dataset.id];
      var fresh = j && waitLine(j);
      if (fresh) el.replaceWith(fresh); else el.remove();
    });
    document.querySelectorAll('.js-rel-split').forEach(function (el) {
      var j = byId[el.dataset.id];
      var fresh = j && breakdown(j);
      if (fresh) el.replaceWith(fresh); else el.remove();
    });
  }
  setInterval(relTick, 15000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) relTick(); });  // 分頁在背景很久再回來：馬上更新

  /** 螢幕閱讀器：結果、錯誤用一句話通知（倒數不每秒唸） */
  function announce(text) {
    var el = document.getElementById('sr-status');
    if (!el) { el = h('p', { id: 'sr-status', class: 'visually-hidden', role: 'status', 'aria-live': 'polite' }); document.body.appendChild(el); }
    el.textContent = '';
    setTimeout(function () { el.textContent = text; }, 50);
  }

  // ---------- 儲存的行程（行程分頁） ----------
  function trips() { return App.store.load('trips', []); }
  function isSaved(j) { return trips().some(function (t) { return t.journey.id === j.id; }); }
  function toggleSave(j) {
    var list = trips();
    if (isSaved(j)) list = list.filter(function (t) { return t.journey.id !== j.id; });
    else list.unshift({ journey: j, from: S.query.from, to: S.query.to, saved: new Date().toISOString() });
    App.store.save('trips', list.slice(0, 30));
    renderTrips();
  }

  function renderTrips() {
    var list = trips();
    var now = Date.now();
    $('#trips-count').text(list.length).prop('hidden', !list.length);
    var $v = $('#view-trips').empty().append(h('h2', { class: 'panel-title', 'data-drag': '' }, '行程'));
    if (!list.length) {
      $v.append(h('div', { class: 'empty card' }, [h('p', null, '還沒有儲存的行程'), h('p', { class: 'muted' }, '在行程詳細按「儲存行程」，就會出現在這裡。')]));
      return;
    }
    var ul = h('ul', { class: 'trip-list' });
    list.forEach(function (t) {
      var past = new Date(t.journey.arrive).getTime() < now;
      ul.appendChild(h('li', { class: 'trip' + (past ? ' is-past' : '') }, [
        h('button', { type: 'button', class: 'trip-open', onclick: function () {
          S.query = { from: t.from, to: t.to, timeMode: 'depart', when: F.localInput(new Date(t.journey.depart)), options: App.search.options };
          S.res = { journeys: [t.journey], popular: [], warnings: [] };
          App.setTab('search');
          App.search.summary = S.query;
          App.search.render();
          openDetail(t.journey);
        } }, [
          h('span', { class: 'trip-route' }, [t.from.name, h('span', { class: 'trip-to' }, '→'), t.to.name]),
          h('span', { class: 'trip-when muted' }, F.day(t.journey.depart) + ' ' + F.time(t.journey.depart) + ' – ' + F.time(t.journey.arrive)),
          ribbon(t.journey.legs)
        ]),
        h('button', { type: 'button', class: 'icon-btn', 'aria-label': '刪除', onclick: function () {
          App.store.save('trips', trips().filter(function (x) { return x.journey.id !== t.journey.id; }));
          renderTrips();
        } }, App.icon('M6 6l12 12M18 6L6 18'))
      ]));
    });
    $v.append(ul);
  }

  App.hints = { enter: enterText, exit: exitText, stop: stopText };
  App.journey = { hasResults: function () { return !!(S.res && (S.res.journeys.length || (S.res.custom || []).length)); }, renderTrips: renderTrips,
    openDetail: openDetail, renderList: function () { if (S.res) renderList(true); }, query: function () { return S.query; },
    addCustom: function (j) { if (!S.res) return; S.res.custom = [j].concat((S.res.custom || []).filter(function (x) { return x.custom.id !== j.custom.id; })); },
    dropCustom: function (id) { if (S.res) S.res.custom = (S.res.custom || []).filter(function (x) { return x.custom.id !== id; }); },
    drawJourney: function (j, keep) { drawJourney(j, keep); }, selected: function () { return selectedJourney(); },
    fitTrip: function () { if (shown) fitJourney(shown); }, labelBoxes: labelBoxes, previewing: function () { return MP ? 'mobile' : hover.j ? 'hover' : null; },
    previewState: function () { return { hover: hover.j ? hover.j.id : null, mobile: MP ? MP.list[MP.i].id : null, shown: shown ? shown.id : null, selected: S.selected }; },
    waitBefore: waitBefore, badges: badges, transfers: transfers, pathText: pathText, _state: S,
    shownOnMap: function () { return !!(shown && layer && layer.getSource().getFeatures().length); },
    focusedLeg: function () { return focused ? (focused.from.name || '') + ' → ' + (focused.to.name || '') : null; } };
  App.on('search', search);
  App.on('search-error', function (msg) { $('#search-error').text(msg).prop('hidden', !msg); });
  App.on('tab', function (tab) {
    if (MP) closeMobilePreview(false, true);
    hover.j = null;
    hidePill();
    if (tab === 'trips') renderTrips();
    if (tab !== 'search') drawJourney(null);
    else if (S.res && S.res.journeys.length) drawJourney(S.res.journeys.filter(function (j) { return j.id === S.selected; })[0] || S.res.journeys[0]);
  });
  App.on('ready', renderTrips);
})(window.App);
