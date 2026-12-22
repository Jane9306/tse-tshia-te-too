// 路線詳細頁與車站看板（都在面板裡打開，左上角「返回」回到原本的分頁）
//  - 公車整條路線：像「等公車」，每站幾分鐘到站、公車在哪一站，可以切換去返程（api/bus_sheet.php）
//  - 捷運整條線：像北捷 App，每站下一班車倒數、列車在哪、車廂擁擠度（api/metro_line.php）
//  - 臺鐵、高鐵這班車的時刻表（api/train.php）
//  - 車站看板：火車接下來的班次、捷運每個方向、公車每條路線幾分到站、YouBike 可借可還（api/board.php）
(function (App) {
  'use strict';

  var REFRESH = { bus: 20, metro: 15, train: 30, board: 20, flight: 60, airspace: 60, ship: 120, flightplan: 900 };
  var STATUS_TEXT = { 1: '尚未發車', 2: '交管不停', 3: '末班已過', 4: '今日停駛' };
  var CROWD = { 1: '舒適', 2: '普通', 3: '略擠', 4: '擁擠' };
  var ROW_H = 56;

  var current = null;  // 目前打開的頁面 { kind, params, dir, timer, token, data }
  var token = 0;

  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }

  // ---------- 共用 ----------
  function header(opts) {
    var back = h('button', { type: 'button', class: 'sheet-back', 'aria-label': '返回', onclick: function () { close(); } },
      App.icon('M15 5l-7 7 7 7'));
    var refresh = h('span', { class: 'sheet-updated', id: 'sheet-updated' });
    // 往下捲之後路線名稱還留在上面：「648 往臺北車站（青島）」＋更新時間＋資料依據；從行程點進來多「回上車站／看下車站」
    var mini = h('div', { class: 'sheet-mini', id: 'sheet-mini' });
    var jump = h('div', { class: 'sheet-jump', id: 'sheet-jump', hidden: true });
    return h('div', { class: 'sheet-top', 'data-drag': '' }, [back, mini, refresh, jump]);
  }
  /** 黏在上面的精簡標頭：badge（路線號）、title（往哪裡）、basis（{kind, text} 資料怎麼來的） */
  function setMini(badge, color, title, basis) {
    var el = document.getElementById('sheet-mini');
    if (!el) return;
    $(el).empty().append(badge ? h('span', { class: 'mini-badge', style: { '--c': color } }, badge) : null,
      h('span', { class: 'mini-title' }, title),
      basis ? h('span', { class: 'basis-tag is-' + basis.kind }, basis.text) : null);
    requestAnimationFrame(updateMini);
  }
  /** 大標題捲出畫面後才顯示精簡標頭（不要在最上面重複兩次） */
  function updateMini() {
    var top = document.querySelector('#view-sheet .sheet-top'), head = document.querySelector('#sheet-body .sheet-head');
    if (!top) return;
    var on = !head || head.getBoundingClientRect().bottom < top.getBoundingClientRect().bottom + 4;
    top.classList.toggle('show-mini', on);
  }
  document.addEventListener('scroll', function (e) { if (e.target && e.target.id === 'panel-body') updateMini(); }, true);

  /** 上車站／下車站的捷徑：有「上車」「下車」小標籤才出現 */
  function setJump() {
    var el = document.getElementById('sheet-jump');
    if (!el) return;
    var tags = [].slice.call(document.querySelectorAll('#sheet-body .ride-tag'));
    var on = tags.filter(function (t) { return t.textContent === '上車'; })[0], off = tags.filter(function (t) { return t.textContent === '下車'; })[0];
    $(el).empty();
    el.hidden = !(on || off);
    var go = function (tag) { return function () { scrollToRow(tag.closest('li')); }; };
    if (on) el.appendChild(h('button', { type: 'button', class: 'chip-btn', onclick: go(on) }, '回上車站'));
    if (off) el.appendChild(h('button', { type: 'button', class: 'chip-btn', onclick: go(off) }, '看下車站'));
  }
  function scrollToRow(row) {
    var box = document.getElementById('panel-body');
    if (!box || !row) return;
    var bar = document.querySelector('#view-sheet .sheet-top');
    var top = row.getBoundingClientRect().top - box.getBoundingClientRect().top + box.scrollTop - (bar ? bar.offsetHeight : 0) - 12;
    var smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (box.scrollTo) box.scrollTo({ top: Math.max(0, top), behavior: smooth ? 'smooth' : 'auto' }); else box.scrollTop = Math.max(0, top);
    row.classList.add('is-flash');
    setTimeout(function () { row.classList.remove('is-flash'); }, 1200);
  }
  /** 公車站序的欄名（只寫「各站下一班」，不放「不同車輛」的說明——使用者覺得公車不需要） */
  function busStopsHead() {
    return h('div', { class: 'stops-head' }, [h('b', null, '各站下一班')]);
  }
  /** 站序上面的欄名：每一站的分鐘數是「下一班到這站」，不一定是同一台車 */
  function stopsHead() {
    return h('div', { class: 'stops-head' }, [h('b', null, '各站下一班'), h('span', null, '各站可能是不同車輛，分鐘數不能相減')]);
  }

  function segmented(labels, active, onPick) {
    var wrap = h('div', { class: 'seg', role: 'tablist' });
    labels.forEach(function (label, i) {
      wrap.appendChild(h('button', { type: 'button', role: 'tab', class: 'seg-btn', 'aria-selected': i === active ? 'true' : 'false',
        onclick: function () { onPick(i); } }, label));
    });
    return wrap;
  }

  /** 公車到站時間：幾分、進站中、尚未發車…（回傳文字和樣式） */
  function busEta(stop) {
    if (stop.seconds != null && stop.seconds >= 0) {
      if (stop.seconds < 60) return { text: '進站中', cls: 'is-now' };
      if (stop.seconds < 180) return { text: '將到站', cls: 'is-soon' };
      return { text: Math.round(stop.seconds / 60) + ' 分', cls: '' };
    }
    if (stop.status === 1 && stop.next_time) return { text: stop.next_time, cls: 'is-idle' };
    if (stop.status && STATUS_TEXT[stop.status]) return { text: STATUS_TEXT[stop.status], cls: 'is-idle' };
    return { text: '—', cls: 'is-idle' };
  }

  /**
   * 這一站可以轉乘的（r12）：捷運各線（線色＋代碼）、臺鐵、高鐵、機場、碼頭、YouBike，像公車動態網站牌上的小圖示。
   * list 來自後端 transfers：[{kind, name, distance, lines?, count?}]
   */
  var XF_LABEL = { tra: '臺鐵', thsr: '高鐵', air: '機場', ferry: '碼頭', bike: 'YouBike' };
  var XF_GLYPH = { tra: 'tra', thsr: 'thsr', air: 'plane', ferry: 'ship', bike: 'bike' };
  function transferIcons(list) {
    if (!list || !list.length) return null;
    var items = [], words = [];
    list.forEach(function (t) {
      if (t.lines && t.lines.length) {
        t.lines.forEach(function (l) {
          items.push(h('span', { class: 'xf-line', style: { '--c': l.color || '#6E4BB0' }, title: l.name + '・' + t.name + '站 ' + t.distance + ' 公尺' }, l.code));
          words.push(l.name + '（' + t.name + '）');
        });
        return;
      }
      // 臺鐵、高鐵、機場、碼頭、YouBike：只放圓形圖示（站名、距離放在提示文字和螢幕閱讀器的說明）
      var g = App.modes.placeGlyph(t.kind === 'air' ? 'air' : t.kind);
      var glyph = App.vehicles && XF_GLYPH[t.kind] ? App.vehicles.glyph(XF_GLYPH[t.kind], '#FFFFFF', g.color, 11, true) : null;
      var tip = t.kind === 'bike' ? 'YouBike ' + (t.count || 1) + ' 站・最近 ' + t.distance + ' 公尺'
        : (XF_LABEL[t.kind] || '') + ' ' + t.name + '・' + t.distance + ' 公尺';
      items.push(h('span', { class: 'xf-mode is-icon', style: { '--c': g.color }, title: tip },
        glyph ? h('span', { class: 'xf-ico', 'aria-hidden': 'true' }, glyph) : (XF_LABEL[t.kind] || t.name).slice(0, 1)));
      words.push(t.kind === 'bike' ? 'YouBike ' + (t.count || 1) + ' 站' : (XF_LABEL[t.kind] || '') + t.name);
      return;
    });
    return h('span', { class: 'xfer', role: 'img', 'aria-label': '可以轉乘：' + words.join('、') }, items);
  }
  /** 公車小標籤：車牌＋時速＋車種（低地板、大復康巴士…） */
  function busTagContent(b, color) {
    return [App.vehicles ? h('span', { class: 'bus-tag-ico', 'aria-hidden': 'true' }, App.vehicles.glyph('bus', '#FFF', color, 11, true)) : null, b.plate,
      b.speed != null ? h('span', { class: 'bus-tag-meta' }, b.speed === 0 ? '停車' : b.speed + ' km/h') : null,
      b.car_type && b.car_type !== '一般' ? h('span', { class: 'bus-tag-type' }, b.car_type) : null];
  }

  /** 到站時間：live（北捷列車到站資訊）顯示到秒、每秒倒數；推估的只顯示幾分 */
  function waitText(seconds, live, src) {
    if (seconds == null) return { text: '—', cls: 'is-idle', label: '暫無到站資訊' };
    if (live) return liveText(seconds);
    var est = src === 'estimate';  // 依時刻表、班距推估：寫「約」
    if (seconds < 45) return { text: est ? '即將進站' : '進站', cls: 'is-now' };
    return { text: (est ? '約 ' : '') + Math.max(1, Math.round(seconds / 60)) + ' 分', cls: seconds < 150 ? 'is-soon' : '' };
  }
  var STALE_MS = 90000;  // 拿到資料超過 90 秒還沒更新：停止逐秒倒數，改顯示「約幾分」
  function liveText(seconds) {
    var s = Math.max(0, Math.round(seconds));
    if (s <= 10) return { text: '進站', cls: 'is-now' };
    var m = Math.floor(s / 60), r = s % 60;
    return { text: m ? m + ' 分 ' + (r < 10 ? '0' : '') + r + ' 秒' : r + ' 秒', cls: s < 150 ? 'is-soon' : '' };
  }
  /** 倒數的數字：記下拿到資料的時間，之後每秒自己減 */
  function countEl(seconds, live, extraClass, src) {
    var w = waitText(seconds, live, src);
    var el = h('span', { class: 'count ' + (extraClass || w.cls), title: w.label || null, 'aria-label': w.label || null }, w.text);
    if (live && seconds != null) {
      el.className += ' js-cd';
      el.dataset.eta = seconds;
      el.dataset.t0 = Date.now();
      if (extraClass) el.dataset.keep = extraClass;
    }
    return el;
  }
  setInterval(function () {
    var now = Date.now();
    if (document.hidden) return;
    document.querySelectorAll('.js-cd').forEach(function (el) {
      var left = Number(el.dataset.eta) - (now - Number(el.dataset.t0)) / 1000;
      if (now - Number(el.dataset.t0) > STALE_MS) {  // 資料舊了：不再假裝到秒
        var est = waitText(Math.max(0, left), false, 'estimate');
        el.textContent = est.text;
        el.className = 'count ' + (el.dataset.keep || est.cls) + ' is-stale';
        el.title = '即時資料超過一分半沒更新';
        return;
      }
      var w = liveText(left);
      if (el.textContent !== w.text) el.textContent = w.text;
      var cls = 'count js-cd ' + (el.dataset.keep || w.cls);
      if (el.className !== cls) el.className = cls;
    });
  }, 1000);

  function crowdBars(cars, prefix) {
    if (!cars || !cars.length) return null;
    var worst = Math.max.apply(null, cars);
    return h('span', { class: 'crowd', title: (prefix ? prefix + '列車的' : '') + '車廂擁擠度：' + cars.map(function (c) { return CROWD[c]; }).join('、') }, [
      h('span', { class: 'crowd-cars', 'aria-hidden': 'true' }, cars.map(function (c) { return h('i', { class: 'lv' + c }); })),
      h('span', { class: 'crowd-label lv' + worst }, CROWD[worst])
    ]);
  }

  function setUpdated(text) { $('#sheet-updated').removeClass('is-stale').text(text || ''); }

  function show() {
    App.showView('sheet');
    if (App.sheet) App.sheet.snap(App.sheet.isWide() ? 'half' : 'half');
  }

  /** 打開路線頁前的樣子：返回時回到同一個畫面、同一個捲動位置、同樣的面板高度和地圖視野 */
  var ret = null;
  function remember() {
    var vis = $('#panel-body > section').filter(function () { return !this.hidden; })[0];
    ret = { view: vis ? vis.dataset.view : App.state.tab, scroll: $('#panel-body').scrollTop(), focus: App.focusKey(document.activeElement),
      snap: App.sheet ? App.sheet.current() : null, map: App.map.saveView() };
  }

  /** 路線圖 → 車站看板：上一層記在 stack，返回時回到路線圖 */
  var stack = [];
  function navName() { return 'sheet' + stack.length; }

  function close(fromNav) {
    if (stack.length) {  // 從路線圖點進來的車站看板：回到路線圖
      if (fromNav !== true) App.nav.done(navName());
      var prev = stack.pop();
      stop();
      current = null;
      openSheet(prev.kind, prev.params, prev);
      return;
    }
    if (fromNav !== true) App.nav.done(navName());
    stop();
    current = null;
    clearFlightLayer();
    if (App.live) { App.live.clearRoute(); App.live.selectFlight(null); }
    var r = ret;
    ret = null;
    if (r && r.view !== 'sheet') {
      App.showView(r.view);
      if (App.sheet && r.snap) App.sheet.snap(r.snap);
      $('#panel-body').scrollTop(r.scroll);
      setTimeout(function () { $('#panel-body').scrollTop(r.scroll); }, 380);  // 面板高度動畫結束後再對一次
      App.map.restoreView(r.map);
      setTimeout(App.map.updateSize, 50);
      // 焦點回到打開看板的那個按鈕（找不到就放在面板上，不掉到頁首）
      if (!App.restoreFocus(r.focus)) { var pb = document.getElementById('panel-body'); if (pb) { if (!pb.hasAttribute('tabindex')) pb.setAttribute('tabindex', '-1'); pb.focus({ preventScroll: true }); } }
    } else {
      App.showView(App.state.tab);
      App.layout();
    }
  }

  function stop() {
    if (current && current.timer) clearTimeout(current.timer);
  }
  function focusSheetTitle() {
    var t = document.querySelector('#view-sheet h2, #view-sheet .sheet-title');
    if (t) { if (!t.hasAttribute('tabindex')) t.setAttribute('tabindex', '-1'); t.focus({ preventScroll: true }); }
  }

  function schedule(fn) {
    var c = current;
    if (!c) return;
    clearTimeout(c.timer);
    c.timer = setTimeout(function () { if (current === c && !document.hidden) fn(); else if (current === c) schedule(fn); }, REFRESH[c.kind] * 1000);
  }

  /** 第一次載入完才移動地圖；如果使用者在載入時已經自己拖過地圖，就不要把鏡頭拉走 */
  function autoFit(fn) { if (!current || !App.map.movedSince(current.openedAt)) fn(); }

  function errorBox(msg, retry) {
    return h('div', { class: 'sheet-error' }, [h('p', null, msg), retry ? h('button', { type: 'button', class: 'pop-btn', onclick: retry }, '再試一次') : null]);
  }

  function open(kind, params, nested) {
    if (!current) { remember(); stack = []; }
    else if (nested) stack.push({ kind: current.kind, params: current.params, dir: current.dir, scroll: $('#panel-body').scrollTop(), focus: App.focusKey(document.activeElement) });
    App.nav.push(navName(), function () { if (current) close(true); });
    stop();
    current = { kind: kind, params: params, dir: params.direction || 0, token: ++token, timer: null, data: null, openedAt: Date.now() };
    var $sec = $('#view-sheet').empty().append(header(), h('div', { class: 'sheet-body', id: 'sheet-body' }, h('p', { class: 'sheet-loading' }, '讀取中…')));
    show();
    load();
    return $sec;
  }
  /** 回到上一層（不再記一次、不再推一筆歷史） */
  function openSheet(kind, params, prev) {
    current = { kind: kind, params: params, dir: prev.dir || 0, token: ++token, timer: null, data: null, openedAt: Date.now(), restoreScroll: prev.scroll, restoreFocus: prev.focus };
    $('#view-sheet').empty().append(header(), h('div', { class: 'sheet-body', id: 'sheet-body' }, h('p', { class: 'sheet-loading' }, '讀取中…')));
    show();
    load();
  }
  /** 路線圖上點某一站：打開那一站的看板（上一層是路線圖） */
  function stationBoard(place) {
    if (!place || !place.id) return;
    App.board.open(place, true);
  }

  function load() {
    var c = current;
    if (!c) return;
    var req;
    if (c.kind === 'bus') req = App.api('bus_sheet.php', { city: c.params.city, route: c.params.route, route_id: c.params.routeId || '', stop: c.params.ride ? c.params.ride.from || '' : '' });
    else if (c.kind === 'metro') req = App.api('metro_line.php', { operator: c.params.operator, line: c.params.line });
    else if (c.kind === 'train') req = App.api('train.php', { system: c.params.system, no: c.params.no });
    else if (c.kind === 'flight' || c.kind === 'airspace') req = App.api('flights.php', {});
    else if (c.kind === 'ship') req = App.api('ships.php', {});
    else if (c.kind === 'flightplan') req = App.api('air_info.php', { flight: c.params.flight });
    else req = App.api('board.php', c.params.lat != null && /^(bus|bike):/.test(c.params.id || '') ? { id: c.params.id, name: c.params.name || '', lat: c.params.lat, lon: c.params.lon } : { id: c.params.id });
    req.then(function (data) {
      if (current !== c) return;
      var first = !c.data;
      c.data = data;
      c.okAt = new Date().toISOString();
      render(first);
      if (first && c.restoreScroll != null) { $('#panel-body').scrollTop(c.restoreScroll); c.restoreScroll = null; }  // 從車站看板回到路線圖：同一個位置
      if (first && c.restoreFocus) { if (!App.restoreFocus(c.restoreFocus, document.getElementById('view-sheet'))) focusSheetTitle(); c.restoreFocus = null; }
      else if (first) scrollToRide();
      setUpdated(App.fmt.time(c.okAt) + ' 更新');
      schedule(load);
    }, function (err) {
      if (current !== c) return;
      if (!c.data) $('#sheet-body').empty().append(errorBox(err.loading ? err.message : '讀取失敗：' + err.message, load));
      else {  // 保留上次的資料，寫清楚是幾點的、現在連不上
        $('#sheet-updated').empty().addClass('is-stale').append(
          document.createTextNode('顯示 ' + App.fmt.time(c.okAt) + ' 的資料・更新失敗 '),
          h('button', { type: 'button', class: 'link-btn', onclick: function () { $('#sheet-updated').removeClass('is-stale'); load(); } }, '重試'));
      }
      schedule(load);
    });
  }

  function render(first) {
    App.keepFocus('#view-sheet', function () { draw(first); });  // 每 15–30 秒自動更新、切換方向時：鍵盤焦點留在原本的按鈕
  }
  function draw(first) {
    var c = current;
    var body = $('#sheet-body');
    var scroll = $('#panel-body').scrollTop();
    if (c.kind === 'bus') renderBus(body, c, first);
    else if (c.kind === 'metro') renderMetro(body, c, first);
    else if (c.kind === 'train') renderTrain(body, c, first);
    else if (c.kind === 'flight') renderFlight(body, c, first);
    else if (c.kind === 'airspace') renderAirspace(body, c, first);
    else if (c.kind === 'ship') renderShip(body, c, first);
    else if (c.kind === 'flightplan') renderFlightPlan(body, c, first);
    else renderBoard(body, c, first);
    if (!first) $('#panel-body').scrollTop(scroll);
  }

  // ---------- 公車整條路線 ----------
  function renderBus(body, c, first) {
    var d = c.data;
    var dirs = d.directions;
    if (!dirs.length) { body.empty().append(errorBox('找不到這條路線的站牌')); return; }
    if (first && c.params.ride && !c.dirPicked) {  // 從行程點進來：選「上車站在下車站前面」的那個方向（只有一開始；使用者自己切了就照他的）
      var hit = -1;  // 主線優先；主線沒有這一段才用附屬路線（區間、繞駛）
      dirs.forEach(function (x, i) { if (hit < 0 && rideRange({ stations: x.stops }, c.params.ride)) hit = i; });
      if (hit >= 0) c.dir = hit;
    }
    if (c.dir >= dirs.length) c.dir = 0;
    var dir = dirs[c.dir];
    var color = App.modes.info('bus').color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, d.route),
      h('div', { class: 'sheet-title' }, [h('h2', null, '往 ' + dir.headsign), h('p', { class: 'muted' }, [d.city === 'InterCity' ? '公路客運' : '公車', d.operator].filter(Boolean).join('・'))])
    ]);
    var seg = dirs.length > 1 ? segmented(dirs.map(function (x) { return x.label || '往 ' + x.headsign; }), c.dir, function (i) {
      c.dir = i; c.dirPicked = true; render(true);
    }) : null;
    var list = h('ol', { class: 'stops', style: { '--c': color } });
    var firstBus = null;
    dir.stops.forEach(function (st, i) {
      var eta = busEta(st);
      var buses = (st.buses || []).map(function (b) {
        return h('span', { class: 'bus-tag' }, busTagContent(b, color));
      });
      if (buses.length && firstBus === null) firstBus = i;
      list.appendChild(h('li', { class: 'stop' + (buses.length ? ' has-bus' : ''), role: 'button', tabindex: '0', 'aria-label': st.name + '：看這一站的看板',
        onclick: function () { App.map.flyTo(st.lon, st.lat, 16); stationBoard({ id: 'bus:' + st.id, name: st.name, kind: 'bus', lat: st.lat, lon: st.lon }); } }, [
        h('span', { class: 'eta ' + eta.cls }, eta.text),
        h('span', { class: 'stop-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'stop-name' }, [h('span', null, st.name), transferIcons(st.transfers), buses.length ? h('span', { class: 'bus-tags' }, buses) : null])
      ]));
    });
    var coach = d.operator && (d.city === 'InterCity' || /^\d{4}/.test(c.params.route || '')) ? App.tickets.coach(d.operator) : null;
    // 這個方向行駛中的車（車牌），點了跳到那一站
    var running = [];
    dir.stops.forEach(function (st, i) { (st.buses || []).forEach(function (b) { running.push({ bus: b, plate: b.plate, stop: st, i: i }); }); });
    var fleet = running.length ? h('div', { class: 'bus-fleet', style: { '--c': color } }, [h('span', { class: 'bus-fleet-label' }, '行駛中 ' + running.length + ' 輛')].concat(running.map(function (r) {
      return h('button', { type: 'button', class: 'bus-tag is-btn', title: '在 ' + r.stop.name + ' 附近', onclick: function () {
        var li = list.children[r.i];
        if (li) $('#panel-body').scrollTop(li.offsetTop - 120);
        App.map.flyTo(r.stop.lon, r.stop.lat, 16);
      } }, busTagContent(r.bus, color));
    }))) : h('p', { class: 'bus-fleet is-empty' }, '這個方向現在沒有行駛中的車（或這條路線沒有即時位置）');
    var table = busTimetable(d.timetable, dir.direction != null ? dir.direction : c.dir, c, dir.stops[0]);
    var rideBus = c.params.ride ? rideRange({ stations: dir.stops }, c.params.ride) : null;
    var rideNoteBus = c.params.ride ? rideNote({ stations: dir.stops, headsign: dir.headsign }, c.params.ride,
      dirs.map(function (x) { return { stations: x.stops, headsign: x.headsign }; })) : null;
    body.empty().append(head, coach, seg, fleet, rideNoteBus, table, busStopsHead(), list);
    if (rideBus) {
      $(list).children('li.stop').each(function (i) { if (i >= rideBus[0] && i <= rideBus[1]) this.classList.add('is-ride'); });
      tagRide(list, 'li.stop', '.stop-name > span:first-child', rideBus);
    }
    var anyLive = dir.stops.some(function (st) { return st.seconds != null && st.seconds >= 0; });
    setMini(d.route, color, '往 ' + dir.headsign, anyLive ? { kind: 'live-est', text: '即時到站預估' } : { kind: 'timetable', text: '暫無即時・看時刻表' });
    setJump();
    if (first) {
      var coords = dir.shape && dir.shape.length > 1 ? dir.shape : dir.stops.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, dir.stops, color);
      autoFit(function () { App.map.fitPoints(coords); });
      var target = list.children[Math.max(0, (firstBus || 0) - 1)];
      if (target && firstBus) $('#panel-body').scrollTop(target.offsetTop - 120);
    }
  }

  /**
   * 從行程點進來（路線動態、捷運路線圖、列車時刻表）：直接捲到上車站，不用從第一站往下找。
   * 上車站放在上面那條（返回列）下面、前面多露一站當參考；整條線還是可以往上捲。
   */
  function scrollToRide() {
    var box = document.getElementById('panel-body');
    var el = document.querySelector('#sheet-body .is-ride') || document.querySelector('#sheet-body .is-here');
    if (!box || !el) return;
    var prev = el.previousElementSibling;
    var anchor = prev && /\b(stop|station)\b/.test(prev.className) ? prev : el;
    var bar = document.querySelector('#view-sheet .sheet-top');
    var top = anchor.getBoundingClientRect().top - box.getBoundingClientRect().top + box.scrollTop - (bar ? bar.offsetHeight : 0) - 8;
    var smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    // 等版面排好（手機面板展開的動畫）再捲
    requestAnimationFrame(function () {
      if (box.scrollTo) box.scrollTo({ top: Math.max(0, top), behavior: smooth ? 'smooth' : 'auto' });
      else box.scrollTop = Math.max(0, top);
    });
  }

  /** 從行程點進來的路線圖：標出這次搭乘的區間（整條線還是看得到） */
  function rideRange(dir, ride) {
    var norm = function (x) { return String(x || '').replace(/臺/g, '台').replace(/(車站|站)$/, ''); };
    var names = dir.stations.map(function (s) { return norm(s.name); });
    var a = names.indexOf(norm(ride.from)), b = names.indexOf(norm(ride.to));
    return a >= 0 && b >= 0 && a < b ? [a, b] : null;
  }
  /**
   * 「這次搭乘」說明。dirs：這條路線（這個支線）所有方向——只有在別的方向真的找得到這一段時，才叫使用者切換；
   * 每個方向、每個支線都找不到：路線資料缺了這一段，直接列出行程本身的站序，不叫人去切不存在的選項。
   */
  function rideNote(dir, ride, dirs, label) {
    var r = rideRange(dir, ride);
    if (r) return h('p', { class: 'ride-note' }, [h('b', null, '這次搭乘'), '：' + ride.from + ' → ' + ride.to + '（' + (r[1] - r[0]) + ' 站），下面以底色標出；整條線都可以捲動查看']);
    var other = (dirs || []).filter(function (x) { return x !== dir && rideRange(x, ride); })[0];
    if (other) return h('p', { class: 'ride-note' }, '這次搭乘：' + ride.from + ' → ' + ride.to + '（在「往 ' + other.headsign + '」，可以切換上面的方向）');
    var stops = ride.stops || [];
    return h('div', { class: 'ride-note is-missing', role: 'note' }, [
      h('p', null, [h('b', null, '這次搭乘'), '：' + ride.from + ' → ' + ride.to + '。路線資料裡找不到這一段' + (label ? '（' + label + '）' : '') + '，先列出行程本身的停靠站：']),
      stops.length ? h('ol', { class: 'ride-own' }, stops.map(function (st) {
        return h('li', null, [st.time ? h('time', null, App.fmt.time(st.time)) : null, h('span', null, st.name)]);
      })) : null
    ]);
  }
  function markRide(list, dir, ride) {
    var r = rideRange(dir, ride);
    if (!r) return;
    $(list).children('li.station').each(function (i) { if (i >= r[0] && i <= r[1]) this.classList.add('is-ride'); });
    tagRide(list, 'li.station', '.station-label', r);
  }
  /** 上車站、下車站的名字後面加小標籤 */
  function tagRide(list, rowSel, nameSel, r) {
    var rows = $(list).children(rowSel);
    [[r[0], '上車'], [r[1], '下車']].forEach(function (x) {
      var name = rows.eq(x[0]).find(nameSel)[0];
      if (name) name.appendChild(h('span', { class: 'ride-tag' }, x[1]));
    });
  }

  /** 起點站的發車時刻表：一班一班的時間，或「幾點到幾點、幾分一班」；先標出下一班 */
  var WD_NAME = ['週日', '週一', '週二', '週三', '週四', '週五', '週六'];
  /**
   * 今天（台灣時間）用哪一組班表：看每組的 days（1＝週一…7＝週日），同一天有好幾組時選天數少的（平日優先於每日）。
   * 舊資料沒有 days：用「平日／假日／每日／週X」文字判斷。都看不出來回傳 -1（不猜）。
   * 國定假日沒有資料可判斷，照星期幾選；畫面上寫出用的是哪一組，可以自己切換。
   */
  function busTodayGroup(groups, tp) {
    var iso = tp.wd === 0 ? 7 : tp.wd;
    var best = -1, bestN = 99;
    groups.forEach(function (g, i) {
      var days = g.days && g.days.length ? g.days : labelDays(g.day);
      if (days.indexOf(iso) >= 0 && days.length < bestN) { best = i; bestN = days.length; }
    });
    return best;
  }
  function labelDays(label) {
    label = String(label || '');
    if (/每日|每天|全週/.test(label)) return [1, 2, 3, 4, 5, 6, 7];
    if (/平日/.test(label)) return [1, 2, 3, 4, 5];
    if (/假日|週末/.test(label)) return [6, 7];
    var m = label.replace(/(至|到|、)(?:週|周|星期|禮拜)/g, '$1').match(/(?:週|周|星期|禮拜)([一二三四五六日天至到、]+)/);
    if (!m) return [];
    var out = [], ch = m[1].split('');
    var num = function (c) { return '一二三四五六'.indexOf(c) + 1 || ('日天'.indexOf(c) >= 0 ? 7 : 0); };
    ch.forEach(function (c, i) {
      if (num(c)) out.push(num(c));
      else if ((c === '至' || c === '到') && out.length && num(ch[i + 1] || '')) for (var d = out[out.length - 1] + 1; d < num(ch[i + 1]); d++) out.push(d);
    });
    return out;
  }
  function busTimetable(tt, direction, c, origin) {
    var groups = tt && tt[direction];
    if (!groups || !groups.length) return null;
    var tp = App.rules.taipei(Date.now());  // 台灣時間（裝置設別的時區也一樣）
    var nowHM = tp.hm;
    var order = function (t) { var hh = +t.slice(0, 2); return (hh < 4 ? hh + 24 : hh) * 60 + (+t.slice(3, 5)); };
    var todayIdx = busTodayGroup(groups, tp);
    c.ttDay = c.ttDay == null || c.ttDay >= groups.length ? (todayIdx < 0 ? 0 : todayIdx) : c.ttDay;
    var g = groups[c.ttDay];
    // 凌晨 0–4 點：只有深夜班算「已經開走」，白天的班次都還沒到（例如 01:09 時，06:00 是今天的首班車）
    var small = tp.hh < 4;
    var isPast = function (t) { return order(t) < order(nowHM) && (!small || order(t) >= 24 * 60); };
    var next = null, first = false;
    if (c.ttDay === todayIdx && g.times) {
      next = g.times.filter(function (t) { return !isPast(t) && (!small || order(t) >= 24 * 60); })[0] || null;
      if (!next && small) { next = g.times[0] || null; first = !!next; }
      if (!next) next = null;
    }
    var isToday = c.ttDay === todayIdx;
    var summary = !isToday ? (todayIdx < 0 ? '看不出今天用哪個班表，請自己選' : '不是今天的班表')
      : g.times ? (next ? (first ? '首班 ' + next + ' 從起點發車' : '下一班 ' + next + ' 從起點發車') : '今天的班次已經發完') : '依班距發車';
    var dayText = g.day + (isToday ? '（今天' + WD_NAME[tp.wd] + '）' : '');
    // 起點站預估要發車的那台車（TDX 到站預估有給車牌才有）
    if (isToday && origin && origin.plate) summary += '・車牌 ' + origin.plate + (origin.plate_info && origin.plate_info.car_type && origin.plate_info.car_type !== '一般' ? '（' + origin.plate_info.car_type + '）' : '');
    var low = g.low && g.low.length ? g.low : null;
    var days = groups.length > 1 ? h('div', { class: 'tt-days' }, groups.map(function (x, i) {
      return h('button', { type: 'button', class: 'tt-day' + (i === c.ttDay ? ' is-on' : ''), 'aria-pressed': String(i === c.ttDay), onclick: function (e) { e.preventDefault(); c.ttDay = i; c.ttOpen = true; render(false); } }, x.day + (i === todayIdx ? '・今天' : ''));
    })) : null;
    var content = [];
    if (g.times) {
      content.push(h('div', { class: 'tt-grid' }, g.times.map(function (t) {
        var past = c.ttDay === todayIdx && isPast(t);
        var isLow = low && low.indexOf(t) >= 0;
        return h('span', { class: 'tt-time' + (past ? ' is-past' : '') + (t === next ? ' is-next' : '') + (isLow ? ' is-low' : ''), title: isLow ? '低地板公車' : null }, t);
      })));
    }
    if (g.bands) {
      content.push(h('ul', { class: 'tt-bands' }, g.bands.map(function (b) {
        return h('li', null, [h('span', null, b[0] + '–' + b[1]), h('b', null, b[2] === b[3] ? '每 ' + b[2] + ' 分一班' : '每 ' + b[2] + '–' + b[3] + ' 分一班')]);
      })));
    }
    var box = h('details', { class: 'tt card', open: !!c.ttOpen }, [
      h('summary', null, [h('b', null, '發車時刻表'), h('span', { class: 'muted' }, dayText + '・' + summary)]),
      days, h('p', { class: 'fineprint' }, '起點站的發車時間；中途站要再加上行車時間' + (low ? '；底線的是低地板公車' : ''))].concat(content));
    box.addEventListener('toggle', function () { c.ttOpen = box.open; });
    return box;
  }

  // ---------- 捷運整條線 ----------
  /**
   * 一開始顯示哪個支線：
   *   從行程點進來：上下車站（而且先後順序對）都在的支線；兩個支線都有（共用段）時，再看行程的終點方向（headsign）
   *   從列車點進來：那班車開往的支線（往共用端的車每個支線都有，分不出來就不換）
   *   從搜尋點進來（station）：有這一站的支線
   */
  function pickBranch(branches, params) {
    var hs = params.headsign || (params.ride && params.ride.headsign) || '';
    var byHead = function (list) {
      var hit = list.filter(function (i) { return branches[i].directions.some(function (x) { return x.headsign === hs; }); });
      return hit.length === 1 ? hit[0] : list[0];
    };
    if (params.ride) {
      var fit = [];
      branches.forEach(function (b, i) { if (b.directions.some(function (x) { return rideRange(x, params.ride); })) fit.push(i); });
      if (fit.length) return byHead(fit);
    }
    if (params.station) {
      var has = [];
      branches.forEach(function (b, i) { if (b.directions[0].stations.some(function (st) { return st.name === params.station; })) has.push(i); });
      if (has.length) return byHead(has);
    }
    if (hs) {
      var heads = [];
      branches.forEach(function (b, i) { if (b.directions.some(function (x) { return x.headsign === hs; })) heads.push(i); });
      if (heads.length === 1) return heads[0];
    }
    return 0;
  }

  function renderMetro(body, c, first) {
    var d = c.data;
    // 有分岔的線（中和新蘆線的迴龍、蘆洲）：先選支線，再選方向。支線的第一個方向往支線末端、第二個往共用的那一端，
    // 所以換支線時「往南勢角」還是「往南勢角」
    var branches = d.branches && d.branches.length > 1 ? d.branches : null;
    if (branches && c.branch == null) {
      c.branch = pickBranch(branches, c.params);
    }
    var dirList = branches ? branches[c.branch].directions : d.directions;
    if (first && !c.dirPicked && c.dir === 0) {
      if (c.params.ride && dirList.some(function (x) { return rideRange(x, c.params.ride); })) {  // 從行程點進來：上車站在下車站前面的方向
        dirList.forEach(function (x, i) { if (rideRange(x, c.params.ride)) c.dir = i; });
      } else if (c.params.headsign) {  // 從列車點進來：先顯示那班車的方向（只有一開始）
        dirList.forEach(function (x, i) { if (x.headsign === c.params.headsign) c.dir = i; });
      }
    }
    var dir = dirList[c.dir] || dirList[0];
    var color = d.color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'line-badge', style: { '--c': color } }, d.line),
      h('div', { class: 'sheet-title' }, [h('h2', null, d.name), h('p', { class: 'muted' }, d.operator_name)])
    ]);
    var seg = segmented(dirList.map(function (x) { return '往 ' + x.headsign; }), c.dir, function (i) { c.dir = i; c.dirPicked = true; render(true); });
    var bseg = null;
    if (branches) {
      bseg = segmented(branches.map(function (b) { return b.label; }), c.branch, function (i) { c.branch = i; c.dirPicked = true; render(true); });
      bseg.classList.add('seg-branch');
      bseg.setAttribute('aria-label', '選支線');
    }
    var list = h('ol', { class: 'stations', style: { '--c': color, '--row': ROW_H + 'px' } });
    // 列車的擁擠度寫在它「下一站」那一行的站名後面，不疊在字上
    var crowdAt = {};
    dir.trains.forEach(function (t) {
      if (!t.crowd || !t.crowd.length) return;
      var next = Math.max(0, Math.min(dir.stations.length - 1, Math.ceil(t.pos - 0.001)));
      if (!crowdAt[next]) crowdAt[next] = t.crowd;
    });
    var lightRail = App.vehicles.kind('metro', { operator: d.operator, operator_name: d.operator_name }) === 'lightrail';
    dir.stations.forEach(function (st, i) {
      var count = countEl(st.eta, st.eta_live, null, st.eta_src);
      var lv = st.typical ? Math.min(4, Math.max(1, Math.round(st.typical))) : null;
      var tag = crowdAt[i] ? crowdBars(crowdAt[i], '下一班')
        : lv ? h('span', { class: 'typical lv' + lv, title: '平常這個時候的車廂擁擠度' }, '通常' + CROWD[lv]) : null;
      list.appendChild(h('li', { class: 'station', role: 'button', tabindex: '0', 'aria-label': st.name + '：看這一站的看板',
        onclick: function () { App.map.flyTo(st.lon, st.lat, 15); stationBoard({ id: 'metro:' + d.operator + ':' + st.id, name: st.name, kind: lightRail ? 'lightrail' : 'metro', lat: st.lat, lon: st.lon }); } }, [
        h('span', { class: 'station-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'station-name' }, [h('span', { class: 'station-label' }, st.name), transferIcons(st.transfers), tag]),
        count
      ]));
    });
    // 列車：只在路線上畫一個圓形車頭，位置用「第幾站之間」換算成高度
    dir.trains.forEach(function (t) {
      var top = t.pos * ROW_H + ROW_H / 2;
      list.appendChild(h('span', { class: 'train-mark' + (t.source === 'live' ? '' : ' is-est'), style: { top: top + 'px' },
        title: '往 ' + t.headsign }, h('span', { class: 'train-ico', 'aria-hidden': 'true' }, App.vehicles.glyph(lightRail ? 'lightrail' : 'metro', color, '#FFF', 15, true))));
    });
    var service = (dir.first_train || dir.headway_min) ? h('p', { class: 'metro-service' }, [
      dir.first_train ? h('span', null, ['首班 ', h('b', null, dir.first_train)]) : null,
      dir.last_train ? h('span', null, ['末班 ', h('b', null, dir.last_train)]) : null,
      dir.first_train && dir.origin ? h('span', { class: 'metro-service-note' }, '（' + dir.origin + '站發車時間）') : null,
      dir.headway_min && dir.service !== 'closed' ? h('span', null, ['現在約 ', h('b', null, dir.headway_min + ' 分'), ' 一班' + (dir.headway_assumed ? '（估計）' : '')]) : null
    ]) : null;
    // 頁首直接說現在的狀態：非營運時段、暫無到站資訊（判斷不了不說停駛）
    var state = dir.service === 'closed'
      ? h('p', { class: 'sheet-state is-closed', role: 'status' }, '目前非營運時段' + (dir.first_train ? '，下一班首班 ' + dir.first_train + '（' + (dir.origin || '起站') + '發車）' : '')
        + (dir.service_basis === 'assumed' ? '。依一般營運時間推估' : ''))
      : !dir.has_eta ? h('p', { class: 'sheet-state', role: 'status' }, '暫無到站資訊' + (d.live ? '' : '（這條線沒有即時看板，時刻表也推不出下一班）')) : null;
    var allDirs = branches ? [].concat.apply([], branches.map(function (b) { return b.directions; })) : dirList;
    var ride = c.params.ride ? rideNote(dir, c.params.ride, allDirs) : null;
    var note = d.live ? null : h('p', { class: 'fineprint' }, dir.service === 'closed' ? '' : '到站時間依時刻表或班距推估，寫「約」');
    body.empty().append(head, bseg, seg, state, service, ride, stopsHead(), list, note);
    if (ride) markRide(list, dir, c.params.ride);
    else if (c.params.station) {  // 從車站頁「整條線」接過來：標出這一站，打開時捲到這裡
      var norm = function (x) { return String(x || '').replace(/臺/g, '台').replace(/(車站|站)$/, ''); };
      dir.stations.forEach(function (st, i) {
        if (norm(st.name) !== norm(c.params.station)) return;
        var li = list.children[i];
        li.classList.add('is-here');
        var lab = li.querySelector('.station-label');
        if (lab) lab.appendChild(h('span', { class: 'ride-tag' }, '這一站'));
      });
    }
    var srcs = dir.stations.map(function (st) { return st.eta != null ? st.eta_src : null; }).filter(Boolean);
    var liveN = srcs.filter(function (x) { return x !== 'estimate'; }).length;
    setMini(d.line, color, '往 ' + dir.headsign, liveN ? { kind: 'live-est', text: liveN < srcs.length ? '即時到站預估（部分站推估）' : '即時到站預估' }
      : srcs.length ? { kind: 'timetable', text: dir.headway_assumed ? '依班距推估' : '依時刻表／班距推估' } : null);
    setJump();
    if (first) {
      var coords = dir.shape && dir.shape.length > 1 ? dir.shape : dir.stations.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, dir.stations, color);
      autoFit(function () { App.map.fitPoints(coords); });
    }
  }

  // ---------- 臺鐵、高鐵時刻表 ----------
  function renderTrain(body, c, first) {
    var r = c.data;
    var color = App.modes.info(c.params.system).color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, r.no),
      h('div', { class: 'sheet-title' }, [h('h2', null, r.type + '　往 ' + r.to),
        h('p', { class: 'muted' }, r.phase === 'before' ? '還沒發車：' + (r.stops[0] ? r.stops[0].dep + ' 從' + r.stops[0].name + '出發' : '')
          : r.phase === 'after' ? '今天這班已經到終點' : r.delay == null ? '依時刻表' : Number(r.delay) > 0 ? '晚 ' + r.delay + ' 分' : '準點')])
    ]);
    var tickets = App.tickets.rail(c.params.system);
    var list = h('ol', { class: 'stops is-train', style: { '--c': color } });
    r.stops.forEach(function (st) {
      var planned = st.dep && st.arr && st.dep !== st.arr ? st.arr + '–' + st.dep : (st.dep || st.arr || '');
      list.appendChild(h('li', { class: 'stop' + (st.passed ? ' is-passed' : '') + (st.here ? ' is-here' : ''), onclick: function () { App.map.flyTo(st.lon, st.lat, 14); } }, [
        h('span', { class: 'eta' }, [h('time', null, planned), st.est && st.est !== st.arr ? h('time', { class: 'late' }, st.est) : null]),
        h('span', { class: 'stop-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'stop-name' }, st.name)
      ]));
    });
    var rideTrain = c.params.ride ? rideRange({ stations: r.stops }, c.params.ride) : null;
    var rideNoteTrain = rideTrain ? h('p', { class: 'ride-note' }, [h('b', null, '這次搭乘'), '：' + c.params.ride.from + ' → ' + c.params.ride.to
      + '（' + (rideTrain[1] - rideTrain[0]) + ' 站），下面以底色標出']) : null;
    body.empty().append(head, tickets, rideNoteTrain, list);
    if (rideTrain) {
      $(list).children('li.stop').each(function (i) { if (i >= rideTrain[0] && i <= rideTrain[1]) this.classList.add('is-ride'); });
      tagRide(list, 'li.stop', '.stop-name', rideTrain);
    }
    setMini(r.no, color, r.type + ' 往 ' + r.to, r.delay != null && r.phase !== 'before' ? { kind: 'live-est', text: '時刻表＋即時誤點' } : { kind: 'timetable', text: '依逐班時刻表' });
    setJump();
    if (r.pos != null) {  // 列車在哪兩站之間：畫一台車＋時速
      var rows = list.querySelectorAll('.stop');
      var i = Math.min(Math.floor(r.pos), rows.length - 1), f = r.pos - i;
      var ya = rows[i].offsetTop + rows[i].offsetHeight / 2;
      var yb = rows[Math.min(i + 1, rows.length - 1)].offsetTop + rows[Math.min(i + 1, rows.length - 1)].offsetHeight / 2;
      var y = (ya + f * (yb - ya)) + 'px';
      // 車頭畫在路線上，時速放在右邊空白處，不蓋到站名
      list.appendChild(h('span', { class: 'train-now', style: { top: y } },
        h('span', { class: 'train-ico' }, App.vehicles.glyph(c.params.system, color, '#FFF', 15, true))));
      list.appendChild(h('span', { class: 'train-speed', style: { top: y } }, r.speed ? r.speed + ' km/h' : '停車中'));
    }
    if (first) {
      var coords = (r.passed || []).concat((r.ahead || []).slice(1));
      if (coords.length < 2) coords = r.stops.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, r.stops, color, r.stops.filter(function (s) { return s.passed; }).length);
      autoFit(function () { App.map.fitPoints(coords); });
    }
  }

  // ---------- 車站看板 ----------
  function renderBoard(body, c, first) {
    var d = c.data;
    var place = d.place;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      (function () {
        var g = App.modes.placeGlyph(place.kind);
        return h('span', { class: 'place-glyph', style: { '--c': g.color, color: g.ink } }, App.placeIcon(place.kind, g, 26) || g.glyph);
      })(),
      h('div', { class: 'sheet-title' }, [h('h2', null, place.name), h('p', { class: 'muted' }, App.modes.placeDetail(place))])
    ]);
    var actions = h('div', { class: 'board-actions' }, [
      h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () { App.emit('pick', 'from', place); close(); App.setTab('search'); } }, '從這裡出發'),
      h('button', { type: 'button', class: 'pop-btn', onclick: function () { App.emit('pick', 'to', place); close(); App.setTab('search'); } }, '到這裡')
    ]);
    var content;
    if (d.rail) content = railRows(d.rail, place.kind);
    else if (d.metro) content = metroRows(d.metro, place);
    else if (d.bus) content = busRows(d.bus, d.error);
    else if (d.bike) content = bikeBox(d.bike);
    else if (d.air) content = airRows(d.air, c);
    else if (d.port) content = portRows(d.port);
    else content = h('p', { class: 'muted' }, d.error || '這個站點沒有即時資料');
    var xfList = d.transfers && d.transfers.length ? d.transfers : d.metro && d.metro.transfers && d.metro.transfers.length ? d.metro.transfers : null;
    var xf = xfList ? h('p', { class: 'board-xfer' }, [h('span', { class: 'muted' }, '可以轉乘'), transferIcons(xfList)]) : null;
    body.empty().append(head, xf, actions, content);
    setMini(null, null, place.name, null);
    if (first && place.lat != null) autoFit(function () { App.map.flyTo(place.lon, place.lat, 16); });
  }

  function empty(text) { return h('p', { class: 'board-empty' }, text); }

  function railRows(rows, kind) {
    if (!rows.length) return empty('接下來四小時沒有班次');
    return h('ul', { class: 'board-list' }, rows.map(function (r) {
      var late = r.delay > 0;
      return h('li', { class: 'board-row', onclick: function () { open('train', { system: kind, no: r.no }); } }, [
        h('span', { class: 'board-time' }, [h('time', null, r.time), late ? h('time', { class: 'late' }, r.est) : null]),
        h('span', { class: 'board-main' }, [h('b', null, '往 ' + r.to), h('span', { class: 'muted' }, r.type + ' ' + r.no + ' 次')]),
        h('span', { class: 'count ' + (r.minutes <= 3 ? 'is-soon' : '') }, r.minutes <= 0 ? '即將' : r.minutes + ' 分')
      ]);
    }));
  }

  /**
   * 捷運站頁（r12.1）：每條線、每個方向一列——接下來三班、下一站、這一站的首末班、約幾分一班；
   * 沒車時寫「首班 06:05」或「末班已過」；點一列（或「整條線」）接到整條線的列車動態，並標出這一站。
   * 下面是出口（電梯、手扶梯、地址）
   */
  function metroRows(m, place) {
    var wrap = h('div', { class: 'metro-board' });
    if (m.codes && m.codes.length) wrap.appendChild(h('p', { class: 'metro-codes' }, m.codes.map(function (code) { return h('span', { class: 'code-chip' }, code); })));
    if (!m.directions.length) { wrap.appendChild(empty('目前沒有列車資料')); return wrap; }
    var openLine = function (g) { open('metro', { operator: m.operator, line: g.line, headsign: g.headsign, station: place.name }, true); };
    wrap.appendChild(h('ul', { class: 'board-list metro-dirs' }, m.directions.map(function (g) {
      var w = g.waits || [];
      var sub = [g.next ? '下一站 ' + g.next : null, g.first ? '首班 ' + g.first : null, g.last ? '末班 ' + g.last : null,
        g.headway_min ? '約 ' + g.headway_min + ' 分一班' : null].filter(Boolean).join('・');
      var right;
      if (w.length) {
        right = h('span', { class: 'board-waits' }, [countEl(w[0].seconds, !!w[0].board, null, w[0].src)].concat(w.slice(1).map(function (x) {
          return countEl(x.seconds, !!x.board, 'is-next', x.src);
        })));
      } else {
        right = h('span', { class: 'count is-idle metro-state' }, g.status === 'closed' ? (g.first ? '末班已過・首班 ' + g.first : '非營運時段') : '暫無到站資訊');
      }
      return h('li', { class: 'board-row metro-dir', role: 'button', tabindex: '0', 'aria-label': g.line_name + ' 往 ' + g.headsign + '：看整條線的列車動態',
        onclick: function () { openLine(g); }, onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openLine(g); } } }, [
        h('span', { class: 'line-badge is-small', style: { '--c': g.color } }, g.line),
        h('span', { class: 'board-main' }, [h('b', null, '往 ' + g.headsign), h('span', { class: 'muted' }, sub || g.line_name)]),
        right,
        h('span', { class: 'metro-go', 'aria-hidden': 'true' }, '整條線 ›')
      ]);
    })));
    var est = m.directions.some(function (g) { return (g.waits || []).some(function (x) { return x.src === 'estimate'; }); });
    if (est) wrap.appendChild(h('p', { class: 'fineprint' }, m.live ? '寫「約」的是依時刻表、班距推估，實際可能差幾分鐘' : '這條線沒有即時看板：依時刻表、班距推估，實際可能差幾分鐘'));
    if (m.exits && m.exits.length) {
      var lifts = m.exits.filter(function (e) { return e.elevator; }).length;
      var info = h('p', { class: 'exit-info', 'aria-live': 'polite' });
      var chips = m.exits.map(function (e) {
        var b = h('button', { type: 'button', class: 'exit-chip' + (e.elevator ? ' has-lift' : ''), 'aria-pressed': 'false', onclick: function () {
          chips.forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
          info.textContent = e.id + '：' + ([e.description || e.name, e.elevator ? '有電梯' : null, e.escalator ? '有手扶梯' : null].filter(Boolean).join('・') || '沒有說明');
        } }, [e.id, e.elevator ? h('span', { class: 'exit-lift' }, '電梯') : null]);
        return b;
      });
      wrap.appendChild(h('section', { class: 'exits' }, [h('h3', null, ['出口 ', h('span', { class: 'muted' }, m.exits.length + ' 個' + (lifts ? '，' + lifts + ' 個有電梯' : ''))]),
        h('div', { class: 'exit-chips' }, chips), info]));
    }
    return wrap;
  }

  /**
   * 公車站牌頁（像等公車 App）：這一站（馬路兩邊）所有經過的路線，照幾分鐘到排；
   * 每條寫往哪裡、預估會來的車（車牌、低地板），點一條打開那條路線的動態
   */
  function busRows(rows, error) {
    if (!rows.length) return empty(error || '目前沒有公車到站資料');
    var color = App.modes.info('bus').color;
    return h('ul', { class: 'board-list bus-board' }, rows.map(function (r) {
      var eta = busEta(r);
      var sub = [r.plate ? '來車 ' + r.plate : null, r.car_type && r.car_type !== '一般' ? r.car_type : null].filter(Boolean).join('・');
      return h('li', { class: 'board-row', role: 'button', tabindex: '0', 'aria-label': r.route + ' 往 ' + (r.headsign || '') + '：' + eta.text + (sub ? '，' + sub : ''),
        onclick: function () { open('bus', { city: r.city, route: r.route, routeId: r.route_id, direction: r.direction }); } }, [
        h('span', { class: 'route-badge is-small', style: { '--c': color } }, r.route),
        h('span', { class: 'board-main' }, [h('b', null, r.headsign ? '往 ' + r.headsign : r.route), sub ? h('span', { class: 'muted' }, sub) : null]),
        h('span', { class: 'eta ' + eta.cls }, eta.text)
      ]);
    }));
  }

  /** 機場：起飛、抵達兩個分頁 */
  function airRows(a, c) {
    c.airTab = c.airTab || 0;
    var list = c.airTab === 0 ? a.departures : a.arrivals;
    var names = [].concat(Array.isArray(a.departures) ? a.departures : [], Array.isArray(a.arrivals) ? a.arrivals : []).map(function (r) { return r.airline; });
    var wrap = h('div', null, [App.tickets.airlines(names)].concat(segmented(['起飛', '抵達'], c.airTab, function (i) { c.airTab = i; render(false); })));
    if (!Array.isArray(list)) { wrap.appendChild(empty(list && list.error ? list.error : '沒有航班資料')); return wrap; }
    if (a.routes && a.routes.length) {  // r12：今天定期班表的航點
      var box = h('details', { class: 'air-routes' }, [h('summary', null, '今天的航點（定期班表）：' + a.routes.length + ' 個'),
        h('ul', { class: 'air-route-list' }, a.routes.map(function (r) {
          return h('li', null, [h('b', null, r.arr_name), h('span', { class: 'muted' }, r.flights + ' 班・' + r.airlines.join('、'))]);
        }))]);
      wrap.appendChild(box);
    }
    if (!list.length) { wrap.appendChild(empty('今天沒有航班資料')); return wrap; }
    wrap.appendChild(h('ul', { class: 'board-list' }, list.map(function (r) {
      var changed = r.est && r.est !== r.time;
      return h('li', { class: 'board-row' + (r.done ? ' is-done' : '') }, [
        h('span', { class: 'board-time' }, [h('time', null, r.time), changed ? h('time', { class: 'late' }, r.est) : null]),
        h('span', { class: 'board-main' }, [h('b', null, (c.airTab === 0 ? '往 ' : '從 ') + r.other), h('span', { class: 'muted' }, [r.flight, r.airline].filter(Boolean).join('・'))]),
        h('span', { class: 'flight-remark' + (/延|取消|CANCEL|DELAY/i.test(r.remark) ? ' is-bad' : '') }, r.remark || (r.gate ? '登機門 ' + r.gate : ''))
      ]);
    })));
    return wrap;
  }

  function portRows(p) {
    if (p.error) return h('div', null, [App.tickets.ferry(current && current.data ? current.data.place.name : ''), empty('船班資料暫時取不到：' + p.error)]);
    if (!p.rows.length) return h('div', null, [App.tickets.ferry(current && current.data ? current.data.place.name : ''), empty('今天沒有船班資料')]);
    return h('ul', { class: 'board-list' }, p.rows.map(function (r) {
      return h('li', { class: 'board-row' }, [
        h('span', { class: 'board-time' }, h('time', null, r.time)),
        h('span', { class: 'board-main' }, [h('b', null, '往 ' + r.to), h('span', { class: 'muted' }, [r.route, r.operator].filter(Boolean).join('・'))]),
        r.arrive ? h('span', { class: 'muted' }, r.arrive + ' 到') : null
      ]);
    }));
  }

  /** 平常的一天：每半小時的平均車數（長條），紅色是常常沒車的時段 */
  function bikeHistory(id) {
    var box = h('section', { class: 'bike-history card' }, h('p', { class: 'muted' }, '讀取歷史紀錄…'));
    App.api('bike_history.php', { id: id }).then(function (p) {
      $(box).empty();
      if (!p.samples) {
        box.appendChild(h('p', { class: 'muted' }, '還沒有歷史紀錄：背景記錄開著越久，這裡會顯示平常幾點容易沒車。'));
        return;
      }
      var max = Math.max.apply(null, p.slots.map(function (x) { return x ? x.avg : 0; }).concat([1]));
      var now = p.now;
      box.appendChild(h('h3', null, p.day_type + '的這個時候'));
      box.appendChild(h('p', { class: 'bike-forecast' }, now ? [h('b', null, '通常 ' + Math.round(now.avg) + ' 台'),
        h('span', { class: now.empty >= 0.3 ? 'is-bad' : 'muted' }, '，' + Math.round(now.empty * 100) + '% 的時候沒車'),
        p.next ? h('span', { class: 'muted' }, '；半小時後約 ' + Math.round(p.next.avg) + ' 台') : null] : '這個時段還沒有紀錄'));
      var bars = h('div', { class: 'bike-bars', role: 'img', 'aria-label': p.day_type + '每半小時平均車數' });
      p.slots.forEach(function (x, i) {
        bars.appendChild(h('span', { class: 'bar' + (i === p.now_slot ? ' is-now' : '') + (x && x.empty >= 0.3 ? ' is-empty' : ''),
          style: { height: (x ? Math.max(4, x.avg / max * 100) : 2) + '%' }, title: Math.floor(i / 2) + ':' + (i % 2 ? '30' : '00') + (x ? ' 平均 ' + x.avg + ' 台' : '') }));
      });
      box.appendChild(bars);
      box.appendChild(h('div', { class: 'bike-axis', 'aria-hidden': 'true' }, ['0', '6', '12', '18', '24'].map(function (t) { return h('span', null, t); })));
    }, function () { $(box).empty().append(h('p', { class: 'muted' }, '歷史紀錄暫時取不到')); });
    return box;
  }

  function bikeBox(b) {
    return h('div', null, [bikeNumbers(b), bikeHistory(b.id)]);
  }

  function bikeNumbers(b) {
    return h('div', { class: 'bike-box' }, [
      h('div', { class: 'bike-num' + (Number(b.rent) === 0 ? ' is-zero' : '') }, [h('b', null, String(b.rent)), h('span', null, '可借')]),
      h('div', { class: 'bike-num' }, [h('b', null, String(b['return'])), h('span', null, '可還')]),
      b.ebikes != null ? h('div', { class: 'bike-num' }, [h('b', null, String(b.ebikes)), h('span', null, '電輔車')]) : null
    ]);
  }

  // ---------- 飛機：航班資料（模仿作業 3 的空域儀表板） ----------
  var flightLayer = null;
  var BAND_NAME = { ground: '地面', low: '低空', mid: '中空', high: '高空', unknown: '高度不明' };
  var PHASE_CLASS = { '爬升': 'is-climb', '平飛': 'is-level', '下降': 'is-descent', '地面': 'is-ground' };
  function num(n) { return n == null ? '—' : Number(n).toLocaleString('zh-TW'); }
  function clearFlightLayer() { if (flightLayer) flightLayer.getSource().clear(); }

  function flightLayerOn() {
    if (!flightLayer) {
      flightLayer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), zIndex: 41, style: function (f) {
        if (f.get('dash')) return new ol.style.Style({ stroke: new ol.style.Stroke({ color: '#B0236F', width: 2.5, lineDash: [8, 8] }) });
        return [new ol.style.Style({ stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 6, lineCap: 'round' }) }),
          new ol.style.Style({ stroke: new ol.style.Stroke({ color: App.live.BAND_COLORS[f.get('band')] || '#7A8B93', width: 3.5, lineCap: 'round' }) })];
      } }));
    }
    return flightLayer.getSource();
  }

  function band(alt, ground) { return ground ? 'ground' : alt == null ? 'unknown' : alt < 10000 ? 'low' : alt < 25000 ? 'mid' : 'high'; }

  /** 地圖：依高度上色的實線軌跡、洋紅色虛線到目的地（沒有軌跡就畫出發地 → 飛機 → 目的地） */
  function drawFlightLines(c, plane) {
    var src = flightLayerOn();
    src.clear();
    var P = function (lon, lat) { return App.map.proj(lon, lat); };
    var pts = (c.track && c.track.points) || [];
    if (plane) pts = pts.concat([{ lon: plane[0], lat: plane[1], alt_ft: c.plane.alt_ft, ground: c.plane.on_ground }]);
    for (var i = 1; i < pts.length; i++) {
      src.addFeature(new ol.Feature({ geometry: new ol.geom.LineString([P(pts[i - 1].lon, pts[i - 1].lat), P(pts[i].lon, pts[i].lat)]),
        band: band(pts[i - 1].alt_ft, pts[i - 1].ground) }));
    }
    var route = c.info && c.info.route;
    if (route && plane) {
      var dash = [];
      if (pts.length < 2 && route.origin && route.origin.lat != null) dash.push(P(route.origin.lon, route.origin.lat));
      dash.push(P(plane[0], plane[1]));
      if (route.destination && route.destination.lat != null) dash.push(P(route.destination.lon, route.destination.lat));
      if (dash.length >= 2) src.addFeature(new ol.Feature({ geometry: new ol.geom.LineString(dash), dash: true }));
    }
  }

  function renderFlight(body, c, first) {
    var f = (c.data.features || []).filter(function (x) { return x.properties.icao24 === c.params.icao24; })[0];
    if (first) {
      App.live.selectFlight(c.params.icao24);
      App.api('flight_info.php', { icao24: c.params.icao24, callsign: c.params.callsign || '' }).then(function (info) {
        if (current === c) { c.info = info; render(false); }
      }, function (err) { if (current === c) { c.info = { errors: [err.message] }; render(false); } });
      App.api('flight_track.php', { icao24: c.params.icao24 }).then(function (t) {
        if (current === c) { c.track = t; render(false); }
      }, function (err) { if (current === c) { c.track = { points: [], error: err.message }; render(false); } });
    }
    if (!f) {
      body.empty().append(h('div', { class: 'sheet-head' }, [h('div', { class: 'sheet-title' }, [h('h2', null, c.params.callsign || c.params.icao24),
        h('p', { class: 'muted' }, '已離開資料範圍')])]));
      return;
    }
    var p = f.properties;
    c.plane = p;
    var color = App.live.BAND_COLORS[p.band] || '#7A8B93';
    var info = c.info || {};
    var ac = info.aircraft;
    var route = info.route;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, App.vehicles.glyph('plane', '#FFF', color, 22)),
      h('div', { class: 'sheet-title' }, [h('h2', { class: 'callsign' }, p.callsign || p.icao24),
        h('p', null, [h('span', { class: 'muted' }, (route && route.airline && /^其他|私人/.test(p.airline) ? route.airline : p.airline) + '　'),
          h('span', { class: 'phase ' + (PHASE_CLASS[p.phase] || '') }, p.phase)])])
    ]);
    var routeBox = route && route.origin && route.origin.iata ? h('div', { class: 'flight-route' }, [
      h('div', null, [h('b', null, route.origin.iata), h('span', null, route.origin.name)]),
      h('span', { class: 'flight-arrow', 'aria-hidden': 'true' }, App.vehicles.glyph('plane', '#B0236F', 'transparent', 14)),
      h('div', null, [h('b', null, route.destination.iata), h('span', null, route.destination.name)])
    ]) : null;
    var acBox = ac ? h('p', { class: 'flight-ac' }, [h('b', null, ac.name || ac.type || ''), ac.icao_type ? '（' + ac.icao_type + '）' : '',
      ac.registration ? '・' + ac.registration : '', ac.owner ? h('span', { class: 'muted' }, '　' + ac.owner) : null]) : null;
    var grid = h('dl', { class: 'flight-grid' }, [
      ['高度', p.on_ground ? '地面' : num(p.alt_ft) + ' ft'], ['對地速度', num(p.speed_kt) + ' kt'], ['航向', p.track == null ? '—' : p.track + '°'],
      ['垂直速度', p.vrate_fpm == null ? '—' : (p.vrate_fpm > 0 ? '+' : '') + num(p.vrate_fpm) + ' ft/min'], ['高度分級', BAND_NAME[p.band]],
      ['註冊國家', p.country || '—'], ['ICAO24', p.icao24], ['尾流等級', ac && ac.wake ? ac.wake : ({ light: '輕型（L）', medium: '中型（M）', heavy: '重型（H）', rotor: '直升機' })[p.size] || '—']
    ].map(function (r) { return h('div', null, [h('dt', null, r[0]), h('dd', null, r[1])]); }));
    var trackNote = c.track ? (c.track.error ? '軌跡：' + c.track.error
      : c.track.points.length ? flownText(c.track) : '查不到這趟的軌跡') : '正在查詢軌跡…';
    var notes = [trackNote].concat(info.errors || []);
    if (route) notes.push(route.source === 'schedule' ? '起降地依定期班表，可能與實際航班不同' : '起降地依航班號推算，可能與實際航班不同');
    var sch = info.schedule;  // r12：定期班表（表定起降、星期、共用班號）
    var schBox = sch ? h('p', { class: 'flight-sched' }, [h('b', null, sch.flight), '　表定 ' + sch.dep_time + ' ' + sch.dep_name + ' → ' + (sch.arr_time || '') + ' ' + sch.arr_name,
      h('span', { class: 'muted' }, '　' + [sch.days_text, sch.codeshare && sch.codeshare.length ? '共用班號 ' + sch.codeshare.join('、') : null].filter(Boolean).join('・'))]) : null;
    body.empty().append(head, routeBox, schBox, acBox, App.tickets.airline(p.airline_code, route && route.airline ? route.airline : p.airline), grid, h('p', { class: 'fineprint' }, notes.join('；')),
      h('button', { type: 'button', class: 'pop-btn flight-all', onclick: function () { open('airspace', {}); } }, '空域儀表板'));
    var coord = f.geometry.coordinates;
    drawFlightLines(c, coord);
    if (first) autoFit(function () { App.map.flyTo(coord[0], coord[1], Math.max(App.map.zoom(), 9)); });
  }

  // ---------- 航班定期班表（r12 航空資料庫）：沒在飛的航班也看得到起降地、時間、星期、機型、共用班號 ----------
  function renderFlightPlan(body, c) {
    var d = c.data;
    var color = '#2B6CD6';
    var al = d.airline || {};
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, App.vehicles.glyph('plane', '#FFF', color, 22)),
      h('div', { class: 'sheet-title' }, [h('h2', { class: 'callsign' }, d.flight), h('p', { class: 'muted' }, [al.name_zh, al.icao, al.country].filter(Boolean).join('・'))])]);
    var list = d.schedules || [];
    var content = list.length ? h('ul', { class: 'board-list flight-plans' }, list.map(function (s) {
      var period = (s.valid_from ? s.valid_from.slice(5).replace('-', '/') : '') + (s.valid_to ? '–' + s.valid_to.slice(5).replace('-', '/') : ' 起');
      return h('li', { class: 'board-row is-static' + (s.today ? '' : ' is-done') }, [
        h('span', { class: 'board-time' }, [h('time', null, s.dep_time), s.arr_time ? h('time', { class: 'muted' }, s.arr_time) : null]),
        h('span', { class: 'board-main' }, [h('b', null, s.dep_name + ' → ' + s.arr_name),
          h('span', { class: 'muted' }, [s.flight !== d.flight ? s.flight + '（' + (s.operated_by || s.airline) + '執飛）' : null, s.days_text, period, s.aircraft,
            s.codeshare && s.codeshare.length ? '共用 ' + s.codeshare.join('、') : null].filter(Boolean).join('・'))]),
        h('span', { class: 'count' + (s.today ? ' is-soon' : '') }, s.today ? '今天有飛' : '今天沒有')
      ]);
    })) : empty('定期班表裡沒有這個航班（可能是包機、加班機，或班表還沒建好）');
    body.empty().append(head, content, App.tickets.airline(al.icao, al.name_zh),
      h('p', { class: 'fineprint' }, '交通部 TDX 定期航班班表，一週更新一次；當天的實際起降請看機場看板。時間是當地時間。'));
    setMini(null, null, d.flight + ' 定期班表', null);
  }

  // ---------- 船舶（AIS） ----------
  var SHIP_KIND = { passenger: ['客船', '#1F7AB8'], cargo: ['貨輪', '#6B7B83'], tanker: ['油輪', '#8A5A2B'], fishing: ['漁船', '#3E8E5E'],
    service: ['工作船', '#B07A12'], other: ['船舶', '#455A64'] };
  var SHIP_EXTRA_NAMES = { VesselClass: '船舶等級', Tonnage: '噸位', GrossTonnage: '總噸位', Nationality: '船籍', PortOfRegistry: '船籍港',
    Owner: '船東', OperatorID: '業者代碼', CompanyName: '公司', BuiltYear: '建造年份', Capacity: '載客數' };
  function renderShip(body, c, first) {
    var f = (c.data.features || []).filter(function (x) { return x.properties.mmsi === c.params.mmsi; })[0];
    if (!f) {
      body.empty().append(h('div', { class: 'sheet-head' }, [h('div', { class: 'sheet-title' }, [h('h2', null, 'MMSI ' + c.params.mmsi),
        h('p', { class: 'muted' }, '已離開資料範圍')])]));
      return;
    }
    var p = f.properties;
    var k = SHIP_KIND[p.kind] || SHIP_KIND.other;
    var title = p.name || p.name_en || '船名未提供';
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': k[1] } }, App.vehicles.glyph('ship', '#FFF', k[1], 18)),
      h('div', { class: 'sheet-title' }, [h('h2', null, title), h('p', null, [
        h('span', { class: 'muted' }, [p.type || k[0], p.flag ? '・' + p.flag + '籍' : ''].join('') + '　'),
        h('span', { class: 'phase' + (p.moving ? ' is-climb' : '') }, p.status || (p.speed_kn == null ? '狀態不明' : p.moving ? '航行中' : '停泊'))])])
    ]);
    var speed = p.speed_kn == null ? '—' : p.speed_kn + ' 節（' + p.speed + ' km/h）';
    var rows = [['航速', speed], ['航向', p.course == null ? '—' : p.course + '°'], ['目的地', p.destination || '—'], ['預計抵達', p.eta || '—'],
      ['MMSI', p.mmsi || '—'], ['呼號', p.callsign || '—'], ['IMO', p.imo || '—'],
      ['船長 × 寬', p.length ? p.length + (p.width ? ' × ' + p.width : '') + ' 公尺' : '—']];
    if (p.route) rows.unshift(['航線', p.route]);
    if (p.operator) rows.unshift(['業者', p.operator]);
    rows = rows.filter(function (r) { return r[1] !== '—' || r[0] === '航速' || r[0] === 'MMSI'; });  // 沒資料的欄位不列
    var grid = h('dl', { class: 'flight-grid' }, rows.map(function (r) { return h('div', null, [h('dt', null, r[0]), h('dd', null, String(r[1]))]); }));
    var extraKeys = Object.keys(p.extra || {});
    var extra = extraKeys.length ? h('details', { class: 'ship-extra' }, [h('summary', null, '其他資料（' + extraKeys.length + '）'),
      h('dl', { class: 'admin-kv' }, extraKeys.reduce(function (a, key) { a.push(h('dt', null, SHIP_EXTRA_NAMES[key] || key), h('dd', null, p.extra[key])); return a; }, []))]) : null;
    var links = p.mmsi ? h('div', { class: 'ticket-row' }, [
      h('a', { class: 'ticket-btn', href: 'https://www.marinetraffic.com/en/ais/details/ships/mmsi:' + encodeURIComponent(p.mmsi), target: '_blank', rel: 'noopener noreferrer' }, '在 MarineTraffic 查這艘船'),
      p.kind === 'passenger' ? App.tickets.ferry.link(p.route || p.name) : null]) : null;
    body.empty().append(head, grid, links, extra,
      h('p', { class: 'fineprint' }, ['位置來自船上的 AIS（船舶自動識別系統）', p.time ? '，' + String(p.time).replace('T', ' ').slice(0, 16) + ' 回報' : '',
        p.name ? '' : '；這艘船沒有回報船名，可以用 MMSI 到 MarineTraffic 查'].join('')));
    var coord = f.geometry.coordinates;
    if (first) autoFit(function () { App.map.flyTo(coord[0], coord[1], Math.max(App.map.zoom(), 12)); });
  }

  /** 空域儀表板：關鍵數字、航空公司前 10 名、高度分布、航班列表（點了看航班資料） */
  function renderAirspace(body, c, first) {
    var all = (c.data.features || []).map(function (f) { return f.properties; });
    c.filter = c.filter || { type: 'all', phase: 'all', q: '' };
    var F2 = c.filter;
    var list = all.filter(function (p) {
      return (F2.type === 'all' || p.airline_type === F2.type) && (F2.phase === 'all' || p.phase === F2.phase) && (!F2.q || (p.callsign || '').indexOf(F2.q.toUpperCase()) >= 0);
    });
    var air = list.filter(function (p) { return !p.on_ground; });
    var avg = air.length ? Math.round(air.reduce(function (a, p) { return a + (p.alt_ft || 0); }, 0) / air.length) : null;
    var fast = list.slice().sort(function (a, b) { return (b.speed_kt || 0) - (a.speed_kt || 0); })[0];
    var sel = function (key, opts) {
      var el = h('select', { class: 'air-filter', onchange: function () { F2[key] = el.value; render(false); } },
        opts.map(function (o) { return h('option', { value: o[0], selected: F2[key] === o[0] }, o[1]); }));
      return el;
    };
    var search = h('input', { type: 'search', class: 'air-filter', placeholder: '搜尋呼號', value: F2.q });
    search.addEventListener('input', function () { F2.q = search.value.trim(); clearTimeout(c.qt); c.qt = setTimeout(function () { render(false); }, 250); });
    var counts = {};
    list.forEach(function (p) { counts[p.airline] = (counts[p.airline] || 0) + 1; });
    var top = Object.keys(counts).map(function (k) { return [k, counts[k]]; }).sort(function (a, b) { return b[1] - a[1]; }).slice(0, 10);
    var maxTop = top.length ? top[0][1] : 1;
    var bins = [];
    for (var b = 0; b < 45000; b += 5000) bins.push([b, air.filter(function (p) { return p.alt_ft != null && p.alt_ft >= b && p.alt_ft < b + 5000; }).length]);
    var maxBin = Math.max.apply(null, bins.map(function (x) { return x[1]; }).concat([1]));
    var rows = list.slice().sort(function (a, b) { return (b.alt_ft == null ? -1 : b.alt_ft) - (a.alt_ft == null ? -1 : a.alt_ft); }).slice(0, 100);
    body.empty().append(
      h('div', { class: 'sheet-head', 'data-drag': '' }, [h('span', { class: 'route-badge', style: { '--c': '#2B6CD6' } }, App.vehicles.glyph('plane', '#FFF', '#2B6CD6', 22)),
        h('div', { class: 'sheet-title' }, [h('h2', null, '空域儀表板'), h('p', { class: 'muted' }, '臺灣周邊即時航班')])]),
      h('div', { class: 'air-filters' }, [sel('type', [['all', '全部類型'], ['台灣', '台灣'], ['外國', '外國'], ['貨運', '貨運'], ['私人或其他', '私人或其他']]),
        sel('phase', [['all', '全部階段'], ['地面', '地面'], ['爬升', '爬升'], ['平飛', '平飛'], ['下降', '下降']]), search]),
      h('div', { class: 'air-kpis' }, [kpi(list.length, '架次'), kpi(air.length, '空中'), kpi(avg == null ? '—' : num(avg), '平均高度 ft'),
        kpi(fast ? num(fast.speed_kt) : '—', '最快 kt' + (fast && fast.callsign ? '・' + fast.callsign : ''))]),
      h('section', { class: 'card air-chart' }, [h('h3', null, '航空公司前 10 名'), h('ul', { class: 'hbars' }, top.map(function (t) {
        return h('li', null, [h('span', { class: 'hbar-label' }, t[0]), h('span', { class: 'hbar' }, h('i', { style: { width: (t[1] / maxTop * 100) + '%' } })), h('b', null, t[1])]);
      }))]),
      h('section', { class: 'card air-chart' }, [h('h3', null, '高度分布（ft）'), h('div', { class: 'vbars' }, bins.map(function (x) {
        var bb = x[0] < 10000 ? 'low' : x[0] < 25000 ? 'mid' : 'high';
        return h('span', { class: 'vbar', title: x[0] + '–' + (x[0] + 5000) + ' ft：' + x[1] + ' 架' }, [h('i', { style: { height: (x[1] / maxBin * 100) + '%', background: App.live.BAND_COLORS[bb] } }),
          h('small', null, x[0] / 1000 + 'k')]);
      }))]),
      h('ul', { class: 'board-list air-list' }, rows.map(function (p) {
        return h('li', { class: 'board-row', onclick: function () { open('flight', { icao24: p.icao24, callsign: p.callsign }); } }, [
          h('span', { class: 'air-dot', style: { background: App.live.BAND_COLORS[p.band] } }),
          h('span', { class: 'board-main' }, [h('b', { class: 'callsign' }, p.callsign || p.icao24), h('span', { class: 'muted' }, p.airline)]),
          h('span', { class: 'board-waits' }, [h('span', { class: 'count' }, p.on_ground ? '地面' : num(p.alt_ft) + ' ft'), h('span', { class: 'phase ' + (PHASE_CLASS[p.phase] || '') }, p.phase)])
        ]);
      }))
    );
  }
  function flownText(t) {
    var min = t.start ? Math.round((Date.now() / 1000 - t.start) / 60) : null;
    var dur = min != null && min > 0 && min < 1440 ? '已飛行 ' + (min >= 60 ? Math.floor(min / 60) + ' 小時 ' + (min % 60) + ' 分' : min + ' 分') + '，' : '';
    return dur + t.points.length + ' 個航點';
  }
  function kpi(value, label) { return h('div', { class: 'air-kpi' }, [h('b', null, String(value)), h('span', null, label)]); }

  App.board = {
    // 站名、位置一起帶著：資料庫找不到這個代碼時（公車站牌、YouBike 站），後端用站名、位置找同一站
    open: function (place, nested) {
      if (place && place.id) open('board', { id: place.id, name: place.name || '', lat: place.lat, lon: place.lon }, nested);
    },
    sheet: function (opts) { open(opts.kind, opts); },
    close: close,
    isOpen: function () { return !!current; }
  };
  App.on('board', function (place) { App.board.open(place); });
  App.on('sheet', function (opts) { App.board.sheet(opts); });
  // 回到前景：路線頁馬上重抓，不等下一輪（在背景時本來就停了）
  document.addEventListener('visibilitychange', function () { if (!document.hidden && current) { clearTimeout(current.timer); load(); } });
  App.on('tab', function () { stack = []; if (current) { stop(); current = null; clearFlightLayer(); if (App.live) { App.live.clearRoute(); App.live.selectFlight(null); } } });
})(window.App);
