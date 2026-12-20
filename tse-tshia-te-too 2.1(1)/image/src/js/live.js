// 即時車輛：公車、捷運、臺鐵、高鐵、YouBike 五個圖層。
// 開著的圖層每隔幾秒用 $.ajax 向 PHP 要 GeoJSON（api/bus.php、metro.php、rail.php、bike.php），
// 畫在 OpenLayers 的向量圖層（ol.layer.Vector）上。點一下車子可以看它的路線和到站時間。
(function (App) {
  'use strict';

  var V = App.vehicles;
  var IDS = ['bus', 'metro', 'tra', 'thsr', 'bike', 'flight', 'ship'];
  var FILE = { bus: 'bus.php', metro: 'metro.php', tra: 'rail.php', thsr: 'rail.php', bike: 'bike.php', flight: 'flights.php', ship: 'ships.php' };
  var EVERY = { bus: 30, bike: 60, metro: 15, tra: 15, thsr: 15, flight: 90, ship: 120 };  // 幾秒更新一次
  var PER_CITY = { bus: true, bike: true, metro: true };            // 跟著縣市換的圖層
  var UNIT = { bus: '輛', metro: '列', tra: '列', thsr: '列', bike: '站', flight: '架', ship: '艘' };
  var ICON_ZOOM = { bus: 14.5, metro: 11.5, tra: 9.5, thsr: 8.5 };  // 拉近到這裡，小箭頭換成車子圖示
  var LABEL_ZOOM = { bus: 16, metro: 13.5, tra: 12, thsr: 11 };    // 再拉近：加上路線或車次、時速
  var Z_INDEX = { network: 5, route: 20, trail: 21, bike: 30, ship: 31, bus: 34, metro: 36, tra: 38, thsr: 40, flight: 42 };
  var LOADING_RETRY = 15;
  var RAIL_OR_BUS = { bus: 1, metro: 1, tra: 1, thsr: 1 };  // 這幾層和車站一起做「標籤不重疊」
  var PASSED = '#8A989E';

  var geojson = new ol.format.GeoJSON();
  var on = {};
  App.store.load('live-layers', ['bus', 'metro', 'tra', 'thsr']).forEach(function (id) { on[id] = true; });
  var st = {};
  var timers = {};
  var gen = {};
  var layers = {};
  var networkLayer, routeLayer, trailLayer;
  var networkCity = null;
  var networkBusy = false;
  var routeOwner = 0;  // 目前畫的路線屬於哪一個彈出視窗
  var routePopup = null;

  function blank() { return { data: null, updated: null, error: null, loading: null }; }
  IDS.forEach(function (id) { st[id] = blank(); });

  function isRail(id) { return id === 'tra' || id === 'thsr' || id === 'metro'; }
  function anyVehicle() { return on.bus || on.metro || on.tra || on.thsr; }

  // ---------- 樣式 ----------
  /** 跟著縮放等級變大變小：stops = [z0, 值0, z1, 值1, ...]，中間線性內插 */
  function interp(z, stops) {
    if (z <= stops[0]) return stops[1];
    for (var i = 2; i < stops.length; i += 2) {
      if (z <= stops[i]) {
        var t = (z - stops[i - 2]) / (stops[i] - stops[i - 2]);
        return stops[i - 1] + t * (stops[i + 1] - stops[i - 1]);
      }
    }
    return stops[stops.length - 1];
  }

  var styles = {};
  function cachedStyle(key, make) {
    if (!styles[key]) styles[key] = make();
    return styles[key];
  }

  /** 每台車先算好：哪種車、顏色、車頭朝左或右、8 個方向、標籤、時速 */
  // 上一次看到每台車的位置：資料沒有方位角時（例如公車開放資料），用「從哪裡開過來」算方向
  var lastSeen = {};
  function movedBearing(key, coord) {
    var prev = lastSeen[key];
    lastSeen[key] = coord;
    if (!prev) return null;
    var dx = coord[0] - prev[0], dy = coord[1] - prev[1];
    if (dx * dx + dy * dy < 25 * 25) return null;  // 地圖座標是公尺：移動不到 25 公尺不算
    return (Math.atan2(dx, dy) * 180 / Math.PI + 360) % 360;
  }

  function prepare(id, f) {
    var p = f.getProperties();
    f.set('live', id);
    if (id === 'bike' || id === 'flight' || id === 'ship') return;
    var heading = id === 'bus' ? p.azimuth : p.bearing;
    var key = p.plate || p.id || p.train_id || p.no;
    if (key != null && f.getGeometry && f.getGeometry()) {
      var moved = movedBearing(id + '|' + key, f.getGeometry().getCoordinates());
      if ((heading == null || heading === '') && moved != null) heading = moved;
    }
    var oct = V.octant(heading);
    f.set('_v', {
      kind: V.kind(id, p), color: V.color(id, p), dir: V.facing(heading), oct: oct, label: V.label(id, p),
      deg: oct >= 0 ? Math.round(Number(heading) / 5) * 5 : 0,
      kmh: p.speed == null || p.speed === '' || !isFinite(Number(p.speed)) ? null : Math.round(Number(p.speed)),
      dim: p.source === 'schedule' || p.source === 'timetable'  // 沒有即時資料校正的車畫淡一點
    });
  }

  function vehicleStyle(id) {
    var iconZoom = ICON_ZOOM[id];
    var labelZoom = LABEL_ZOOM[id];
    return function (f, resolution) {
      var v = f.get('_v');
      var z = Math.round(App.map.zoomOf(resolution) * 4) / 4;
      var zi = v.dim ? 0 : 1;  // 有即時資料的車畫在上面
      if (z < iconZoom) {  // 拉遠：小點，公車圓形、軌道方形；有方向的話外面加一個會轉的小箭頭
        var small = interp(z, id === 'bus' ? [9, 0.42, iconZoom, 0.85] : [7, 0.55, iconZoom, 1]);
        var shape = v.kind === 'bus' ? 'circle' : 'square';
        var dots = [cachedStyle(['dot', v.color, shape, small, v.dim].join('|'), function () {
          return new ol.style.Style({
            image: new ol.style.Icon({ src: V.dotUrl(v.color, shape), scale: small / V.RATIO, opacity: v.dim ? 0.6 : 1, declutterMode: 'none' }),
            zIndex: zi
          });
        })];
        if (v.oct >= 0) {
          dots.push(cachedStyle(['arrow', v.color, v.deg, small, v.dim].join('|'), function () {
            return new ol.style.Style({
              image: new ol.style.Icon({ src: V.arrowUrl(v.color), scale: small / V.RATIO, rotation: v.deg * Math.PI / 180,
                rotateWithView: true, opacity: v.dim ? 0.6 : 1, declutterMode: 'none' }),
              zIndex: zi
            });
          }));
        }
        return dots;
      }
      var label = z >= labelZoom ? v.label : '';
      // 時速併進膠囊裡（公車不放，路上太多台會擠）
      var speed = z >= labelZoom && v.kmh != null && id !== 'bus' ? (v.kmh === 0 ? '停車' : v.kmh + ' km/h') : '';
      var size = interp(z, [iconZoom, 0.72, iconZoom + 2.5, 1]);
      var out = [cachedStyle(['veh', v.kind, v.color, v.oct, label, speed, size, v.dim].join('|'), function () {
        return new ol.style.Style({
          // obstacle：車一定畫出來，車站名稱碰到車會自己讓開
          image: new ol.style.Icon({ src: V.iconUrl({ kind: v.kind, color: v.color, oct: v.oct, label: label, speed: speed }),
            scale: size / V.RATIO, opacity: v.dim ? 0.62 : 1, declutterMode: 'obstacle' }),
          zIndex: zi
        });
      })];
      return out;
    };
  }

  /** 公共自行車站：黃色方塊裡一台腳踏車；沒車變灰；拉近後旁邊寫可借幾台 */
  function bikeStyle(f, resolution) {
    var z = Math.round(App.map.zoomOf(resolution) * 2) / 2;
    var rent = Number(f.get('rent'));
    var empty = rent === 0;
    if (z < 13.5) {  // 拉遠：小圓點就好，不然整片都是圖示
      return cachedStyle(['bikedot', z, empty].join('|'), function () {
        return new ol.style.Style({ image: new ol.style.Circle({ radius: interp(z, [8, 1.5, 13, 3.5]),
          fill: new ol.style.Fill({ color: empty ? '#9AA7AD' : App.modes.info('bike').color }),
          stroke: new ol.style.Stroke({ color: '#FFFFFF', width: interp(z, [9, 0.5, 13, 1.2]) }) }) });
      });
    }
    var label = z >= 15.5 && isFinite(rent) ? String(rent) : '';
    var scale = interp(z, [13.5, 0.7, 16, 1]);
    return cachedStyle(['bikeicon', label, empty, scale].join('|'), function () {
      return new ol.style.Style({ image: new ol.style.Icon({ src: V.stationUrl('bike', empty ? '#9AA7AD' : App.modes.info('bike').color, empty ? '#FFFFFF' : '#2A2100', label),
        scale: scale / V.RATIO, anchor: [11 / (label ? (22 + 3 * 2 + label.length * 7 + 12) : 28), 0.5] }) });
    });
  }

  /** 鐵路、捷運路線：跟著臺鐵、高鐵、捷運圖層開關 */
  function networkStyle(f, resolution) {
    var sys = f.get('system');
    if (!on[sys]) return null;
    var z = Math.round(App.map.zoomOf(resolution) * 2) / 2;
    var color = sys === 'metro' ? (f.get('color') || App.modes.info('metro').color) : App.modes.info(sys).color;
    return cachedStyle(['net', sys, color, z].join('|'), function () {
      return new ol.style.Style({
        stroke: new ol.style.Stroke({ color: withAlpha(color, sys === 'metro' ? 0.7 : 0.55), width: interp(z, [7, 1, 12, 2.5, 16, 4]),
          lineCap: 'round', lineJoin: 'round' })
      });
    });
  }

  function withAlpha(hex, a) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return hex;
    var n = parseInt(m[1], 16);
    return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
  }

  /** 點公車、列車時的路線：接下來要走的用運具顏色（白色外框），已經開過的淡灰色 */
  function routeStyle(f, resolution) {
    var z = Math.round(App.map.zoomOf(resolution) * 2) / 2;
    var part = f.get('part');
    var color = f.get('color') || App.modes.info('bus').color;
    if (f.getGeometry().getType() === 'Point') {
      var end = f.get('end') === 1;
      return cachedStyle(['rstop', part, color, end, z].join('|'), function () {
        return new ol.style.Style({
          image: new ol.style.Circle({
            radius: interp(z, [7, 2, 11, 3, 16, 5.5]),
            fill: new ol.style.Fill({ color: end ? color : '#FFFFFF' }),
            stroke: new ol.style.Stroke({ color: part === 'ahead' ? color : PASSED, width: interp(z, [11, 1.5, 16, 2.5]) })
          }),
          zIndex: 2
        });
      });
    }
    return cachedStyle(['rline', part, color, z].join('|'), function () {
      if (part !== 'ahead') {
        return new ol.style.Style({ stroke: new ol.style.Stroke({ color: withAlpha(PASSED, 0.6), width: interp(z, [10, 2, 16, 3]), lineCap: 'round' }) });
      }
      return [
        new ol.style.Style({ stroke: new ol.style.Stroke({ color: '#FFFFFF', width: interp(z, [10, 5, 16, 10]), lineCap: 'round', lineJoin: 'round' }), zIndex: 0 }),
        new ol.style.Style({ stroke: new ol.style.Stroke({ color: withAlpha(color, 0.95), width: interp(z, [10, 3, 16, 6]), lineCap: 'round', lineJoin: 'round' }), zIndex: 1 })
      ];
    });
  }

  /** 飛機、船：簡單的剪影，轉向行進方向 */
  var PLANE_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24"><path fill="COLOR" stroke="#fff" stroke-width="1.2" stroke-linejoin="round" d="M12 2c.8 0 1.3.9 1.3 2v5.2l7.7 4.6v2l-7.7-2.3v4.4l2.2 1.7v1.6L12 20.3l-3.5.9v-1.6l2.2-1.7v-4.4L3 15.8v-2l7.7-4.6V4c0-1.1.5-2 1.3-2z"/></svg>';
  var SHIP_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24"><path fill="COLOR" stroke="#fff" stroke-width="1.2" stroke-linejoin="round" d="M12 1.5c2.6 2.2 4 5 4 8.5v10.2c0 1.2-.9 2.3-2.2 2.3H10.2C8.9 22.5 8 21.4 8 20.2V10c0-3.5 1.4-6.3 4-8.5z"/><rect x="9.8" y="10" width="4.4" height="7.5" rx="1" fill="#fff" opacity=".85"/><rect x="10.8" y="7.2" width="2.4" height="2" rx=".6" fill="#fff" opacity=".85"/></svg>';
  // 直升機（俯視）：兩片交叉的主旋翼、機身、尾桁、尾旋翼
  var HELI_SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24">'
    + '<path d="M3.6 3.6L20.4 16.4M20.4 3.6L3.6 16.4" stroke="#fff" stroke-width="3.4" stroke-linecap="round"/>'
    + '<path d="M3.6 3.6L20.4 16.4M20.4 3.6L3.6 16.4" stroke="COLOR" stroke-width="1.6" stroke-linecap="round"/>'
    + '<path fill="COLOR" stroke="#fff" stroke-width="1.1" stroke-linejoin="round" d="M12 5.2c2 0 3.3 2 3.3 4.8s-1.3 4.6-2.5 5v5.2h1.9v1.8H9.3v-1.8h1.9V15c-1.2-.4-2.5-2.2-2.5-5S10 5.2 12 5.2z"/>'
    + '<circle cx="12" cy="10" r="1.1" fill="#fff"/></svg>';
  // 大小：依 OpenSky 的航空器類別（尾流等級）
  var PLANE_SIZE = { light: 0.72, medium: 1, heavy: 1.32, rotor: 1.05 };
  // 船依種類上色：客船藍、貨輪灰、油輪褐、漁船綠、工作船黃
  var SHIP_COLORS = { passenger: '#1F7AB8', cargo: '#6B7B83', tanker: '#8A5A2B', fishing: '#3E8E5E', service: '#B07A12' };
  function svgUrl(svg, color) { return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg.split('COLOR').join(color)); }
  function headingStyle(svg, color, deg, scale, opacity) {
    var key = ['hd', svg.length, color, Math.round((deg || 0) / 5) * 5, scale, opacity].join('|');
    return cachedStyle(key, function () {
      return new ol.style.Style({ image: new ol.style.Icon({ src: svgUrl(svg, color), scale: scale, rotation: (Math.round((deg || 0) / 5) * 5) * Math.PI / 180,
        rotateWithView: true, opacity: opacity }) });
    });
  }
  // 飛機依高度上色（跟作業 3 的空域儀表板一樣）：地面灰、低空橘、中空綠、高空藍；選中的洋紅色
  var BAND_COLORS = { ground: '#8A989E', low: '#E8860C', mid: '#2E9E5B', high: '#2B6CD6', unknown: '#7A8B93' };
  var selectedFlight = null;
  function flightStyle(f, resolution) {
    var z = Math.round(App.map.zoomOf(resolution) * 2) / 2;
    var sel = f.get('icao24') === selectedFlight;
    var color = sel ? '#B0236F' : (BAND_COLORS[f.get('band')] || BAND_COLORS.unknown);
    var size = f.get('size');
    var svg = size === 'rotor' ? HELI_SVG : PLANE_SVG;
    var out = [headingStyle(svg, color, f.get('track'), interp(z, [6, 0.32, 10, 0.45, 14, 0.6]) * (PLANE_SIZE[size] || 1) * (sel ? 1.35 : 1), 1)];
    if (z >= 9 && f.get('callsign')) {
      out.push(cachedStyle('cs|' + f.get('callsign'), function () {
        return new ol.style.Style({ text: new ol.style.Text({ text: f.get('callsign'), offsetY: 22, font: '600 11px -apple-system, sans-serif',
          fill: new ol.style.Fill({ color: '#13202B' }), stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 3 }) }) });
      }));
    }
    return out;
  }
  function shipStyle(f, resolution) {
    var z = Math.round(App.map.zoomOf(resolution) * 2) / 2;
    var color = SHIP_COLORS[f.get('kind')] || App.modes.info('ship').color;
    var moving = f.get('moving') !== false;
    return headingStyle(SHIP_SVG, color, f.get('heading'), interp(z, [7, 0.25, 12, 0.42, 15, 0.55]) * (moving ? 1 : 0.8), moving ? 1 : 0.6);
  }

  var trailStyle = new ol.style.Style({
    stroke: new ol.style.Stroke({ color: withAlpha(App.modes.info('bus').color, 0.75), width: 4, lineDash: [4, 6], lineCap: 'round' })
  });

  // ---------- 向 PHP 要資料 ----------
  function params(id) {
    if (id === 'tra' || id === 'thsr') return { system: id };
    if (id === 'flight' || id === 'ship') return {};
    if (id === 'bus') {  // 畫面範圍內的公路客運也一起抓
      var b = App.map.viewBox && App.map.viewBox();
      return b ? { city: App.state.city, bbox: b.join(',') } : { city: App.state.city };
    }
    return { city: App.state.city };
  }

  function start(id) {
    stop(id);
    var g = gen[id];
    tick(id, g);
  }

  function stop(id) {
    clearTimeout(timers[id]);
    gen[id] = (gen[id] || 0) + 1;  // 還在路上的回應作廢
  }

  function tick(id, g) {
    var wait = EVERY[id];
    App.api(FILE[id], params(id), { timeout: 45000 }).then(function (data) {
      if (gen[id] !== g) return;
      var loading = data.loading && data.loading.length ? data.loading.join('、') + '下載中' : null;
      if (loading) wait = Math.min(wait, LOADING_RETRY);
      st[id] = { data: data, updated: new Date(), error: null, loading: loading };
      draw(id);
      if (isRail(id)) loadNetwork();
    }, function (err) {
      if (gen[id] !== g) return;
      if (err.loading) {
        wait = LOADING_RETRY;
        st[id].error = null;
        st[id].loading = err.message;
      } else {
        st[id].error = err.message;
        st[id].loading = null;
      }
    }).then(next, function (err) {
      if (window.console) console.error(err);
      next();
    });
    function next() {
      if (gen[id] !== g) return;
      changed();
      timers[id] = setTimeout(function () { tick(id, g); }, wait * 1000);
    }
  }

  function draw(id) {
    var src = layers[id].getSource();
    src.clear(true);
    var data = on[id] && st[id].data;
    if (data && data.features && data.features.length) {
      var feats = geojson.readFeatures(data, { featureProjection: 'EPSG:3857' });
      feats.forEach(function (f) { prepare(id, f); });
      src.addFeatures(feats);
    } else {
      src.changed();
    }
  }

  /** 鐵路、捷運、輕軌路線：開了臺鐵、高鐵或捷運圖層才抓（捷運跟著縣市） */
  function loadNetwork() {
    var want = App.state.city;
    if (!(on.tra || on.thsr || on.metro) || networkBusy || networkCity === want) {
      networkLayer.changed();
      return;
    }
    networkBusy = true;
    App.api('lines.php', { city: want }).then(function (fc) {
      var lines = (fc.features || []).filter(function (f) { return /LineString/.test(f.geometry.type); });
      var src = networkLayer.getSource();
      src.clear(true);
      src.addFeatures(geojson.readFeatures({ type: 'FeatureCollection', features: lines }, { featureProjection: 'EPSG:3857' }));
      networkCity = want;
    }, function () {
      // 還在下載或暫時失敗：下次即時資料更新時再試
    }).then(function () { networkBusy = false; });
  }

  function changed() {
    updateLoading();
    if (App.renderStatus) App.renderStatus();
    // 地圖分頁、右邊圖層面板的開關是同一份狀態：一起重畫
    document.querySelectorAll('.live-chip[data-layer]').forEach(function (b) { paintChip(b, b.dataset.layer); });
    App.emit('layers-changed');
  }

  /** 地圖上方的小提示：開著的圖層還沒有資料時 */
  function updateLoading() {
    var waiting = IDS.filter(function (id) { return on[id] && !st[id].updated && !st[id].error; });
    App.map.loading('live', waiting.length
      ? waiting.map(function (id) { return App.modes.info(id).label; }).join('、') + ' 載入中' + (st[waiting[0]].loading ? '（' + st[waiting[0]].loading + '）' : '…')
      : null);
  }

  // ---------- 開關圖層 ----------
  function toggle(id) {
    on[id] = !on[id];
    App.store.save('live-layers', IDS.filter(function (x) { return on[x]; }));
    if (on[id]) start(id);
    else {
      stop(id);
      st[id] = blank();
    }
    layers[id].setVisible(!!on[id]);
    draw(id);
    if (isRail(id)) loadNetwork();
    if (!anyVehicle()) clearRoute();
    changed();
  }

  // ---------- 彈出視窗 ----------
  function s(p, k) { return p[k] == null || p[k] === '' ? '' : String(p[k]); }

  /** "2026-11-25 08:00:12" 或 ISO 時間 → 08:00:12（都是臺灣時間，直接取字串） */
  function clockOf(text) {
    var m = /[T ](\d{2}:\d{2}(:\d{2})?)/.exec(text || '');
    return m ? m[1] : '';
  }

  /** 列車的時速沒有 GPS，是用時刻表和加減速曲線推估的 */
  function estSpeed(v) {
    if (v == null || v === '') return '';
    return Number(v) === 0 ? '停車中' : '約 ' + v + ' 公里（推估）';
  }

  function vehiclePopup(id, p, extra) {
    var rows = [];
    var title = '';
    var kind = App.modes.info(id).label;
    if (id === 'bus') {
      title = s(p, 'route') + (p.intercity ? '' : ' 路');
      if (p.intercity) kind = '公路客運';
      rows.push(['業者', s(p, 'operator')], ['車牌', s(p, 'plate')], ['時速', p.speed == null || p.speed === '' ? '' : s(p, 'speed') + ' 公里（GPS）'],
        ['GPS 時間', clockOf(s(p, 'time'))]);
    } else if (id === 'bike') {
      title = s(p, 'name');
      kind = 'YouBike 站';
      rows.push(['可借', s(p, 'rent')], ['可還', s(p, 'return')], ['電輔車', s(p, 'ebikes')], ['狀態', s(p, 'status')]);
    } else if (id === 'flight') {
      title = s(p, 'callsign') || s(p, 'icao24');
      kind = '飛機';
      rows.push(['高度', p.altitude == null ? '' : Math.round(p.altitude) + ' 公尺'], ['時速', p.speed == null ? '' : p.speed + ' 公里'],
        ['狀態', p.on_ground ? '在地面' : p.vrate > 1 ? '爬升中' : p.vrate < -1 ? '下降中' : '巡航'], ['國籍', s(p, 'country')]);
    } else if (id === 'ship') {
      title = s(p, 'name') || 'MMSI ' + s(p, 'mmsi');
      kind = s(p, 'type') || '船舶';
      rows.push(['航線', s(p, 'route')], ['航速', p.speed_kn == null ? '' : p.speed_kn + ' 節（' + p.speed + ' km/h）']);
    } else if (id === 'metro') {
      title = s(p, 'line_name') + ' 往 ' + s(p, 'headsign');
      kind = s(p, 'operator_name');
      rows.push(['位置', p.at ? '停靠 ' + s(p, 'at') : s(p, 'prev') + ' → ' + s(p, 'next')], ['時速', estSpeed(p.speed)]);
    } else {
      title = s(p, 'type') + ' ' + s(p, 'no') + ' 次';
      rows.push(['行駛', s(p, 'from') + ' → ' + s(p, 'to')], ['位置', p.at ? '停靠 ' + s(p, 'at') : s(p, 'prev') + ' → ' + s(p, 'next')],
        ['時速', estSpeed(p.speed)],
        ['誤點', p.delay == null ? '沒有即時資料（依時刻表推估）' : Number(p.delay) > 0 ? s(p, 'delay') + ' 分' : '準點']);
    }
    var dl = App.h('dl');
    rows.forEach(function (r) {
      if (r[1]) {
        dl.appendChild(App.h('dt', null, r[0]));
        dl.appendChild(App.h('dd', null, r[1]));
      }
    });
    return App.h('div', { class: 'pop' }, [App.h('p', { class: 'pop-kind' }, kind), App.h('h3', null, title), extra || null, dl]);
  }

  function setRoute(features) {
    var src = routeLayer.getSource();
    src.clear(true);
    src.addFeatures(geojson.readFeatures({ type: 'FeatureCollection', features: features }, { featureProjection: 'EPSG:3857' }));
  }

  function clearRoute() {
    routeLayer.getSource().clear();
    trailLayer.getSource().clear();
    routeOwner++;
  }

  function lineFeature(coords, part, color) {
    return { type: 'Feature', geometry: { type: 'LineString', coordinates: coords }, properties: { part: part, color: color } };
  }

  // 公車：從公車目前的位置算它在路線上的哪裡
  function sq(a, b) { return Math.pow(a[0] - b[0], 2) + Math.pow((a[1] - b[1]) * 1.1, 2); }
  function nearestIndex(points, p) {
    var best = 0;
    points.forEach(function (q, i) { if (sq(q, p) < sq(points[best], p)) best = i; });
    return best;
  }

  /** 公車路線切成「已經開過」和「接下來要走」兩段，站牌也分開 */
  function splitRoute(route, bus) {
    var line = route.shape && route.shape.length >= 2 ? route.shape : route.stops.map(function (st) { return [st.lon, st.lat]; });
    var k = line.length ? nearestIndex(line, bus) : 0;
    var stopPts = route.stops.map(function (st) { return [st.lon, st.lat]; });
    // 公車在哪兩站之間：離它最近的站，如果那站已經在車子後面，下一站才是「下一站」
    var next = stopPts.length ? nearestIndex(stopPts, bus) : 0;
    if (next < stopPts.length - 1 && line.length && nearestIndex(line, stopPts[next]) < k) next += 1;
    return { passed: line.slice(0, k + 1), ahead: [bus].concat(line.slice(k + 1)), next: next };
  }

  var BUS_MPS = 5;   // 市區公車平均約時速 18 公里
  var DWELL_S = 20;  // 每站停靠
  /** 公車到後面每一站的時間：TDX 有這台車的預估就用，沒有就從前一站（或車子現在的位置）依距離推估 */
  function busStopTimes(route, bus, next) {
    function meters(a, b) {
      var kx = 111320 * Math.cos((a[1] + b[1]) / 2 * Math.PI / 180);
      return Math.hypot((a[0] - b[0]) * kx, (a[1] - b[1]) * 110574) * 1.25;  // 路不是直的
    }
    var out = route.stops.map(function () { return null; });
    var t = Date.now();
    var prev = bus;
    for (var i = next; i < route.stops.length; i++) {
      var stop = route.stops[i];
      var here = [stop.lon, stop.lat];
      var known = stop.eta != null && stop.eta >= 0;
      t = known ? Date.now() + stop.eta * 1000 : t + (meters(prev, here) / BUS_MPS + (i > next ? DWELL_S : 0)) * 1000;
      out[i] = { text: App.fmt.time(new Date(t).toISOString()), guess: !known };
      prev = here;
    }
    return out;
  }

  /** 點公車：畫出這條路線，彈出視窗列出每一站的時間 */
  function showBusRoute(p, at, info, token) {
    if (!p.route_id || !p.route) {
      info.textContent = '';
      return;
    }
    info.textContent = '正在讀取路線…';
    App.api('bus_route.php', { city: p.city || App.state.city, route_id: p.route_id, route: p.route, direction: Number(p.direction) === 1 ? 1 : 0,
      plate: p.plate || '' }).then(function (route) {
      if (routeOwner !== token) return;
      if (!route.stops.length && !route.shape) {
        info.textContent = '找不到這條路線的站牌資料。';
        return;
      }
      var color = App.modes.info('bus').color;
      var parts = splitRoute(route, at);
      var feats = [lineFeature(parts.passed, 'passed', color), lineFeature(parts.ahead, 'ahead', color)]
        .filter(function (f) { return f.geometry.coordinates.length >= 2; });
      route.stops.forEach(function (stop, i) {
        feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [stop.lon, stop.lat] },
          properties: { part: i >= parts.next ? 'ahead' : 'passed', end: i === route.stops.length - 1 ? 1 : 0, color: color, name: stop.name } });
      });
      setRoute(feats);
      var times = busStopTimes(route, at, parts.next);
      var list = App.h('ol', { class: 'pop-stops' });
      route.stops.forEach(function (stop, i) {
        var t = times[i];
        list.appendChild(App.h('li', { class: i < parts.next ? 'is-passed' : '' }, [
          App.h('time', t ? { class: t.guess ? 'pop-guess' : 'pop-eta', title: t.guess ? '依距離推估' : 'TDX 預估到站' } : null, t ? t.text : ''),
          App.h('span', null, stop.name)
        ]));
      });
      var last = route.stops[route.stops.length - 1];
      var left = route.stops.length - parts.next;
      $(info).empty().append(App.h('span', { class: 'pop-route-to' }, last ? '往 ' + last.name : ''), list,
        left > 0 ? App.h('span', { class: 'pop-route-left' }, '還有 ' + left + ' 站・粗體是預估到站、灰色依距離推估') : null);
      var target = list.children[Math.max(0, parts.next - 1)];
      if (target) list.scrollTop = Math.max(0, target.offsetTop - 8);
    }, function (err) {
      if (routeOwner === token) info.textContent = '路線讀取失敗：' + err.message;
    });
  }

  /** 點臺鐵、高鐵：畫出這班車的整條路線，彈出視窗列出每一站的時刻（誤點的話加上預估時間） */
  function showTrainRoute(system, p, info, token) {
    if (!p.no) return;
    info.textContent = '正在讀取停靠站…';
    App.api('train.php', { system: system, no: p.no }).then(function (run) {
      if (routeOwner !== token) return;
      var color = App.modes.info(system).color;
      var feats = [lineFeature(run.passed, 'passed', color), lineFeature(run.ahead, 'ahead', color)]
        .filter(function (f) { return f.geometry.coordinates.length >= 2; });
      run.stops.forEach(function (stop, i) {
        feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [stop.lon, stop.lat] },
          properties: { part: stop.passed ? 'passed' : 'ahead', end: i === run.stops.length - 1 ? 1 : 0, color: color, name: stop.name } });
      });
      setRoute(feats);
      var list = App.h('ol', { class: 'pop-stops' });
      var firstAhead = null;
      run.stops.forEach(function (stop) {
        var planned = stop.arr || stop.dep || '';
        var li = App.h('li', { class: stop.passed ? 'is-passed' : stop.here ? 'is-here' : '' }, [
          App.h('time', null, planned),
          stop.est && stop.est !== planned ? App.h('time', { class: 'pop-est' }, stop.est) : null,
          App.h('span', null, stop.name)
        ]);
        if (!stop.passed && !firstAhead) firstAhead = li;
        list.appendChild(li);
      });
      $(info).empty().append(App.h('span', { class: 'pop-route-to', style: { color: color } }, '往 ' + run.to), list);
      if (firstAhead) list.scrollTop = Math.max(0, firstAhead.offsetTop - 36);
    }, function (err) {
      if (routeOwner === token) info.textContent = '停靠站讀取失敗：' + err.message;
    });
  }

  /** 資料庫記下的 GPS 點：這台車剛剛實際開過哪裡 */
  function showTrail(plate, note) {
    note.textContent = '讀取中…';
    App.api('trail.php', { plate: plate, minutes: 30 }).then(function (res) {
      if (res.points.length < 2) {
        note.textContent = '還沒有軌跡紀錄：公車圖層開著時，資料庫才會記錄位置。';
        return;
      }
      var src = trailLayer.getSource();
      src.clear(true);
      src.addFeatures(geojson.readFeatures({ type: 'Feature', properties: {},
        geometry: { type: 'LineString', coordinates: res.points.map(function (p) { return [p.lon, p.lat]; }) } },
      { featureProjection: 'EPSG:3857' }));
      note.textContent = '已畫出 ' + res.points.length + ' 個 GPS 點（' + clockOf(res.points[0].time) + ' 起）';
    }, function (err) {
      note.textContent = err.message;
    });
  }

  function button(text, primary, onClick) {
    return App.h('button', { type: 'button', class: 'pop-btn pop-wide' + (primary ? ' is-primary' : ''), onclick: onClick }, text);
  }

  function onVehicleClick(feature) {
    var id = feature.get('live');
    var p = feature.getProperties();
    if (id === 'flight') {  // 飛機：在面板打開航班資料（像空域儀表板的右欄）
      App.map.closePopup();
      App.emit('sheet', { kind: 'flight', icao24: p.icao24, callsign: p.callsign });
      return;
    }
    if (id === 'ship' && p.mmsi) {  // 船：在面板打開船的資料
      App.map.closePopup();
      App.emit('sheet', { kind: 'ship', mmsi: p.mmsi });
      return;
    }
    var coord = feature.getGeometry().getCoordinates();
    var at = App.map.lonLat(coord);
    var token = ++routeOwner;
    routeLayer.getSource().clear();
    trailLayer.getSource().clear();
    var box;
    if (id === 'bus') {
      var info = App.h('div', { class: 'pop-route' });
      box = vehiclePopup(id, p, info);
      box.appendChild(App.h('div', { class: 'pop-actions' }, button('看整條路線動態', true, function () {
        App.map.closePopup();
        App.emit('sheet', { kind: 'bus', route: s(p, 'route'), routeId: s(p, 'route_id'), city: p.city || App.state.city,
          direction: Number(p.direction) === 1 ? 1 : 0 });
      })));
      if (p.plate) {
        var note = App.h('p', { class: 'pop-note' });
        box.appendChild(App.h('div', { class: 'pop-actions' }, button('畫出最近 30 分鐘的軌跡', false, function () { showTrail(String(p.plate), note); })));
        box.appendChild(note);
      }
      showBusRoute(p, at, info, token);
    } else if (id === 'tra' || id === 'thsr') {
      var trainInfo = App.h('div', { class: 'pop-route' });
      box = vehiclePopup(id, p, trainInfo);
      box.appendChild(App.h('div', { class: 'pop-actions' }, button('看完整時刻表', true, function () {
        App.map.closePopup();
        App.emit('sheet', { kind: 'train', system: id, no: s(p, 'no') });
      })));
      showTrainRoute(id, p, trainInfo, token);
    } else if (id === 'metro' && p.operator && p.line) {
      box = vehiclePopup(id, p);
      box.appendChild(App.h('div', { class: 'pop-actions' }, button('看整條路線', true, function () {
        App.map.closePopup();
        App.emit('sheet', { kind: 'metro', operator: s(p, 'operator'), line: s(p, 'line'), headsign: s(p, 'headsign') });
      })));
    } else {
      box = vehiclePopup(id, p);
    }
    routePopup = box;
    App.map.openPopup(coord, box);
  }

  // ---------- 啟動 ----------
  function init() {
    networkLayer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), style: networkStyle, zIndex: Z_INDEX.network }));
    routeLayer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), style: routeStyle, zIndex: Z_INDEX.route }));
    trailLayer = App.map.addLayer(new ol.layer.Vector({ source: new ol.source.Vector(), style: trailStyle, zIndex: Z_INDEX.trail }));
    IDS.forEach(function (id) {
      layers[id] = App.map.addLayer(new ol.layer.Vector({
        source: new ol.source.Vector(), style: id === 'bike' ? bikeStyle : id === 'flight' ? flightStyle : id === 'ship' ? shipStyle : vehicleStyle(id),
        zIndex: Z_INDEX[id], visible: !!on[id], declutter: RAIL_OR_BUS[id] ? 'map' : false,
        updateWhileAnimating: false, updateWhileInteracting: false
      }));
    });
    IDS.forEach(function (id) { if (on[id]) start(id); });
    loadNetwork();
    updateLoading();

    App.on('feature-click', function (feature) {
      if (feature.get('live')) onVehicleClick(feature);
    });
    // 彈出視窗關掉或換成別的：清掉畫上去的路線
    App.on('popup-close', function () { if (routePopup) { routePopup = null; clearRoute(); } });
    App.on('popup-open', function (content) { if (routePopup && content !== routePopup) { routePopup = null; clearRoute(); } });
    App.on('city', function () {
      Object.keys(PER_CITY).forEach(function (id) {
        stop(id);
        st[id] = blank();
        draw(id);
        if (on[id]) start(id);
      });
      networkCity = null;
      loadNetwork();
      changed();
    });
    // 切到別的瀏覽器分頁就暫停，節省 TDX 呼叫次數
    document.addEventListener('visibilitychange', function () {
      IDS.forEach(function (id) {
        if (document.hidden) stop(id);
        else if (on[id]) start(id);
      });
    });
  }

  // ---------- 地圖分頁的面板 ----------
  function paintChip(btn, id) {
    var info = App.modes.info(id);
    var active = !!on[id];
    var mark = V.isVehicle(id)
      ? App.h('span', { class: 'veh-chip', 'aria-hidden': 'true' }, V.glyph(id === 'flight' ? 'plane' : id, active ? info.ink : info.color, active ? info.color : 'var(--panel)', id === 'flight' ? 13 : 11))
      : App.h('span', { class: 'kind-chip', 'aria-hidden': 'true' }, info.glyph);
    $(btn).empty().append(mark, App.h('span', null, id === 'bike' ? '公共自行車' : info.label));
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }

  function chips() {
    var wrap = App.h('div', { class: 'live-modes', role: 'group', 'aria-label': '顯示的交通工具' });
    IDS.forEach(function (id) {
      var info = App.modes.info(id);
      var btn = App.h('button', { type: 'button', class: 'live-chip', 'data-layer': id, style: { '--c': info.color, '--ci': info.ink } });
      paintChip(btn, id);
      btn.addEventListener('click', function () { toggle(id); });
      wrap.appendChild(btn);
    });
    wrap.appendChild(App.stationChip());
    return wrap;
  }

  function statusText(id) {
    var s0 = st[id];
    var label = id === 'bike' ? '公共自行車' : App.modes.info(id).label;
    if (s0.error && s0.updated) return { text: label + '：更新失敗（' + s0.error + '）', cls: 'is-error' };
    if (s0.error) return { text: label + '：' + s0.error, cls: 'is-error' };
    if (!s0.updated) return { text: label + '：' + (s0.loading || '載入中'), cls: 'is-loading' };
    var n = (s0.data.features || []).length;
    var time = App.fmt.time(s0.updated.toISOString());
    if (id === 'metro' && n === 0 && !Object.keys(s0.data.systems || {}).length) return { text: label + '：這個縣市沒有捷運、輕軌', cls: '' };
    return { text: label + '：' + n + ' ' + UNIT[id] + '，' + time + ' 更新' + (s0.loading ? '（' + s0.loading + '）' : ''), cls: '' };
  }

  function statusItems() {
    return IDS.filter(function (id) { return on[id]; }).map(function (id) {
      var t = statusText(id);
      return App.h('li', { class: t.cls, style: { '--c': App.modes.info(id).color } }, t.text);
    });
  }

  App.live = {
    init: init,
    chips: chips,
    statusItems: statusItems,
    isOn: function (id) { return !!on[id]; },
    IDS: IDS,
    /** 分享網址打開時：照網址設定圖層開關 */
    setLayers: function (ids) { IDS.forEach(function (id) { if (!!on[id] !== (ids.indexOf(id) >= 0)) toggle(id); }); },
    clearRoute: clearRoute,
    BAND_COLORS: BAND_COLORS,
    /** 某個圖層最新的資料（GeoJSON） */
    current: function (id) { return st[id] && st[id].data; },
    /** 標出選中的飛機（洋紅色、大一點） */
    selectFlight: function (icao) { selectedFlight = icao; if (layers.flight) layers.flight.changed(); },
    /** 路線頁用：畫一條路線（已走過灰色、接下來彩色）和站點 */
    drawRoute: function (coords, stops, color, passedUpTo) {
      clearRoute();
      var feats = [];
      if (coords && coords.length >= 2) feats.push(lineFeature(coords, 'ahead', color));
      (stops || []).forEach(function (st, i) {
        feats.push({ type: 'Feature', geometry: { type: 'Point', coordinates: [st.lon, st.lat] },
          properties: { part: passedUpTo != null && i < passedUpTo ? 'passed' : 'ahead', end: i === 0 || i === stops.length - 1 ? 1 : 0, color: color } });
      });
      setRoute(feats);
    }
  };
})(window.App);
