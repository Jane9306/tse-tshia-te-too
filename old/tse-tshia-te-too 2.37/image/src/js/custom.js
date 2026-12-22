// 自己組路線：一段一段選（YouBike、公車、捷運），中間換車的走路自動算；
// 預覽時間 → 儲存（存進資料庫，起訖點附近的人規劃路線時看得到）。
// 站點、路線都從資料庫挑（api/custom_route.php），不能自己打字，所以存進去的都是真的站。
(function (App) {
  'use strict';

  var F = App.fmt;
  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }
  var API = 'custom_route.php';
  var MODES = [['bike', 'YouBike'], ['bus', '公車、客運'], ['metro', '捷運'], ['tra', '臺鐵'], ['thsr', '高鐵']];
  var B = { query: null, legs: [], preview: null, lines: null };

  /** 這台裝置的亂數代號：存路線時送出（伺服器只存雜湊），用來限制次數、讓自己刪除自己存的 */
  function device() {
    var id = App.store.load('device-id', '');
    if (!id) {
      id = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2);
      App.store.save('device-id', id);
    }
    return id;
  }
  function mine() { return App.store.load('my-custom', []); }

  function dist(a, b) {  // 公尺（近距離用平面近似）
    if (!a || !b) return Infinity;
    var dx = (a.lon - b.lon) * 101600, dy = (a.lat - b.lat) * 110574;
    return Math.sqrt(dx * dx + dy * dy);
  }
  function nearestIndex(list, p, from) {
    var best = -1, bd = Infinity;
    for (var i = from || 0; i < list.length; i++) {
      var d = dist(list[i], p);
      if (d < bd) { bd = d; best = i; }
    }
    return best;
  }
  /** 第 k 段從哪附近開始：上一段的下車點，第一段是出發地 */
  function refPoint(k) {
    for (var i = k - 1; i >= 0; i--) { var e = endOf(B.legs[i]); if (e) return e; }
    return B.query.from;
  }
  function startOf(l) {
    if (l.mode === 'bike') return l.bike.from;
    if (l.mode === 'tra' || l.mode === 'thsr') return l.rail.from;
    var x = l[l.mode];
    var list = l.mode === 'bus' ? (x.dir ? x.dir.stops : null) : x.stations;
    return list && x.from != null ? list[x.from] : null;
  }
  function endOf(l) {
    if (l.mode === 'bike') return l.bike.to;
    if (l.mode === 'tra' || l.mode === 'thsr') return l.rail.to;
    var x = l[l.mode];
    var list = l.mode === 'bus' ? (x.dir ? x.dir.stops : null) : x.stations;
    return list && x.to != null ? list[x.to] : null;
  }

  function option(value, text, selected) { return h('option', { value: value, selected: selected ? 'selected' : null }, text); }
  function field(label, control) { return h('label', { class: 'cb-field' }, [h('span', { class: 'cb-label' }, label), control]); }

  // ---------- 開始 ----------
  function open(query) {
    if (!query || !query.from || !query.to) return;
    B.query = query;
    B.legs = [newLeg('bike')];
    B.preview = null;
    render();
    App.nav.push('builder', function () { close(true); });
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('full');
  }
  function close(fromNav) {
    if (fromNav !== true) App.nav.done('builder');
    App.journey.renderList();
  }
  function newLeg(mode) {
    return { mode: mode, bike: { from: null, to: null, list: { from: [], to: [] } }, bus: { route: null, info: null, dir: null, from: null, to: null, by: 'route' },
      metro: { line: null, stations: null, from: null, to: null },
      rail: { from: null, to: null, list: { from: [], to: [] } } };
  }

  function render() {
    var q = B.query;
    var $r = $('#journey-results').empty();
    var box = h('section', { class: 'builder' }, [
      h('button', { type: 'button', class: 'back-btn', onclick: function () { close(); } }, [App.icon('M15 5l-7 7 7 7'), '所有方案']),
      h('header', { class: 'builder-head' }, [h('h2', null, '自己組路線'), h('p', { class: 'muted' }, q.from.name + ' → ' + q.to.name)]),
      h('ol', { class: 'builder-legs' }, B.legs.map(function (l, k) { return h('li', { class: 'cb-leg' }, legEditor(l, k)); })),
      B.legs.length < 6 ? h('button', { type: 'button', class: 'page-btn cb-add', onclick: function () {
        B.legs.push(newLeg(B.legs[B.legs.length - 1].mode === 'metro' ? 'metro' : 'bus'));
        B.preview = null;
        render();
        var legs = document.querySelectorAll('.cb-leg');
        if (legs.length) legs[legs.length - 1].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      } }, [App.icon('M12 5v14M5 12h14'), h('span', null, '再加一段')]) : null,
      h('p', { class: 'cb-hint muted' }, '換車中間的走路會自動算。'),
      h('p', { class: 'error cb-error', role: 'alert', hidden: true }),
      previewBox()
    ]);
    $r.append(box);
  }

  // ---------- 每一段 ----------
  function legEditor(l, k) {
    var seg = h('div', { class: 'seg cb-mode', role: 'radiogroup', 'aria-label': '第 ' + (k + 1) + ' 段的交通方式' }, MODES.map(function (m) {
      var b = h('button', { type: 'button', role: 'radio', 'aria-checked': l.mode === m[0] ? 'true' : 'false', class: l.mode === m[0] ? 'is-on' : '' }, m[1]);
      b.addEventListener('click', function () { if (l.mode !== m[0]) { B.legs[k] = newLeg(m[0]); B.preview = null; render(); } });
      return b;
    }));
    var head = h('div', { class: 'cb-leg-head' }, [h('b', null, '第 ' + (k + 1) + ' 段'),
      B.legs.length > 1 ? h('button', { type: 'button', class: 'icon-btn', 'aria-label': '刪除第 ' + (k + 1) + ' 段', onclick: function () {
        B.legs.splice(k, 1); B.preview = null; render();
      } }, App.icon('M6 6l12 12M18 6L6 18')) : null]);
    var body = l.mode === 'bike' ? bikeEditor(l, k) : l.mode === 'bus' ? busEditor(l, k) : l.mode === 'tra' || l.mode === 'thsr' ? railEditor(l, k) : metroEditor(l, k);
    return [head, seg, body];
  }

  /** YouBike：借車站（上一段下車點附近）、還車站（可以打字找，例如「公館」） */
  function bikeEditor(l, k) {
    var x = l.bike;
    function picker(role, ref, label) {
      var sel = h('select', { class: 'cb-select', 'aria-label': label });
      var search = h('input', { type: 'search', class: 'cb-search', placeholder: '搜尋站名，例如：公館', 'aria-label': label + '：搜尋站名', enterkeyhint: 'search' });
      function fill(list) {
        x.list[role] = list;
        $(sel).empty().append(list.length ? list.map(function (s, i) {
          return option(i, s.name.replace(/^YouBike2?\.?0?_/, '') + (s.m != null ? '（' + F.distance(s.m) + '）' : ''), x[role] && x[role].id === s.id);
        }) : [option('', '附近沒有 YouBike 站，請搜尋站名', true)]);
        if (list.length && (!x[role] || !list.some(function (s) { return s.id === x[role].id; }))) x[role] = list[0];
        if (!list.length) x[role] = null;
        B.preview = null;
      }
      sel.addEventListener('change', function () { x[role] = x.list[role][+sel.value] || null; B.preview = null; clearPreview(); });
      var t = null;
      search.addEventListener('input', function () {
        clearTimeout(t);
        var v = search.value.trim();
        t = setTimeout(function () {
          (v ? App.api(API, { action: 'bikes', q: v }) : App.api(API, { action: 'bikes', lat: ref.lat.toFixed(5), lon: ref.lon.toFixed(5) }))
            .then(function (r) { fill(r.stations); clearPreview(); }, function () { fill([]); });
        }, 300);
      });
      if (x.list[role].length) fill(x.list[role]);
      else App.api(API, { action: 'bikes', lat: ref.lat.toFixed(5), lon: ref.lon.toFixed(5) }).then(function (r) { fill(r.stations); }, function () { fill([]); });
      return h('div', { class: 'cb-picker' }, [field(label, sel), search]);
    }
    var next = B.legs[k + 1];
    var toRef = (next && next.mode !== 'bike' && startOf(next)) || B.query.to;  // 還車站：下一段上車點附近，沒有下一段就是目的地附近
    return h('div', { class: 'cb-body' }, [picker('from', refPoint(k), '借車站'), picker('to', toRef, '還車站')]);
  }

  /**
   * 臺鐵、高鐵（r12.1）：上車站（上一段下車點附近）、下車站（目的地附近），都可以打字找；
   * 搭哪一班不用選：照時刻表自動找最早能搭的那班（預覽會寫「自強 152 次」）
   */
  function railEditor(l, k) {
    var x = l.rail, sys = l.mode;
    function picker(role, ref, label) {
      var sel = h('select', { class: 'cb-select', 'aria-label': label });
      var search = h('input', { type: 'search', class: 'cb-search', placeholder: '搜尋站名，例如：' + (sys === 'thsr' ? '台中' : '板橋'), 'aria-label': label + '：搜尋站名', enterkeyhint: 'search' });
      function fill(list) {
        x.list[role] = list;
        $(sel).empty().append(list.length ? list.map(function (st, i) {
          return option(i, st.name + (st.m != null ? '（' + F.distance(st.m) + '）' : ''), x[role] && x[role].id === st.id);
        }) : [option('', '找不到車站，請搜尋站名', true)]);
        if (list.length && (!x[role] || !list.some(function (st) { return st.id === x[role].id; }))) x[role] = list[0];
        if (!list.length) x[role] = null;
        B.preview = null;
      }
      sel.addEventListener('change', function () { x[role] = x.list[role][+sel.value] || null; B.preview = null; clearPreview(); });
      var t = null;
      var near = { action: 'rail_stations', system: sys, lat: ref.lat.toFixed(4), lon: ref.lon.toFixed(4) };
      search.addEventListener('input', function () {
        clearTimeout(t);
        var v = search.value.trim();
        t = setTimeout(function () {
          App.api(API, v ? { action: 'rail_stations', system: sys, q: v, lat: near.lat, lon: near.lon } : near)
            .then(function (r) { fill(r.stations); clearPreview(); }, function () { fill([]); });
        }, 300);
      });
      if (x.list[role].length) fill(x.list[role]);
      else App.api(API, near).then(function (r) { fill(r.stations); }, function () { fill([]); });
      return h('div', { class: 'cb-picker' }, [field(label, sel), search]);
    }
    var next = B.legs[k + 1];
    var toRef = (next && startOf(next)) || B.query.to;
    return h('div', { class: 'cb-body' }, [picker('from', refPoint(k), '上車站'), picker('to', toRef, '下車站'),
      h('p', { class: 'cb-note muted' }, '照今天的時刻表，自動選最早能搭的那班')]);
  }

  /** 公車、客運：打路線號碼，或從上車站牌找經過的路線 → 選方向 → 上車站、下車站 */
  function busEditor(l, k) {
    var x = l.bus;
    var wrap = h('div', { class: 'cb-body' });
    // 兩種找法：路線號碼（307）、上車站牌（客運號碼不好查時，先找站牌再選經過的路線）
    var bySeg = h('div', { class: 'seg cb-by', role: 'radiogroup', 'aria-label': '怎麼找公車' }, [['route', '路線號碼'], ['stop', '從站牌找']].map(function (m) {
      var b = h('button', { type: 'button', role: 'radio', 'aria-checked': x.by === m[0] ? 'true' : 'false', class: x.by === m[0] ? 'is-on' : '' }, m[1]);
      b.addEventListener('click', function () { if (x.by !== m[0]) { x.by = m[0]; render(); } });
      return b;
    }));
    wrap.appendChild(bySeg);
    var input = h('input', { type: 'search', class: 'cb-search', placeholder: x.by === 'stop' ? '站牌名稱，例如：臺北轉運站（空白：列出附近的站牌）' : '公車、客運路線，例如：307、1819',
      'aria-label': x.by === 'stop' ? '上車站牌' : '公車路線', value: x.by === 'route' && x.route ? x.route.route : '', enterkeyhint: 'search' });
    var results = h('ul', { class: 'cb-results', hidden: true });
    var t = null;
    input.addEventListener('input', function () {
      clearTimeout(t);
      var v = input.value.trim();
      if (!v) { results.hidden = true; return; }
      t = setTimeout(function () {
        if (x.by === 'stop') { findStops(v); return; }
        App.api(API, { action: 'bus_search', q: v }).then(function (r) {
          $(results).empty().append(r.routes.length ? r.routes.map(function (rt) {
            return h('li', null, h('button', { type: 'button', onclick: function () { pick(rt); } }, [h('b', null, rt.route),
              h('span', { class: 'muted' }, (rt.from && rt.to ? rt.from + '－' + rt.to + '・' : '') + rt.city_name)]));
          }) : [h('li', { class: 'muted' }, '找不到這條公車。可以改用「從站牌找」')]);
          results.hidden = false;
        });
      }, 300);
    });
    /** 從站牌找：站牌 → 經過的路線（往哪裡）→ 選一條，上車站就是這個站牌 */
    function findStops(v) {
      var ref = refPoint(k);
      var q = v ? { action: 'stop_routes', q: v, lat: ref.lat.toFixed(4), lon: ref.lon.toFixed(4) } : { action: 'stop_routes', lat: ref.lat.toFixed(4), lon: ref.lon.toFixed(4) };
      App.api(API, q).then(function (r) {
        $(results).empty().append(r.stops.length ? r.stops.map(function (st) {
          return h('li', { class: 'cb-stop-group' }, [h('p', { class: 'cb-stop-name' }, [h('b', null, st.name), st.m != null ? h('span', { class: 'muted' }, '　' + F.distance(st.m)) : null]),
            h('div', { class: 'cb-stop-routes' }, st.routes.map(function (rt) {
              return h('button', { type: 'button', class: 'cb-route-chip', onclick: function () { pick(rt, st); } }, [h('b', null, rt.route),
                h('span', { class: 'muted' }, rt.headsign ? '往 ' + rt.headsign : rt.city_name)]);
            }))]);
        }) : [h('li', { class: 'muted' }, v ? '找不到這個站牌' : '附近沒有公車站牌，請輸入站牌名稱')]);
        results.hidden = false;
      }, function (err) { App.toast(err.message); });
    }
    if (x.by === 'stop' && !x.dir) setTimeout(function () { findStops(''); }, 0);  // 一打開就列出附近的站牌
    function pick(rt, stop) {
      x.route = rt;
      input.value = rt.route;
      results.hidden = true;
      App.api(API, { action: 'bus_stops', route_id: rt.route_id }).then(function (info) {
        x.info = info;
        if (stop && rt.direction != null) {  // 從站牌找的：方向、上車站就是選的那個
          var d0 = info.directions.filter(function (d) { return d.direction === rt.direction; })[0];
          if (d0) {
            var i0 = nearestIndex(d0.stops, stop);
            setDir(d0, i0 >= 0 ? i0 : null);
            input.value = '';
            return;
          }
        }
        // 方向：哪個方向的站離上一段下車點近、而且之後會經過離目的地近的站
        var ref = refPoint(k), dest = B.query.to, best = null, score = Infinity;
        info.directions.forEach(function (d) {
          var a = nearestIndex(d.stops, ref), b = nearestIndex(d.stops, dest, Math.max(0, a + 1));
          var s = a < 0 || b < 0 ? Infinity : dist(d.stops[a], ref) + dist(d.stops[b], dest);
          if (s < score) { score = s; best = d; }
        });
        setDir(best || info.directions[0]);
      }, function (err) { App.toast(err.message); });
    }
    function setDir(d, fromIndex) {
      x.dir = d;
      if (!d) { renderStops(); return; }
      x.from = fromIndex != null ? fromIndex : Math.max(0, nearestIndex(d.stops, refPoint(k)));
      x.to = nearestIndex(d.stops, B.query.to, x.from + 1);
      if (x.to < 0) x.to = d.stops.length - 1;
      B.preview = null;
      renderStops();
    }
    var stopsBox = h('div', { class: 'cb-stops' });
    function renderStops() {
      $(stopsBox).empty();
      if (!x.info || !x.dir) return;
      var dirSeg = x.info.directions.length > 1 ? h('div', { class: 'seg cb-dir', role: 'radiogroup', 'aria-label': '方向' }, x.info.directions.map(function (d) {
        var on = d.direction === x.dir.direction;
        var b = h('button', { type: 'button', role: 'radio', 'aria-checked': on ? 'true' : 'false', class: on ? 'is-on' : '' }, '往 ' + d.headsign);
        b.addEventListener('click', function () { setDir(d); clearPreview(); });
        return b;
      })) : h('p', { class: 'muted' }, '往 ' + x.dir.headsign);
      if (x.by === 'stop' && x.route) stopsBox.appendChild(h('p', { class: 'cb-picked' }, [h('b', null, x.route.route), h('span', { class: 'muted' }, '　' + (x.route.city_name || ''))]));
      stopsBox.appendChild(dirSeg);
      stopsBox.appendChild(stopSelects(x, x.dir.stops));
    }
    renderStops();
    wrap.appendChild(input);
    wrap.appendChild(results);
    wrap.appendChild(stopsBox);
    return wrap;
  }

  /** 上車站、下車站（下車站只能選上車站之後的站） */
  function stopSelects(x, stops, both) {
    var a = h('select', { class: 'cb-select', 'aria-label': '上車站' }, stops.map(function (s, i) { return option(i, s.name, i === x.from); }));
    var b = h('select', { class: 'cb-select', 'aria-label': '下車站' }, stops.map(function (s, i) {
      return h('option', { value: i, selected: i === x.to ? 'selected' : null, disabled: !both && i <= x.from ? 'disabled' : null }, s.name);
    }));
    a.addEventListener('change', function () {
      x.from = +a.value;
      if (!both && x.to <= x.from) x.to = Math.min(stops.length - 1, x.from + 1);
      [].forEach.call(b.options, function (o, i) { o.disabled = !both && i <= x.from; });
      b.value = x.to;
      clearPreview();
    });
    b.addEventListener('change', function () { x.to = +b.value; clearPreview(); });
    return h('div', { class: 'cb-pair' }, [field('上車', a), field('下車', b)]);
  }

  /** 捷運、輕軌：選路線 → 上車站、下車站（兩個方向都可以） */
  function metroEditor(l, k) {
    var x = l.metro;
    var wrap = h('div', { class: 'cb-body' });
    var sel = h('select', { class: 'cb-select', 'aria-label': '捷運路線' }, [option('', '選路線…', !x.line)]);
    var stationsBox = h('div', { class: 'cb-stops' });
    function fillLines(lines) {
      var groups = {};
      lines.forEach(function (ln) { (groups[ln.operator_name] = groups[ln.operator_name] || []).push(ln); });
      Object.keys(groups).forEach(function (g) {
        sel.appendChild(h('optgroup', { label: g }, groups[g].map(function (ln) { return option(ln.line_id, ln.name, x.line && x.line.line_id === ln.line_id); })));
      });
    }
    sel.addEventListener('change', function () {
      var ln = (B.lines || []).filter(function (z) { return z.line_id === sel.value; })[0];
      x.line = ln || null;
      x.stations = null;
      clearPreview();
      if (!ln) { $(stationsBox).empty(); return; }
      App.api(API, { action: 'metro_stations', line_id: ln.line_id }).then(function (r) {
        x.stations = r.stations;
        x.from = Math.max(0, nearestIndex(r.stations, refPoint(k)));
        var t = nearestIndex(r.stations.map(function (s, i) { return i === x.from ? { lat: 0, lon: 0 } : s; }), B.query.to);
        x.to = t < 0 ? (x.from ? 0 : 1) : t;
        renderStations();
      }, function (err) { App.toast(err.message); });
    });
    function renderStations() {
      $(stationsBox).empty();
      if (x.stations) stationsBox.appendChild(stopSelects(x, x.stations, true));
    }
    if (B.lines) fillLines(B.lines);
    else {
      var p = refPoint(k);
      App.api(API, { action: 'metro_lines', lat: p.lat.toFixed(4), lon: p.lon.toFixed(4) }).then(function (r) { B.lines = r.lines; fillLines(r.lines); });
    }
    renderStations();
    wrap.appendChild(field('路線', sel));
    wrap.appendChild(stationsBox);
    return wrap;
  }

  // ---------- 送出 ----------
  /** 每一段變成 API 要的格式；還沒選好的回傳錯誤訊息 */
  function payload() {
    var out = [];
    for (var k = 0; k < B.legs.length; k++) {
      var l = B.legs[k], n = '第 ' + (k + 1) + ' 段';
      if (l.mode === 'bike') {
        if (!l.bike.from || !l.bike.to) return n + '：請選借車站和還車站';
        if (l.bike.from.id === l.bike.to.id) return n + '：借車站和還車站要不一樣';
        out.push({ mode: 'bike', from_id: l.bike.from.id, to_id: l.bike.to.id });
      } else if (l.mode === 'bus') {
        var x = l.bus;
        if (!x.dir) return n + '：請輸入公車路線並選一個';
        out.push({ mode: 'bus', route_id: x.info.route_id, direction: x.dir.direction, from_id: x.dir.stops[x.from].id, to_id: x.dir.stops[x.to].id });
      } else if (l.mode === 'tra' || l.mode === 'thsr') {
        if (!l.rail.from || !l.rail.to) return n + '：請選上車站和下車站';
        if (l.rail.from.id === l.rail.to.id) return n + '：上車站和下車站要不一樣';
        out.push({ mode: l.mode, from_id: l.rail.from.id, to_id: l.rail.to.id });
      } else {
        var m = l.metro;
        if (!m.stations) return n + '：請選捷運路線';
        if (m.from === m.to) return n + '：上車站和下車站要不一樣';
        out.push({ mode: 'metro', line_id: m.line.line_id, from_id: m.stations[m.from].id, to_id: m.stations[m.to].id });
      }
    }
    return out;
  }
  function body(action) {
    var q = B.query, legs = payload();
    if (typeof legs === 'string') return legs;
    var p = function (x) { return { name: x.name, lat: x.lat, lon: x.lon }; };
    return { action: action, from: p(q.from), to: p(q.to), legs: legs, when: q.timeMode === 'now' ? null : q.when, arrive: q.timeMode === 'arrive', session: device() };
  }
  function showError(msg) {
    var el = document.querySelector('.cb-error');
    if (el) { el.textContent = msg || ''; el.hidden = !msg; }
  }
  function clearPreview() {
    B.preview = null;
    var old = document.querySelector('.cb-preview');
    if (old) old.replaceWith(previewBox());
    showError('');
  }

  function previewBox() {
    var j = B.preview;
    var btn = h('button', { type: 'button', class: j ? 'btn-primary' : 'btn-secondary cb-preview-btn' }, j ? '儲存並分享' : '預覽時間');
    btn.addEventListener('click', function () { j ? save(btn) : preview(btn); });
    return h('div', { class: 'cb-preview' }, j ? [
      h('div', { class: 'cb-sum' }, [h('b', null, F.time(j.depart) + ' → ' + F.time(j.arrive)), h('span', null, App.rules.minutesText(Math.round(j.duration / 60))),
        h('span', null, j.transfers ? '轉乘 ' + j.transfers + ' 次' : '免轉乘'), j.walk_m ? h('span', null, '步行 ' + F.distance(j.walk_m)) : null]),
      h('p', { class: 'muted cb-share-note' }, '存好後，起訖點附近的人規劃路線時也看得到（只有搭法，不會顯示是誰）。'),
      btn,
      h('button', { type: 'button', class: 'link-btn', onclick: function () { App.journey.openDetail(j); } }, '先看每一段的時間')
    ] : [btn]);
  }

  function preview(btn) {
    var b = body('preview');
    if (typeof b === 'string') return showError(b);
    btn.disabled = true;
    btn.textContent = '計算中…';
    App.api(API, b, { method: 'POST' }).then(function (r) {
      B.preview = r.journey;
      var old = document.querySelector('.cb-preview');
      if (old) old.replaceWith(previewBox());
      App.journey.drawJourney(r.journey);
      showError('');
    }, function (err) { btn.disabled = false; btn.textContent = '預覽時間'; showError(err.message); });
  }

  function save(btn) {
    var b = body('save');
    if (typeof b === 'string') return showError(b);
    btn.disabled = true;
    btn.textContent = '儲存中…';
    App.api(API, b, { method: 'POST' }).then(function (r) {
      var list = mine();
      if (!r.existing && list.indexOf(r.id) < 0) App.store.save('my-custom', [r.id].concat(list).slice(0, 50));
      App.toast(r.existing ? '已經有人存過一樣的搭法，幫你多算一次' : '已儲存，附近的人也看得到');
      App.journey.addCustom(r.journey);
      App.nav.done('builder');
      App.journey.openDetail(r.journey);
    }, function (err) { btn.disabled = false; btn.textContent = '儲存並分享'; showError(err.message); });
  }

  /** 有人照這條走：同一台裝置同一條一天只算一次 */
  function used(id) {
    var key = 'custom-used', today = F.localInput(new Date()).slice(0, 10);
    var m = App.store.load(key, {});
    if (m[id] === today) return;
    m[id] = today;
    App.store.save(key, m);
    App.api(API, { action: 'used', id: id }, { method: 'POST' }).then(null, function () {});
  }

  function remove(id, btn) {
    if (btn && !btn.dataset.armed) {
      btn.dataset.armed = '1';
      btn.textContent = '再按一次刪除';
      setTimeout(function () { if (btn) { delete btn.dataset.armed; btn.textContent = '刪除這條路線'; } }, 4000);
      return;
    }
    App.api(API, { action: 'delete', id: id, session: device() }, { method: 'POST' }).then(function () {
      App.store.save('my-custom', mine().filter(function (x) { return x !== id; }));
      App.journey.dropCustom(id);
      App.toast('已刪除');
      App.nav.done('detail');
      App.journey.renderList();
    }, function (err) { App.toast(err.message); });
  }

  App.custom = { open: open, used: used, remove: remove, device: device,
    isMine: function (id) { return mine().indexOf(id) >= 0; } };
})(window.App);
