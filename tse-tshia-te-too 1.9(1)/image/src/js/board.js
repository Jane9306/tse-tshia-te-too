// 路線詳細頁與車站看板（都在面板裡打開，左上角「返回」回到原本的分頁）
//  - 公車整條路線：像「等公車」，每站幾分鐘到站、公車在哪一站，可以切換去返程（api/bus_sheet.php）
//  - 捷運整條線：像北捷 App，每站下一班車倒數、列車在哪、車廂擁擠度（api/metro_line.php）
//  - 臺鐵、高鐵這班車的時刻表（api/train.php）
//  - 車站看板：火車接下來的班次、捷運每個方向、公車每條路線幾分到站、YouBike 可借可還（api/board.php）
(function (App) {
  'use strict';

  var REFRESH = { bus: 20, metro: 15, train: 30, board: 20 };
  var STATUS_TEXT = { 1: '尚未發車', 2: '交管不停', 3: '末班已過', 4: '今日停駛' };
  var CROWD = { 1: '舒適', 2: '普通', 3: '略擠', 4: '擁擠' };
  var ROW_H = 56;

  var current = null;  // 目前打開的頁面 { kind, params, dir, timer, token, data }
  var token = 0;

  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }

  // ---------- 共用 ----------
  function header(opts) {
    var back = h('button', { type: 'button', class: 'sheet-back', 'aria-label': '返回', onclick: close },
      App.icon('M15 5l-7 7 7 7'));
    var refresh = h('span', { class: 'sheet-updated', id: 'sheet-updated' });
    return h('div', { class: 'sheet-top', 'data-drag': '' }, [back, refresh]);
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

  function waitText(seconds) {
    if (seconds == null) return { text: '—', cls: 'is-idle' };
    if (seconds < 45) return { text: '進站', cls: 'is-now' };
    return { text: Math.max(1, Math.round(seconds / 60)) + ' 分', cls: seconds < 150 ? 'is-soon' : '' };
  }

  function crowdBars(cars) {
    if (!cars || !cars.length) return null;
    var worst = Math.max.apply(null, cars);
    return h('span', { class: 'crowd', title: '車廂擁擠度：' + cars.map(function (c) { return CROWD[c]; }).join('、') }, [
      h('span', { class: 'crowd-cars', 'aria-hidden': 'true' }, cars.map(function (c) { return h('i', { class: 'lv' + c }); })),
      h('span', { class: 'crowd-label lv' + worst }, CROWD[worst])
    ]);
  }

  function setUpdated(text) { $('#sheet-updated').text(text || ''); }

  function show() {
    App.showView('sheet');
    if (App.sheet) App.sheet.snap(App.sheet.isWide() ? 'half' : 'half');
  }

  function close() {
    stop();
    current = null;
    if (App.live) App.live.clearRoute();
    App.showView(App.state.tab);
    App.layout();
  }

  function stop() {
    if (current && current.timer) clearTimeout(current.timer);
  }

  function schedule(fn) {
    var c = current;
    if (!c) return;
    clearTimeout(c.timer);
    c.timer = setTimeout(function () { if (current === c && !document.hidden) fn(); else if (current === c) schedule(fn); }, REFRESH[c.kind] * 1000);
  }

  function errorBox(msg, retry) {
    return h('div', { class: 'sheet-error' }, [h('p', null, msg), retry ? h('button', { type: 'button', class: 'pop-btn', onclick: retry }, '再試一次') : null]);
  }

  function open(kind, params) {
    stop();
    current = { kind: kind, params: params, dir: params.direction || 0, token: ++token, timer: null, data: null };
    var $sec = $('#view-sheet').empty().append(header(), h('div', { class: 'sheet-body', id: 'sheet-body' }, h('p', { class: 'sheet-loading' }, '讀取中…')));
    show();
    load();
    return $sec;
  }

  function load() {
    var c = current;
    if (!c) return;
    var req;
    if (c.kind === 'bus') req = App.api('bus_sheet.php', { city: c.params.city, route: c.params.route, route_id: c.params.routeId || '' });
    else if (c.kind === 'metro') req = App.api('metro_line.php', { operator: c.params.operator, line: c.params.line });
    else if (c.kind === 'train') req = App.api('train.php', { system: c.params.system, no: c.params.no });
    else req = App.api('board.php', { id: c.params.id });
    req.then(function (data) {
      if (current !== c) return;
      var first = !c.data;
      c.data = data;
      render(first);
      setUpdated(App.fmt.time(new Date().toISOString()) + ' 更新');
      schedule(load);
    }, function (err) {
      if (current !== c) return;
      if (!c.data) $('#sheet-body').empty().append(errorBox(err.loading ? err.message : '讀取失敗：' + err.message, load));
      else setUpdated('更新失敗，稍後重試');
      schedule(load);
    });
  }

  function render(first) {
    var c = current;
    var body = $('#sheet-body');
    var scroll = $('#panel-body').scrollTop();
    if (c.kind === 'bus') renderBus(body, c, first);
    else if (c.kind === 'metro') renderMetro(body, c, first);
    else if (c.kind === 'train') renderTrain(body, c, first);
    else renderBoard(body, c, first);
    if (!first) $('#panel-body').scrollTop(scroll);
  }

  // ---------- 公車整條路線 ----------
  function renderBus(body, c, first) {
    var d = c.data;
    var dirs = d.directions;
    if (!dirs.length) { body.empty().append(errorBox('找不到這條路線的站牌')); return; }
    if (c.dir >= dirs.length) c.dir = 0;
    var dir = dirs[c.dir];
    var color = App.modes.info('bus').color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, d.route),
      h('div', { class: 'sheet-title' }, [h('h2', null, '往 ' + dir.headsign), h('p', { class: 'muted' }, d.city === 'InterCity' ? '公路客運' : '公車')])
    ]);
    var seg = dirs.length > 1 ? segmented(dirs.map(function (x) { return '往 ' + x.headsign; }), c.dir, function (i) {
      c.dir = i; render(true);
    }) : null;
    var list = h('ol', { class: 'stops', style: { '--c': color } });
    var firstBus = null;
    dir.stops.forEach(function (st, i) {
      var eta = busEta(st);
      var buses = (st.buses || []).map(function (b) {
        return h('span', { class: 'bus-tag' }, [App.vehicles ? h('span', { class: 'bus-tag-ico', 'aria-hidden': 'true' }, App.vehicles.glyph('bus', '#FFF', color, 10)) : null, b.plate]);
      });
      if (buses.length && firstBus === null) firstBus = i;
      list.appendChild(h('li', { class: 'stop' + (buses.length ? ' has-bus' : ''), onclick: function () { App.map.flyTo(st.lon, st.lat, 16); } }, [
        h('span', { class: 'eta ' + eta.cls }, eta.text),
        h('span', { class: 'stop-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'stop-name' }, [h('span', null, st.name), buses.length ? h('span', { class: 'bus-tags' }, buses) : null])
      ]));
    });
    body.empty().append(head, seg, list);
    if (first) {
      var coords = dir.shape && dir.shape.length > 1 ? dir.shape : dir.stops.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, dir.stops, color);
      App.map.fitPoints(coords);
      var target = list.children[Math.max(0, (firstBus || 0) - 1)];
      if (target && firstBus) $('#panel-body').scrollTop(target.offsetTop - 120);
    }
  }

  // ---------- 捷運整條線 ----------
  function renderMetro(body, c, first) {
    var d = c.data;
    if (first && c.params.headsign && c.dir === 0) {  // 從列車點進來：先顯示那班車的方向
      d.directions.forEach(function (x, i) { if (x.headsign === c.params.headsign) c.dir = i; });
    }
    var dir = d.directions[c.dir] || d.directions[0];
    var color = d.color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'line-badge', style: { '--c': color } }, d.line),
      h('div', { class: 'sheet-title' }, [h('h2', null, d.name), h('p', { class: 'muted' }, d.operator_name)])
    ]);
    var seg = segmented(d.directions.map(function (x) { return '往 ' + x.headsign; }), c.dir, function (i) { c.dir = i; render(true); });
    var list = h('ol', { class: 'stations', style: { '--c': color, '--row': ROW_H + 'px' } });
    dir.stations.forEach(function (st) {
      var w = waitText(st.eta);
      var lv = st.typical ? Math.min(4, Math.max(1, Math.round(st.typical))) : null;
      list.appendChild(h('li', { class: 'station', onclick: function () { App.map.flyTo(st.lon, st.lat, 15); } }, [
        h('span', { class: 'station-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'station-name' }, [st.name, lv ? h('span', { class: 'typical lv' + lv, title: '平常這個時候的車廂擁擠度' }, '通常' + CROWD[lv]) : null]),
        h('span', { class: 'count ' + w.cls }, w.text)
      ]));
    });
    // 列車：畫在路線上，位置用「第幾站之間」換算成高度
    dir.trains.forEach(function (t) {
      var top = t.pos * ROW_H + ROW_H / 2;
      list.appendChild(h('span', { class: 'train-mark' + (t.source === 'live' ? '' : ' is-est'), style: { top: top + 'px' },
        title: '往 ' + t.headsign }, [
        h('span', { class: 'train-ico', 'aria-hidden': 'true' }, App.vehicles.glyph('metro', '#FFF', color, 10)),
        crowdBars(t.crowd)
      ]));
    });
    var note = d.live ? null : h('p', { class: 'fineprint' }, '依時刻表推估');
    body.empty().append(head, seg, list, note);
    if (first) {
      var coords = dir.stations.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, dir.stations, color);
      App.map.fitPoints(coords);
    }
  }

  // ---------- 臺鐵、高鐵時刻表 ----------
  function renderTrain(body, c, first) {
    var r = c.data;
    var color = App.modes.info(c.params.system).color;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      h('span', { class: 'route-badge', style: { '--c': color } }, r.no),
      h('div', { class: 'sheet-title' }, [h('h2', null, r.type + '　往 ' + r.to),
        h('p', { class: 'muted' }, r.delay == null ? '依時刻表' : Number(r.delay) > 0 ? '晚 ' + r.delay + ' 分' : '準點')])
    ]);
    var list = h('ol', { class: 'stops is-train', style: { '--c': color } });
    r.stops.forEach(function (st) {
      var planned = st.dep && st.arr && st.dep !== st.arr ? st.arr + '–' + st.dep : (st.dep || st.arr || '');
      list.appendChild(h('li', { class: 'stop' + (st.passed ? ' is-passed' : '') + (st.here ? ' is-here' : ''), onclick: function () { App.map.flyTo(st.lon, st.lat, 14); } }, [
        h('span', { class: 'eta' }, [h('time', null, planned), st.est && st.est !== st.arr ? h('time', { class: 'late' }, st.est) : null]),
        h('span', { class: 'stop-dot', 'aria-hidden': 'true' }),
        h('span', { class: 'stop-name' }, st.name)
      ]));
    });
    body.empty().append(head, list);
    if (first) {
      var coords = (r.passed || []).concat((r.ahead || []).slice(1));
      if (coords.length < 2) coords = r.stops.map(function (s) { return [s.lon, s.lat]; });
      App.live.drawRoute(coords, r.stops, color, r.stops.filter(function (s) { return s.passed; }).length);
      App.map.fitPoints(coords);
    }
  }

  // ---------- 車站看板 ----------
  function renderBoard(body, c, first) {
    var d = c.data;
    var place = d.place;
    var head = h('div', { class: 'sheet-head', 'data-drag': '' }, [
      (function () {
        var g = App.modes.placeGlyph(place.kind);
        return h('span', { class: 'place-glyph', style: { '--c': g.color, color: g.ink } }, g.glyph);
      })(),
      h('div', { class: 'sheet-title' }, [h('h2', null, place.name), h('p', { class: 'muted' }, App.modes.placeDetail(place))])
    ]);
    var actions = h('div', { class: 'board-actions' }, [
      h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () { App.emit('pick', 'from', place); close(); App.setTab('search'); } }, '從這裡出發'),
      h('button', { type: 'button', class: 'pop-btn', onclick: function () { App.emit('pick', 'to', place); close(); App.setTab('search'); } }, '到這裡')
    ]);
    var content;
    if (d.rail) content = railRows(d.rail, place.kind);
    else if (d.metro) content = metroRows(d.metro);
    else if (d.bus) content = busRows(d.bus);
    else if (d.bike) content = bikeBox(d.bike);
    else if (d.air) content = airRows(d.air, c);
    else if (d.port) content = portRows(d.port);
    else content = h('p', { class: 'muted' }, '這個站點沒有即時資料');
    body.empty().append(head, actions, content);
    if (first && place.lat != null) App.map.flyTo(place.lon, place.lat, 16);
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

  function metroRows(m) {
    if (!m.directions.length) return empty('目前沒有列車資料');
    return h('ul', { class: 'board-list' }, m.directions.map(function (g) {
      var waits = g.waits.map(function (w) { return waitText(w.seconds); });
      return h('li', { class: 'board-row', onclick: function () { open('metro', { operator: m.operator, line: g.line, headsign: g.headsign }); } }, [
        h('span', { class: 'line-badge is-small', style: { '--c': g.color } }, g.line),
        h('span', { class: 'board-main' }, [h('b', null, '往 ' + g.headsign), h('span', { class: 'muted' }, g.line_name)]),
        h('span', { class: 'board-waits' }, [
          waits[0] ? h('span', { class: 'count ' + waits[0].cls }, waits[0].text) : null,
          waits[1] ? h('span', { class: 'count is-next' }, waits[1].text) : null
        ])
      ]);
    }));
  }

  function busRows(rows) {
    if (!rows.length) return empty('目前沒有公車到站資料');
    var color = App.modes.info('bus').color;
    return h('ul', { class: 'board-list' }, rows.map(function (r) {
      var eta = busEta(r);
      return h('li', { class: 'board-row', onclick: function () { open('bus', { city: r.city, route: r.route, routeId: r.route_id, direction: r.direction }); } }, [
        h('span', { class: 'route-badge is-small', style: { '--c': color } }, r.route),
        h('span', { class: 'board-main' }, [h('b', null, r.headsign ? '往 ' + r.headsign : r.route)]),
        h('span', { class: 'eta ' + eta.cls }, eta.text)
      ]);
    }));
  }

  /** 機場：起飛、抵達兩個分頁 */
  function airRows(a, c) {
    c.airTab = c.airTab || 0;
    var list = c.airTab === 0 ? a.departures : a.arrivals;
    var wrap = h('div', null, segmented(['起飛', '抵達'], c.airTab, function (i) { c.airTab = i; render(false); }));
    if (!Array.isArray(list)) { wrap.appendChild(empty(list && list.error ? list.error : '沒有航班資料')); return wrap; }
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
    if (p.error) return empty('船班資料暫時取不到：' + p.error);
    if (!p.rows.length) return empty('今天沒有船班資料');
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

  App.board = {
    open: function (place) { if (place && place.id) open('board', { id: place.id }); },
    sheet: function (opts) { open(opts.kind, opts); },
    close: close,
    isOpen: function () { return !!current; }
  };
  App.on('board', function (place) { App.board.open(place); });
  App.on('sheet', function (opts) { App.board.sheet(opts); });
  App.on('tab', function () { if (current) { stop(); current = null; if (App.live) App.live.clearRoute(); } });
})(window.App);
