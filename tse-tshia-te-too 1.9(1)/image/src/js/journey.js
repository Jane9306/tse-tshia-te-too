// 路線規劃：結果清單（像 DB Navigator：大字時間、色帶、轉乘次數）、行程詳細（時間軸）、大家常這樣走、儲存的行程
// 後端：api/journeys.php（TDX 旅運規劃）、api/trip_choice.php（記下大家選了哪個方案）
(function (App) {
  'use strict';

  var S = { query: null, res: null, selected: null, busy: false };
  var layer = null;
  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }
  var M = App.modes;
  var F = App.fmt;

  function isRide(l) { return !M.isQuiet(l.mode); }

  // ---------- 地圖：畫出整趟行程 ----------
  function styleLeg(f) {
    var leg = f.get('leg');
    if (!leg) return null;
    if (leg.mode === 'walk' || leg.mode === 'station' || leg.mode === 'wait') {
      return new ol.style.Style({ stroke: new ol.style.Stroke({ color: '#7A8B93', width: 4, lineDash: [2, 8], lineCap: 'round' }) });
    }
    var c = M.legColor(leg);
    return [new ol.style.Style({ stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 9, lineCap: 'round', lineJoin: 'round' }) }),
      new ol.style.Style({ stroke: new ol.style.Stroke({ color: c, width: 5, lineCap: 'round', lineJoin: 'round' }) })];
  }

  function drawJourney(j) {
    if (!layer) layer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), style: styleLeg, zIndex: 22 }));
    var src = layer.getSource();
    src.clear();
    var pts = [];
    (j ? j.legs : []).forEach(function (leg) {
      var g = leg.geometry || [];
      if (g.length < 2) return;
      src.addFeature(new ol.Feature({ geometry: new ol.geom.LineString(g.map(function (p) { return App.map.proj(p[0], p[1]); })), leg: leg }));
      pts = pts.concat(g);
    });
    if (pts.length) App.map.fitPoints(pts);
  }

  // ---------- 小元件 ----------
  function ribbon(legs) {
    legs = legs.filter(function (l) { return l.mode !== 'wait'; });
    var secs = legs.map(function (l) { return Math.max(60, l.duration || F.secondsBetween(l.from.time, l.to.time) || 60); });
    var total = secs.reduce(function (a, b) { return a + b; }, 0) || 1;
    return h('div', { class: 'ribbon', role: 'img', 'aria-label': legs.map(function (l) { return M.legTitle(l); }).join('、') }, legs.map(function (l, i) {
      var share = secs[i] / total * 100;
      if (!isRide(l)) return h('span', { class: 'ribbon-walk', style: { flexGrow: share } });
      var c = M.legColor(l), ink = M.textOn(c);
      return h('span', { class: 'ribbon-ride', style: { flexGrow: share, background: c, color: ink } }, [
        share > 10 && App.vehicles.isVehicle(l.mode) ? App.vehicles.glyph(l.mode, ink, c, 9) : null,
        share > 22 ? h('span', { class: 'ribbon-label' }, M.legTitle(l)) : null
      ]);
    }));
  }

  function lineChip(l) {
    var c = M.legColor(l), ink = M.textOn(c);
    return h('span', { class: 'line-chip', style: { background: c, color: ink } }, [
      App.vehicles.isVehicle(l.mode) ? App.vehicles.glyph(l.mode, ink, c, 11) : h('span', { class: 'line-glyph', 'aria-hidden': 'true' }, M.info(l.mode).glyph),
      M.legTitle(l)
    ]);
  }

  function rtTime(iso, delay) {
    if (delay == null || !iso) return h('span', { class: 'rt-time' });
    return h('span', { class: 'rt-time ' + (delay > 0 ? 'is-late' : 'is-ok') }, F.time(new Date(new Date(iso).getTime() + delay * 60000).toISOString()));
  }

  /** 幾個特別的方案加標籤：最早抵達、最快、轉乘最少 */
  function badges(js) {
    var out = {};
    if (js.length < 2) return out;
    function add(j, t) { if (j) (out[j.id] = out[j.id] || []).push(t); }
    function by(f) { return js.slice().sort(function (a, b) { var x = f(a), y = f(b); return x < y ? -1 : x > y ? 1 : 0; })[0]; }
    add(by(function (j) { return j.arrive || ''; }), '最早抵達');
    var fast = by(function (j) { return j.duration == null ? 1e9 : j.duration; });
    if (!out[fast.id]) add(fast, '最快');
    var few = by(function (j) { return j.transfers; });
    if (few.transfers < Math.max.apply(null, js.map(function (j) { return j.transfers; }))) add(few, '轉乘最少');
    return out;
  }

  // ---------- 查詢 ----------
  function params(q, when) {
    var p = { from: q.from.lat + ',' + q.from.lon, to: q.to.lat + ',' + q.to.lon, count: 5,
      modes: (q.options.modes || []).join(','), bike: q.options.bike ? 1 : 0, min_transfer: q.options.minTransfer || 0 };
    if (when) p.when = when;
    else if (q.timeMode !== 'now') p.when = q.when;
    if (q.timeMode === 'arrive' && !when) p.arrive = 1;
    return p;
  }

  function search(q) {
    S.query = q;
    S.res = null;
    S.selected = null;
    App.search.setBusy(true);
    $('#search-error').prop('hidden', true);
    App.search.summary = q;
    App.search.render();
    $('#journey-results').empty().append(h('div', { class: 'searching card' }, [h('span', { class: 'spinner', 'aria-hidden': 'true' }), '正在規劃路線…']));
    App.map.setMarkers({ from: q.from, to: q.to });
    App.api('journeys.php', params(q), { timeout: 90000 }).then(function (res) {
      if (S.query !== q) return;
      S.res = res;
      renderList();
    }, function (err) {
      if (S.query !== q) return;
      $('#journey-results').empty();
      App.emit('search-error', '路線規劃失敗：' + err.message);
    }).then(function () { App.search.setBusy(false); });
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
  function card(j, tags) {
    var rides = j.legs.filter(isRide);
    var first = rides[0];
    var late = rides.some(function (l) { return l.realtime && l.realtime.delay > 0; });
    var tagList = (tags || []).slice();
    if (j.popular) tagList.unshift('常有人選');
    return h('button', { type: 'button', class: 'journey-card' + (S.selected === j.id ? ' is-selected' : ''), onclick: function () { openDetail(j); } }, [
      h('span', { class: 'jc-top' }, [
        h('span', { class: 'jc-time' }, [h('b', null, F.time(j.depart)), rtTime(j.depart, first && first.realtime && first.realtime.delay)]),
        h('span', { class: 'jc-arrow-wrap', 'aria-hidden': 'true', html: '<svg class="jc-arrow" viewBox="0 0 20 10"><path d="M1 5h17M14 1l4 4-4 4"/></svg>' }),
        h('span', { class: 'jc-time' }, [h('b', null, F.time(j.arrive)), rtTime(j.arrive, rides.length && rides[rides.length - 1].realtime && rides[rides.length - 1].realtime.delay)]),
        h('span', { class: 'jc-right' }, [h('span', { class: 'jc-duration' }, F.duration(j.duration)), h('span', { class: 'jc-transfers' }, j.transfers ? '轉乘 ' + j.transfers + ' 次' : '直達')])
      ]),
      ribbon(j.legs),
      h('span', { class: 'jc-bottom' }, [
        h('span', { class: 'jc-board' }, [
          h('span', null, first ? [F.time(first.from.time) + ' 在 ', h('b', null, first.from.name || '起點'), first.mode === 'bike' ? ' 借 YouBike' : ' 搭 ' + M.legTitle(first)] : '全程步行'),
          j.walk_m > 0 ? h('span', { class: 'jc-walk' }, '步行 ' + F.distance(j.walk_m)) : null
        ]),
        j.fare != null ? h('span', { class: 'jc-fare' }, F.fare(j.fare, j.fare_partial)) : null
      ]),
      (tagList.length || late) ? h('span', { class: 'jc-tags' }, [late ? h('span', { class: 'tag is-late' }, '有誤點') : null].concat(tagList.map(function (t) {
        return h('span', { class: 'tag' + (t === '常有人選' ? ' is-popular' : '') }, t);
      }))) : null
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
          h('span', { class: 'popular-meta' }, p.times + ' 人選過' + (p.minutes ? '・約 ' + p.minutes + ' 分' : ''))
        ]);
      }))
    ]);
  }

  function renderList() {
    var js = S.res.journeys;
    var tags = badges(js);
    var $r = $('#journey-results').empty();
    $r.append(popularBox(S.res.popular));
    if (!js.length) {
      $r.append(h('div', { class: 'empty card' }, [h('p', null, '這個時間找不到可以搭的方案。'),
        h('p', { class: 'muted' }, S.res.warnings[0] || '試試看換個出發時間，或選離車站近一點的起訖點。')]));
      return;
    }
    $r.append(h('button', { type: 'button', class: 'page-btn', 'data-dir': 'earlier', onclick: function () { more('earlier'); } }, '更早的班次'));
    var list = h('ol', { class: 'journey-list' });
    var prevDay = null;
    js.forEach(function (j) {
      var day = F.day(j.depart);
      list.appendChild(h('li', null, [day !== prevDay ? h('p', { class: 'day-sep' }, day) : null, card(j, tags[j.id])]));
      prevDay = day;
    });
    $r.append(list, h('button', { type: 'button', class: 'page-btn', 'data-dir': 'later', onclick: function () { more('later'); } }, '更晚的班次'));
    if (S.res.warnings.length) $r.append(h('p', { class: 'fineprint' }, S.res.warnings.join('；')));
    drawJourney(js[0]);
  }

  // ---------- 行程詳細 ----------
  function transfers(legs) {
    var out = legs.map(function () { return null; });
    var prev = -1;
    legs.forEach(function (l, i) {
      if (!isRide(l)) return;
      if (prev >= 0 && legs[prev].to.time && l.from.time) {
        var minutes = Math.round(F.secondsBetween(legs[prev].to.time, l.from.time) / 60);
        var walk = legs.slice(prev + 1, i).filter(function (x) { return x.mode === 'walk' || x.mode === 'station'; })
          .reduce(function (a, x) { return a + (x.duration || 0) / 60; }, 0);
        out[i] = { minutes: Math.max(0, minutes), tight: minutes - walk <= 2 };
      }
      prev = i;
    });
    return out;
  }

  function routeButton(l) {
    if (l.mode === 'bus' && l.line) {
      return h('button', { type: 'button', class: 'route-btn', onclick: function () {
        App.emit('sheet', { kind: 'bus', city: App.nearestCity(l.from.lat, l.from.lon), route: l.line.replace(/\s.*$/, ''), routeId: '' });
      } }, '路線動態：每一站幾分鐘到');
    }
    var no = l.train_no || ((/(\d{1,4})\s*$/.exec(l.line || '') || [])[1]);
    if ((l.mode === 'tra' || l.mode === 'thsr') && no) {
      return h('button', { type: 'button', class: 'route-btn', onclick: function () { App.emit('sheet', { kind: 'train', system: l.mode, no: no }); } }, '列車時刻表');
    }
    return null;
  }

  function rideItem(l, first, last) {
    var info = M.info(l.mode);
    var rt = l.realtime ? h('span', { class: 'rt ' + (l.realtime.delay > 0 ? 'is-late' : 'is-ok') }, l.realtime.delay > 0 ? '誤點 ' + l.realtime.delay + ' 分' : '準點') : null;
    return h('li', { class: 'tl-ride', style: { '--leg': M.legColor(l) } }, [
      first ? null : h('div', { class: 'tl-stop is-board' }, [h('time', { class: 'tl-time' }, F.time(l.from.time)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, l.from.name || '上車')]),
      h('div', { class: 'tl-body' }, [h('span', { class: 'tl-time' }), h('span', { class: 'tl-track' }), h('div', { class: 'tl-info' }, [
        h('p', { class: 'tl-line' }, [lineChip(l), l.headsign ? h('span', { class: 'tl-headsign' }, '往 ' + l.headsign) : null]),
        routeButton(l),
        h('p', { class: 'tl-sub' }, [h('span', null, info.label + (l.operator && l.operator !== info.label ? '（' + l.operator + '）' : '')),
          l.stops != null ? h('span', null, l.stops + ' 站') : null, l.duration != null ? h('span', null, F.duration(l.duration)) : null,
          l.fare != null ? h('span', null, 'NT$' + l.fare) : null, rt]),
        l.via && l.via.length ? h('details', { class: 'tl-via' }, [h('summary', null, '沿途經過 ' + l.via.length + ' 站'),
          h('ol', null, l.via.map(function (v) { return h('li', null, [h('time', null, F.time(v.time)), h('span', null, v.name)]); }))]) : null
      ])]),
      last ? null : h('div', { class: 'tl-stop is-alight' }, [h('time', { class: 'tl-time' }, F.time(l.to.time)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, l.to.name || '下車')])
    ]);
  }

  function quietItem(l, t) {
    var text = l.mode === 'wait' ? '等車 ' + F.duration(l.duration)
      : l.mode === 'station' ? (l.name || '進站') + ' ' + F.duration(l.duration)
        : '步行 ' + F.duration(l.duration) + (l.distance ? '（' + F.distance(l.distance) + '）' : '');
    return h('li', { class: 'tl-quiet is-' + l.mode }, [h('span', { class: 'tl-time' }), h('span', { class: 'tl-track' }),
      h('span', { class: 'tl-note' }, [text, t ? h('span', { class: 'tl-transfer' + (t.tight ? ' is-tight' : '') }, '轉乘時間 ' + t.minutes + ' 分' + (t.tight ? '，比較趕' : '')) : null])]);
  }

  function openDetail(j) {
    S.selected = j.id;
    var legs = j.legs;
    var gaps = transfers(legs);
    var startRide = isRide(legs[0]), endRide = isRide(legs[legs.length - 1]);
    var saved = isSaved(j);
    var saveBtn = h('button', { type: 'button', class: 'btn-secondary' + (saved ? ' is-on' : ''), 'aria-pressed': saved ? 'true' : 'false', onclick: function () {
      toggleSave(j);
      var on = isSaved(j);
      saveBtn.classList.toggle('is-on', on);
      saveBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
      saveBtn.lastChild.textContent = on ? '已儲存' : '儲存行程';
    } }, [App.icon('M6 3h12v18l-6-4-6 4z'), h('span', null, saved ? '已儲存' : '儲存行程')]);
    var chooseBtn = h('button', { type: 'button', class: 'btn-primary', onclick: function () {
      chooseBtn.disabled = true;
      App.api('trip_choice.php', { from: { lat: S.query.from.lat, lon: S.query.from.lon }, to: { lat: S.query.to.lat, lon: S.query.to.lon }, journey: j },
        { method: 'POST' }).then(function () { chooseBtn.textContent = '已記錄，謝謝'; }, function () { chooseBtn.disabled = false; });
    } }, '就搭這個');
    var tl = h('ol', { class: 'timeline' });
    tl.appendChild(h('li', { class: 'tl-end is-start' + (startRide ? ' is-ride' : ''), style: startRide ? { '--leg': M.legColor(legs[0]) } : null }, [
      h('time', { class: 'tl-time' }, F.time(j.depart)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, startRide && legs[0].from.name ? legs[0].from.name : S.query.from.name)]));
    legs.forEach(function (l, i) {
      tl.appendChild(isRide(l) ? rideItem(l, i === 0, i === legs.length - 1) : quietItem(l, i + 1 < legs.length && isRide(legs[i + 1]) ? gaps[i + 1] : null));
    });
    tl.appendChild(h('li', { class: 'tl-end is-finish' + (endRide ? ' is-ride' : ''), style: endRide ? { '--leg': M.legColor(legs[legs.length - 1]) } : null }, [
      h('time', { class: 'tl-time' }, F.time(j.arrive)), h('span', { class: 'tl-node' }), h('span', { class: 'tl-place' }, endRide && legs[legs.length - 1].to.name ? legs[legs.length - 1].to.name : S.query.to.name)]));
    var $r = $('#journey-results').empty().append(h('section', { class: 'detail' }, [
      h('button', { type: 'button', class: 'back-btn', onclick: function () { renderList(); } }, [App.icon('M15 5l-7 7 7 7'), '所有方案']),
      h('header', { class: 'detail-head' }, [
        h('h2', { class: 'detail-times' }, F.time(j.depart) + ' – ' + F.time(j.arrive)),
        h('p', { class: 'detail-meta' }, [h('span', null, F.day(j.depart)), h('span', null, F.duration(j.duration)), h('span', null, j.transfers ? '轉乘 ' + j.transfers + ' 次' : '不用轉乘'),
          j.fare != null ? h('span', null, F.fare(j.fare, j.fare_partial)) : null]),
        j.popular ? h('p', { class: 'detail-multi' }, j.popular + ' 人從附近出發時選過這個搭法') : null,
        h('div', { class: 'detail-actions' }, [chooseBtn, saveBtn])
      ]),
      tl
    ]));
    $('#panel-body').scrollTop(0);
    drawJourney(j);
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('half');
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

  App.journey = { hasResults: function () { return !!(S.res && S.res.journeys.length); }, renderTrips: renderTrips };
  App.on('search', search);
  App.on('search-error', function (msg) { $('#search-error').text(msg).prop('hidden', !msg); });
  App.on('tab', function (tab) {
    if (tab === 'trips') renderTrips();
    if (tab !== 'search') drawJourney(null);
    else if (S.res && S.res.journeys.length) drawJourney(S.res.journeys.filter(function (j) { return j.id === S.selected; })[0] || S.res.journeys[0]);
  });
  App.on('ready', renderTrips);
})(window.App);
