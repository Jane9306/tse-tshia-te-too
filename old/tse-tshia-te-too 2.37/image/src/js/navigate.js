// 即時導航：一直看著自己的位置，知道現在在哪一段（走路、等車、搭車、還有幾站、下一站下車），
// 下一班車看即時到站；照現在的位置算趕不趕得上，趕不上就提醒，按一下從目前位置重新規劃。
//
// 網頁的限制：要開著這個畫面（導航時會讓螢幕保持亮著）；在地下的捷運收不到 GPS 時，改用時刻表推算。
(function (App) {
  'use strict';

  var F = App.fmt, M = App.modes;
  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }
  var WALK_MPS = 1.2;
  var NO_FIX_MS = 90000;   // 這麼久沒有定位：改用時刻表推算
  var POLL_MS = 30000;     // 即時到站多久查一次
  var wide = window.matchMedia('(min-width: 900px)');

  var N = blank();
  function blank() {
    return { on: false, j: null, q: null, legs: [], cur: 0, boarded: {}, pos: null, acc: null, lastFix: 0, follow: true,
      watch: null, lock: null, tick: null, poll: null, live: {}, alerted: {}, arrived: false, denied: false, layer: null, el: null, zoomed: false, nearStop: {} };
  }
  function isRide(l) { return !M.isQuiet(l.mode); }
  function ms(iso) { return iso ? new Date(iso).getTime() : null; }

  // ---------- 幾何：把每一段的線換成公尺，算「離線多遠、走到哪」 ----------
  var KX = 111320 * Math.cos(24 * Math.PI / 180), KY = 110574;
  function xy(p) { return [p[0] * KX, p[1] * KY]; }  // p = [經度, 緯度]
  function prep(leg) {
    var g = leg.geometry && leg.geometry.length >= 2 ? leg.geometry : [[leg.from.lon, leg.from.lat], [leg.to.lon, leg.to.lat]];
    g = g.filter(function (p) { return p && isFinite(p[0]) && isFinite(p[1]); });
    if (g.length < 2) g = [[leg.from.lon, leg.from.lat], [leg.to.lon || leg.from.lon, leg.to.lat || leg.from.lat]];
    var pts = g.map(xy), cum = [0];
    for (var i = 1; i < pts.length; i++) cum.push(cum[i - 1] + Math.hypot(pts[i][0] - pts[i - 1][0], pts[i][1] - pts[i - 1][1]));
    var shape = { pts: pts, cum: cum, len: cum[cum.length - 1] || 1 };
    // 沿途各站在線上的位置（算還有幾站）
    shape.stops = (leg.via || []).filter(function (v) { return v.lat != null; }).map(function (v) {
      return { name: v.name, time: v.time, along: project(shape, [v.lon, v.lat]).along };
    });
    return shape;
  }
  function project(shape, p) {
    var q = xy(p), best = { d: Infinity, along: 0 };
    for (var i = 1; i < shape.pts.length; i++) {
      var a = shape.pts[i - 1], b = shape.pts[i], dx = b[0] - a[0], dy = b[1] - a[1], L = dx * dx + dy * dy;
      var t = L ? Math.max(0, Math.min(1, ((q[0] - a[0]) * dx + (q[1] - a[1]) * dy) / L)) : 0;
      var d = Math.hypot(q[0] - a[0] - t * dx, q[1] - a[1] - t * dy);
      if (d < best.d) best = { d: d, along: shape.cum[i - 1] + t * Math.sqrt(L) };
    }
    best.len = shape.len;
    best.remain = Math.max(0, shape.len - best.along);
    return best;
  }
  function meters(a, b) { return Math.hypot((a.lon - b.lon) * KX, (a.lat - b.lat) * KY); }

  // ---------- 開始、結束 ----------
  function start(j, q, resumed) {
    if (N.on) stop();
    N = blank();
    N.on = true;
    N.j = j;
    N.q = q;
    N.legs = j.legs.map(function (l) { return { leg: l, shape: prep(l) }; });
    if (resumed) { N.cur = Math.min(resumed.cur || 0, N.legs.length - 1); N.boarded = resumed.boarded || {}; }
    save();
    document.getElementById('app').classList.add('is-navigating');
    build();
    App.nav.push('navi', function () { stop(true); });
    if (j.custom && App.custom) App.custom.used(j.custom.id);
    watch();
    keepAwake();
    N.tick = setInterval(update, 5000);
    N.poll = setInterval(pollLive, POLL_MS);
    pollLive();
    update();
    if (App.sheet && !App.sheet.isWide()) App.sheet.snap('peek');
  }

  function stop(fromNav) {
    if (!N.on) return;
    if (N.watch != null && navigator.geolocation) navigator.geolocation.clearWatch(N.watch);
    clearInterval(N.tick);
    clearInterval(N.poll);
    if (N.lock) { try { N.lock.release(); } catch (e) { /* 已經釋放 */ } }
    if (N.layer) N.layer.getSource().clear();
    if (N.el) N.el.remove();
    document.getElementById('app').classList.remove('is-navigating');
    $('#journey-results .timeline li').removeClass('is-done is-current');
    App.store.save('navi', null);
    var layer = N.layer;
    N = blank();
    N.layer = layer;
    if (fromNav !== true) App.nav.done('navi');
    if (App.mobileTop && App.mobileTop.update) App.mobileTop.update();
  }

  function save() {
    if (!N.on) return;
    App.store.save('navi', { j: N.j, q: N.q, cur: N.cur, boarded: N.boarded, at: Date.now() });
  }

  /** 螢幕保持亮著（支援的瀏覽器）；切到背景再回來要重新要 */
  function keepAwake() {
    if (!('wakeLock' in navigator) || document.hidden) return;
    navigator.wakeLock.request('screen').then(function (l) { N.lock = l; }, function () {});
  }
  document.addEventListener('visibilitychange', function () {
    if (!N.on || document.hidden) return;
    keepAwake();
    pollLive();
    update();
  });

  // ---------- 定位 ----------
  function watch() {
    if (!navigator.geolocation) { N.denied = true; return; }
    N.watch = navigator.geolocation.watchPosition(function (p) {
      N.pos = { lat: p.coords.latitude, lon: p.coords.longitude };
      N.acc = p.coords.accuracy || 50;
      N.lastFix = Date.now();
      N.denied = false;
      drawMe();
      update();
    }, function (err) {
      if (err.code === 1) N.denied = true;  // 沒有權限：改用時刻表推算
      update();
    }, { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 });
  }

  function layer() {
    if (N.layer) return N.layer;
    var dot = new ol.style.Style({ image: new ol.style.Circle({ radius: 8, fill: new ol.style.Fill({ color: '#2F6FE0' }), stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 3 }) }), zIndex: 2 });
    var ring = new ol.style.Style({ fill: new ol.style.Fill({ color: 'rgba(47,111,224,.12)' }), stroke: new ol.style.Stroke({ color: 'rgba(47,111,224,.35)', width: 1 }), zIndex: 1 });
    N.layer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), zIndex: 300, style: function (f) { return f.get('ring') ? ring : dot; } }));
    var map = App.map.ol;
    if (map && map.on) map.on('pointerdrag', function () { if (N.on && N.follow) { N.follow = false; render(); } });
    return N.layer;
  }
  function drawMe() {
    var src = layer().getSource();
    src.clear();
    var c = App.map.proj(N.pos.lon, N.pos.lat);
    var r = N.acc / Math.cos(N.pos.lat * Math.PI / 180);  // 地圖投影的公尺比實際大
    if (ol.geom.Circle) src.addFeature(new ol.Feature({ geometry: new ol.geom.Circle(c, r), ring: true }));
    src.addFeature(new ol.Feature({ geometry: new ol.geom.Point(c) }));
    if (N.follow) recenter(false);
  }
  function recenter(userAsked) {
    if (!N.pos || !App.map.ol) return;
    var view = App.map.ol.getView();
    var opts = { center: App.map.proj(N.pos.lon, N.pos.lat), duration: 400 };
    if (!N.zoomed || userAsked) { opts.zoom = Math.max(view.getZoom() || 15, 16); N.zoomed = true; }
    view.animate(opts);
  }

  // ---------- 現在在哪一段 ----------
  function hasFix() { return N.pos && Date.now() - N.lastFix < NO_FIX_MS && N.acc < 200; }

  function update() {
    if (!N.on) return;
    var before = N.cur;
    if (hasFix()) byPosition(); else byTime();
    if (N.cur !== before) { save(); N.alerted.tight = N.alerted.miss = false; pollLive(); }
    render();
  }

  function advance() {
    N.cur++;
    while (N.cur < N.legs.length - 1 && N.legs[N.cur].leg.duration === 0) N.cur++;
    if (N.cur >= N.legs.length) { N.cur = N.legs.length - 1; arrive(); }
  }
  function arrive() {
    if (N.arrived) return;
    N.arrived = true;
    buzz([120, 60, 120, 60, 240]);
    announce('已抵達' + N.q.to.name);
    save();
  }

  function byPosition() {
    var p = [N.pos.lon, N.pos.lat], tol = Math.max(30, Math.min(80, N.acc));
    // 已經明顯在後面某一段上（例如沒經過「等車」就上車了）：直接跳過去
    var here = project(N.legs[N.cur].shape, p);
    for (var j = N.cur + 1; j < Math.min(N.legs.length, N.cur + 4); j++) {
      var L = N.legs[j];
      if (L.leg.mode === 'wait') continue;
      var pj = project(L.shape, p);
      if (here.d > 80 && pj.d < Math.max(50, N.acc) && pj.along > Math.min(150, pj.len * 0.2)) {
        N.cur = j;
        if (isRide(L.leg)) N.boarded[j] = true;
        here = pj;
        break;
      }
    }
    var cur = N.legs[N.cur], leg = cur.leg;
    var pr = project(cur.shape, p);
    var last = N.cur === N.legs.length - 1;
    if (leg.mode === 'wait') {  // 在站牌、月台等：下一段開始移動就是上車了
      var nx = N.legs[N.cur + 1];
      if (nx) {
        var pn = project(nx.shape, p);
        if (meters(N.pos, nx.leg.from) < 150) N.nearStop[N.cur + 1] = true;
        if (pn.along > 120 && pn.d < 150) { N.boarded[N.cur + 1] = true; advance(); }
      }
    } else if (isRide(leg)) {
      if (meters(N.pos, leg.from) < 150) N.nearStop[N.cur] = true;
      var due = ms(leg.from.time) != null && Date.now() > ms(leg.from.time) - 120000;
      if (!N.boarded[N.cur] && pr.along > 120 && pr.d < 150 && (N.nearStop[N.cur] || due)) N.boarded[N.cur] = true;
      if (N.boarded[N.cur] && (meters(N.pos, leg.to) < 120 || (pr.remain < 100 && pr.d < 150))) { if (last) arrive(); else advance(); }
    } else if ((pr.remain < tol && pr.d < tol) || meters(N.pos, leg.to) < tol) {  // 要真的在這段的終點附近（離線很遠不算走完）
      if (last) arrive(); else advance();
    }
    if (last && !N.arrived && meters(N.pos, N.q.to) < 50) arrive();
    N.here = project(N.legs[N.cur].shape, p);
  }

  /** 沒有定位（地下捷運、沒給權限）：照預計時間推算到哪一段，只往前不往回 */
  function byTime() {
    var now = Date.now() + (N.late || 0) * -1000;
    for (var i = N.cur; i < N.legs.length; i++) {
      var l = N.legs[i].leg, t1 = ms(l.to.time);
      if (t1 == null || t1 > now) { N.cur = Math.max(N.cur, i); break; }
      if (i === N.legs.length - 1) { N.cur = i; if (now > t1 + 60000) arrive(); }
    }
    var l2 = N.legs[N.cur].leg;
    if (isRide(l2) && ms(l2.from.time) != null && now > ms(l2.from.time) + 60000) N.boarded[N.cur] = true;
    N.here = null;
  }

  // ---------- 下一班車的即時資料 ----------
  /** 還沒上車的下一段車（目前這段如果是車、還沒上車，就是這段） */
  function nextRideIndex() {
    for (var i = N.cur; i < N.legs.length; i++) {
      if (isRide(N.legs[i].leg) && !N.boarded[i]) return i;
    }
    return -1;
  }

  function placeFor(leg, end, kinds) {
    var s = leg[end];
    if (s.id && leg.mode === 'bike') return Promise.resolve('bike:' + s.id);
    if (s.id && (leg.mode === 'metro' || leg.mode === 'lightrail') && /^[A-Z]+-/.test(s.id)) return Promise.resolve('metro:' + s.id.replace('-', ':'));
    var key = 'place|' + kinds + '|' + s.lat + ',' + s.lon;
    if (N.live[key]) return Promise.resolve(N.live[key]);
    return App.api('nearby.php', { lat: (+s.lat).toFixed(6), lon: (+s.lon).toFixed(6), radius: 250, kinds: kinds, limit: 8 }).then(function (r) {
      var norm = function (t) { return String(t || '').replace(/臺/g, '台').replace(/站$/, ''); };
      var list = r.places || [];
      var hit = list.filter(function (p) { return norm(p.name).indexOf(norm(s.name)) >= 0 || norm(s.name).indexOf(norm(p.name)) >= 0; })[0] || list[0];
      if (hit) N.live[key] = hit.id;
      return hit ? hit.id : null;
    });
  }

  function pollLive() {
    if (!N.on || document.hidden) return;
    var i = nextRideIndex();
    if (i < 0) return;
    var leg = N.legs[i].leg;
    var done = function (info) { if (N.on) { N.live.ride = info ? $.extend({ index: i, at: Date.now() }, info) : null; render(); } };
    if (leg.mode === 'bus' && leg.line) {
      var city = leg.city || App.nearestCity(leg.from.lat, leg.from.lon);
      App.api('bus_sheet.php', { city: city, route: leg.line.replace(/\s.*$/, ''), route_id: leg.route_id || '', stop: leg.from.name || '' }).then(function (r) {
        done(busEta(r, leg));
      }, function () { done(null); });
    } else if ((leg.mode === 'metro' || leg.mode === 'lightrail')) {
      placeFor(leg, 'from', 'metro,lightrail').then(function (id) {
        if (!id) return done(null);
        return App.api('board.php', { id: id }).then(function (r) { done(metroEta(r, leg)); });
      }).then(null, function () { done(null); });
    } else if (leg.mode === 'bike') {
      Promise.all([placeFor(leg, 'from', 'bike'), placeFor(leg, 'to', 'bike')]).then(function (ids) {
        return Promise.all(ids.map(function (id) { return id ? App.api('board.php', { id: id }).then(function (r) { return r.bike; }, function () { return null; }) : null; }));
      }).then(function (b) {
        done({ rent: b[0] ? b[0].rent : null, ret: b[1] ? b[1].return : null });
      }, function () { done(null); });
    } else {
      done(null);
    }
  }

  var BUS_STATUS = { 1: '尚未發車', 2: '交管不停靠', 3: '末班車已過', 4: '今日未營運' };
  function busEta(r, leg) {
    var norm = function (t) { return String(t || '').replace(/臺/g, '台').replace(/\s/g, ''); };
    var dirs = r.directions || [];
    var pick = null, at = -1;
    dirs.forEach(function (d) {
      if (pick) return;
      if (leg.direction != null && d.direction !== leg.direction && leg.route_id) return;
      var a = -1, b = -1;
      d.stops.forEach(function (s, k) {
        if (a < 0 && ((leg.from.id && s.id === leg.from.id) || norm(s.name) === norm(leg.from.name))) a = k;
        if (a >= 0 && k > a && b < 0 && ((leg.to.id && s.id === leg.to.id) || norm(s.name) === norm(leg.to.name))) b = k;
      });
      if (a >= 0 && (b > a || leg.route_id)) { pick = d; at = a; }
    });
    if (!pick) return null;
    var s = pick.stops[at];
    return { kind: 'bus', seconds: s.seconds, status: s.status, text: s.seconds == null ? (BUS_STATUS[s.status] || '暫無到站資訊') : null };
  }
  function metroEta(r, leg) {
    var dirs = (r.metro && r.metro.directions) || [];
    var code = leg.metro && leg.metro.line;
    var hs = String(leg.headsign || '').replace(/臺/g, '台');
    var cand = dirs.filter(function (d) { return !code || d.line === code; });
    var d = cand.filter(function (x) { var t = String(x.headsign).replace(/臺/g, '台'); return hs && (t.indexOf(hs) >= 0 || hs.indexOf(t) >= 0); })[0];
    if (!d) return null;
    return { kind: 'metro', seconds: d.waits[0] ? d.waits[0].seconds : null, next: d.waits[1] ? d.waits[1].seconds : null, text: d.waits.length ? null : '暫無到站資訊' };
  }

  // ---------- 趕不趕得上 ----------
  /** 走到下一段上車點還要幾秒（目前這段剩下的＋中間的走路、進站） */
  function needSeconds(target) {
    var need = 0;
    for (var i = N.cur; i < target; i++) {
      var l = N.legs[i].leg;
      if (l.mode === 'wait') continue;
      // 目前這段：沿著線剩下的距離；人不在線上（走錯、還沒走到起點）就用到終點的直線距離 × 1.3
      var rest = i === N.cur && N.here ? Math.max(N.here.remain, N.here.d > 60 && N.pos ? meters(N.pos, l.to) * 1.3 : 0) : null;
      if (rest != null && (l.mode === 'walk' || l.mode === 'station')) need += rest / WALK_MPS;
      else if (rest != null && l.mode === 'bike') need += rest / 3.6;
      else need += l.duration || 0;
    }
    return need;
  }

  /** {level: ok|tight|miss, ...}；不知道就回傳 null */
  function catchState() {
    var i = nextRideIndex();
    if (i < 0) return null;
    var leg = N.legs[i].leg;
    if (leg.mode === 'bike') return null;
    var now = Date.now();
    var arriveAt = now + needSeconds(i) * 1000;
    var live = N.live.ride && N.live.ride.index === i && N.live.ride.seconds != null && now - N.live.ride.at < 120000 ? N.live.ride : null;
    var delay = leg.realtime && leg.realtime.delay > 0 ? leg.realtime.delay * 60000 : 0;
    var dep = live ? live.at + live.seconds * 1000 : ms(leg.from.time) + delay;
    if (!dep) return null;
    var slack = (dep - arriveAt) / 1000;
    var need = needSeconds(i);
    if (!live && (leg.estimated || need < 30)) {  // 已經在站牌（或時間是估的）：沒有即時資料就不判斷
      if (need < 30) return null;
    }
    var level = slack < -30 ? 'miss' : slack < 90 && need >= 30 ? 'tight' : 'ok';
    return { level: level, slack: slack, leg: leg, index: i, dep: dep, live: !!live, next: live && live.next != null ? live.at + live.next * 1000 : null };
  }

  // ---------- 畫面 ----------
  function build() {
    N.el = h('section', { class: 'navi glass', role: 'region', 'aria-label': '導航' }, [
      h('div', { class: 'navi-main' }, [h('span', { class: 'navi-icon', 'aria-hidden': 'true' }),
        h('div', { class: 'navi-text' }, [h('p', { class: 'navi-title', 'aria-live': 'polite' }), h('p', { class: 'navi-sub' })]),
        h('button', { type: 'button', class: 'navi-end', onclick: function () { stop(); App.toast('已結束導航'); } }, '結束')]),
      h('div', { class: 'navi-alert', hidden: true, role: 'alert' }),
      h('div', { class: 'navi-foot' }, [h('ol', { class: 'navi-steps', 'aria-hidden': 'true' }), h('span', { class: 'navi-eta' }),
        h('button', { type: 'button', class: 'navi-center', hidden: true, onclick: function () { N.follow = true; recenter(true); render(); } }, [App.icon('M12 3v3M12 18v3M3 12h3M18 12h3M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8z'), '繼續跟隨'])])
    ]);
    place();
  }
  /** 手機：放在上面的搜尋列裡（取代查詢摘要）；電腦：浮在地圖上方 */
  function place() {
    if (!N.el) return;
    var top = document.getElementById('mobile-top');
    if (!wide.matches && top) { top.insertBefore(N.el, top.firstChild); N.el.classList.remove('is-float'); }
    else { (document.querySelector('.map-wrap') || document.getElementById('app')).appendChild(N.el); N.el.classList.add('is-float'); }
  }
  wide.addEventListener && wide.addEventListener('change', function () { if (N.on) place(); });

  function stopsLeft(i) {
    var l = N.legs[i];
    if (N.here && hasFix()) return l.shape.stops.filter(function (s) { return s.along > N.here.along + 30; }).length + 1;
    var now = Date.now();
    return (l.leg.via || []).filter(function (v) { return ms(v.time) > now; }).length + 1;
  }
  function mins(sec) { return Math.max(0, Math.round(sec / 60)); }
  function waitText(sec) { return sec < 60 ? '即將進站' : mins(sec) + ' 分後到'; }
  function lineName(l) { return l.mode === 'bike' ? 'YouBike' : M.legTitle(l); }

  function render() {
    if (!N.on || !N.el) return;
    var cur = N.legs[N.cur], leg = cur.leg, i = N.cur;
    var title = '', sub = '', icon = leg.mode, iconLeg = leg, alert = null;
    var live = N.live.ride && N.live.ride.index === nextRideIndex() ? N.live.ride : null;
    if (N.arrived) {
      title = '已抵達 ' + N.q.to.name;
      sub = '按「結束」關閉導航';
      icon = 'finish';
    } else if (leg.mode === 'walk' || leg.mode === 'station') {
      var nx = null;
      for (var z = i + 1; z < N.legs.length && !nx; z++) if (N.legs[z].leg.mode !== 'wait') nx = N.legs[z].leg;
      var target = nx && isRide(nx) ? nx.from.name : (i === N.legs.length - 1 ? N.q.to.name : leg.to.name);
      title = (leg.mode === 'station' ? (leg.name || '轉乘') + '：' : '步行到 ') + target;
      var rem = N.here ? Math.max(N.here.remain, N.here.d > 60 && N.pos ? meters(N.pos, leg.to) * 1.3 : 0) : leg.distance || 0;
      sub = (rem ? F.distance(rem) + '・' : '') + '約 ' + Math.max(1, mins(N.here ? rem / WALK_MPS : leg.duration || 60)) + ' 分';
      var pv = prevRide(i);
      if (pv && pv.exit_hint) title = '從 ' + pv.exit_hint.name + '出站，' + title;  // 剛下捷運：先講出口
      var nr = nextRideAfter(i);  // 中間可能還有進站、等車
      if (nr && nr.enter_hint && !/出口/.test(target)) sub += '・從 ' + nr.enter_hint.name + '進站';
      if (nr && nr.stop_hint) sub += '・' + sideText(nr.stop_hint);
      if (nr) sub += '・' + rideHint(nr, live);
    } else if (leg.mode === 'wait') {
      var r = N.legs[i + 1] && N.legs[i + 1].leg;
      title = r ? '在 ' + r.from.name + ' 等 ' + lineName(r) : '等車';
      sub = r ? rideHint(r, live) : '';
      icon = r ? r.mode : 'wait';
      if (r) iconLeg = r;
    } else if (!N.boarded[i]) {
      title = leg.mode === 'bike' ? '在 ' + leg.from.name + ' 借 YouBike' : '在 ' + leg.from.name + ' 等 ' + lineName(leg);
      sub = rideHint(leg, live) + (leg.stop_hint ? '・' + sideText(leg.stop_hint) : '');
    } else if (leg.mode === 'bike') {
      var left = N.here ? N.here.remain : null;
      title = '騎 YouBike 到 ' + leg.to.name;
      sub = (left != null ? '還有 ' + F.distance(left) + '・' : '') + '預計 ' + F.time(leg.to.time) + ' 到' + (live && live.ret != null ? '・可還 ' + live.ret + ' 位' : '');
    } else {
      var k = stopsLeft(i);
      if (k <= 1) {
        title = '下一站 ' + leg.to.name + ' 下車';
        if (!N.alerted['alight' + i]) { N.alerted['alight' + i] = true; buzz([200, 100, 200]); announce(title); }
      } else {
        title = '搭 ' + lineName(leg) + (leg.headsign ? ' 往 ' + leg.headsign : '');
      }
      sub = '還有 ' + k + ' 站到 ' + leg.to.name + '・預計 ' + F.time(leg.to.time) + ' 到';
      if (k <= 2 && leg.exit_hint) sub += '・出站走 ' + leg.exit_hint.name;
    }
    if (!N.arrived && N.denied) sub = '沒有定位權限，照時刻表推算・' + sub;
    else if (!N.arrived && !hasFix() && N.lastFix) sub = '暫時收不到定位，照時刻表推算・' + sub;
    else if (!N.arrived && !N.lastFix && !N.denied) sub = '正在取得目前位置…・' + sub;

    // 趕不上：提醒＋從這裡重新規劃
    var cs = N.arrived ? null : catchState();
    N.late = cs && cs.slack < 0 ? -cs.slack : 0;
    if (cs && cs.level === 'miss') {
      alert = h('div', { class: 'navi-alert-in' }, [h('p', null, [h('b', null, '可能趕不上 ' + lineName(cs.leg)),
        '（' + (cs.live ? '約 ' + waitText((cs.dep - Date.now()) / 1000) : F.time(new Date(cs.dep).toISOString()) + ' 開') + '，你還要 ' + Math.max(1, mins(needSeconds(cs.index))) + ' 分）'
        + (cs.next ? '・下一班約 ' + mins((cs.next - Date.now()) / 1000) + ' 分後' : '')]),
        h('button', { type: 'button', class: 'pop-btn is-primary', onclick: replan }, '從這裡重新規劃')]);
      if (!N.alerted.miss) { N.alerted.miss = true; buzz([300]); announce('可能趕不上' + lineName(cs.leg)); }
    } else if (cs && cs.level === 'tight') {
      alert = h('div', { class: 'navi-alert-in is-tight' }, h('p', null, [h('b', null, '加快腳步'), '：' + lineName(cs.leg) + ' ' + (cs.live ? waitText((cs.dep - Date.now()) / 1000) : F.time(new Date(cs.dep).toISOString()) + ' 開')]));
    }
    var box = N.el.querySelector('.navi-alert');
    $(box).empty().append(alert);
    box.hidden = !alert;
    N.el.classList.toggle('is-late', !!(cs && cs.level === 'miss'));
    N.el.classList.toggle('is-alight', /下車$/.test(title));

    N.el.querySelector('.navi-title').textContent = title;
    N.el.querySelector('.navi-sub').textContent = sub;
    var ic = N.el.querySelector('.navi-icon');
    ic.className = 'navi-icon is-' + icon;
    ic.style.setProperty('--c', icon === 'finish' ? '#1E8E5A' : M.legColor(iconLeg));
    $(ic).empty().append(App.icon(icon === 'walk' || icon === 'station' ? 'M13 4.5a1.5 1.5 0 1 0 0-.01M10 21l2-6 3 3v3M8 12l2-4h4l2 4M12 15l-1-4'
      : icon === 'finish' ? 'M5 12l5 5L20 7' : icon === 'bike' ? 'M5.5 17.5a3 3 0 1 0 0-.01M18.5 17.5a3 3 0 1 0 0-.01M5.5 17.5l4-8h5l4 8M9.5 9.5L8 6H6M14.5 9.5L12 14'
        : 'M7 3h10a3 3 0 0 1 3 3v9a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a3 3 0 0 1 3-3zM4 11h16M8 21l2-4M16 21l-2-4'));
    // 每一段的小格子：走過的、現在的、還沒到的
    var steps = N.el.querySelector('.navi-steps');
    $(steps).empty().append(N.legs.map(function (x, k) {
      if (x.leg.mode === 'wait') return null;
      return h('li', { class: (k < N.cur || N.arrived ? 'is-done' : k === N.cur ? 'is-current' : '') + (isRide(x.leg) ? ' is-ride' : ''), style: isRide(x.leg) ? { '--c': M.legColor(x.leg) } : null });
    }));
    var eta = ms(N.j.arrive) + (N.late || 0) * 1000;
    N.el.querySelector('.navi-eta').textContent = N.arrived ? '' : '預計 ' + F.time(new Date(eta).toISOString()) + ' 抵達' + (N.late > 90 ? '（晚 ' + mins(N.late) + ' 分）' : '');
    N.el.querySelector('.navi-center').hidden = N.follow || !N.pos;
    // 行程詳細的時間線：標出走過的、現在這一段
    var items = document.querySelectorAll('#journey-results .timeline li[data-leg]');
    var changed = false;
    items.forEach(function (li) {
      var k = +li.getAttribute('data-leg');
      var was = li.classList.contains('is-current');
      li.classList.toggle('is-done', k < N.cur || N.arrived);
      li.classList.toggle('is-current', k === N.cur && !N.arrived);
      if (k === N.cur && !was) changed = li;
    });
    if (changed && changed.scrollIntoView) changed.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  /** 後面第一段車（中間只隔走路、進出站、等車） */
  function nextRideAfter(i) {
    for (var k = i + 1; k < N.legs.length; k++) {
      var l = N.legs[k].leg;
      if (isRide(l)) return l;
      if (l.mode !== 'walk' && l.mode !== 'station' && l.mode !== 'wait') return null;
    }
    return null;
  }
  /** 前一段車（中間只隔走路、進出站）：剛下的是不是捷運、要走哪個出口 */
  function prevRide(i) {
    for (var k = i - 1; k >= 0; k--) {
      var l = N.legs[k].leg;
      if (isRide(l)) return l;
      if (l.mode !== 'walk' && l.mode !== 'station') return null;
    }
    return null;
  }
  /** 公車站牌在哪一邊（短）：「站牌在路的南側（往東）」，沒有方向就用地址 */
  function sideText(x) {
    if (x.side) return '站牌在路的' + x.side + '側（車往' + x.heading + '）';
    return x.address ? '站牌在 ' + x.address : '';
  }

  /** 下一段車的提示：即時到站（有的話）或時刻表 */
  function rideHint(l, live) {
    if (l.mode === 'bike') return live && live.rent != null ? '可借 ' + live.rent + ' 台' : '借車、還車各約 1 分';
    if (live && live.seconds != null) return lineName(l) + ' ' + waitText(live.seconds) + (live.next != null ? '、下一班 ' + mins(live.next) + ' 分' : '');
    if (live && live.text) return lineName(l) + '：' + live.text;
    return lineName(l) + ' ' + F.time(l.from.time) + ' 開' + (l.estimated ? '（估計）' : '');
  }

  function replan() {
    if (!N.on) return;
    var to = N.q.to;
    var go = function (pos) {
      stop();
      App.search.setTo(to);
      App.search.setFrom({ id: 'here', name: '我的位置', kind: 'here', lat: pos.lat, lon: pos.lon });
      App.search.timeMode = 'now';
      App.search.when = '';
      App.search.submit();
    };
    if (N.pos && Date.now() - N.lastFix < 120000) return go(N.pos);
    if (!navigator.geolocation) return App.toast('拿不到目前位置，請在搜尋列重新選出發地');
    App.toast('正在取得目前位置…');
    navigator.geolocation.getCurrentPosition(function (p) { go({ lat: p.coords.latitude, lon: p.coords.longitude }); },
      function () { App.toast('拿不到目前位置，請在搜尋列重新選出發地'); }, { enableHighAccuracy: true, timeout: 15000 });
  }

  function buzz(pattern) {
    if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) navigator.vibrate(pattern);
  }
  function announce(text) {
    var el = document.getElementById('sr-status');
    if (!el) { el = h('p', { id: 'sr-status', class: 'visually-hidden', role: 'status', 'aria-live': 'polite' }); document.body.appendChild(el); }
    el.textContent = '';
    setTimeout(function () { el.textContent = text; }, 50);
  }

  /** 重新整理、不小心關掉再打開：行程還沒結束（抵達後 30 分內）就接著導航 */
  App.on('ready', function () {
    var s = App.store.load('navi', null);
    if (!s || !s.j || !s.q || !s.j.arrive || ms(s.j.arrive) + 30 * 60000 < Date.now()) { App.store.save('navi', null); return; }
    setTimeout(function () {
      var st = App.journey._state;
      st.query = s.q;
      st.res = { journeys: s.j.source === 'custom' ? [] : [s.j], custom: s.j.source === 'custom' ? [s.j] : [], popular: [], warnings: [] };
      App.setTab('search');
      App.search.summary = s.q;
      App.search.render();
      App.journey.openDetail(s.j);
      start(s.j, s.q, s);
      App.toast('接著上次的導航');
    }, 300);
  });
  // 換到別的分頁再回來：時間線的標記要重畫
  App.on('tab', function () { if (N.on) setTimeout(render, 0); });

  /** 看全程（02）：暫停跟隨，導航和提醒照常；按「繼續跟隨」回來 */
  function pauseFollow() { if (N.on && N.follow) { N.follow = false; render(); } }

  App.navi = { start: start, stop: stop, isOn: function () { return N.on; }, pauseFollow: pauseFollow, following: function () { return N.on && N.follow; },
    state: function () { return N.on ? { cur: N.cur, mode: N.legs[N.cur].leg.mode, boarded: !!N.boarded[N.cur], arrived: N.arrived, late: N.late || 0,
      title: N.el && N.el.querySelector('.navi-title').textContent, sub: N.el && N.el.querySelector('.navi-sub').textContent,
      alert: N.el && !N.el.querySelector('.navi-alert').hidden ? N.el.querySelector('.navi-alert').textContent : '' } : null; } };
})(window.App);
