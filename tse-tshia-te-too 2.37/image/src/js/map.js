// 地圖（OpenLayers）：底圖、車站圖層、標記、彈出視窗。
// 課堂講義「OpenLayers - Getting started」：ol.Map + ol.View + 圖層（ol.layer.Tile、ol.layer.Vector）。
(function (App) {
  'use strict';

  var TDX_CREDIT = '資料介接「交通部 TDX 平臺」';
  var NLSC = '© <a href="https://maps.nlsc.gov.tw/" target="_blank" rel="noopener">內政部國土測繪中心</a>';

  // 底圖：國土測繪中心的 WMTS、OpenStreetMap、Esri 衛星影像、課堂上的 Google 圖磚網址
  var BASEMAPS = {
    gray: { label: '灰階地圖', url: 'https://wmts.nlsc.gov.tw/wmts/EMAP01/default/GoogleMapsCompatible/{z}/{y}/{x}', maxZoom: 18, credit: NLSC },
    color: { label: '彩色地圖', url: 'https://wmts.nlsc.gov.tw/wmts/EMAP/default/GoogleMapsCompatible/{z}/{y}/{x}', maxZoom: 18, credit: NLSC },
    photo: { label: '衛星影像', url: 'https://wmts.nlsc.gov.tw/wmts/PHOTO2/default/GoogleMapsCompatible/{z}/{y}/{x}', maxZoom: 18, credit: NLSC, dark: true },
    osm: { label: 'OpenStreetMap', url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', maxZoom: 19, credit: '© OpenStreetMap 貢獻者' },
    esri: {
      label: 'Esri 衛星影像', url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
      maxZoom: 19, credit: 'Esri、Maxar、Earthstar Geographics', dark: true
    },
    // 課堂講義的寫法：https://mt{0-3}.google.com/vt/lyrs=m&x={x}&y={y}&z={z}（m 道路、y 衛星混合）
    gmap: { label: 'Google 地圖', url: 'https://mt{0-3}.google.com/vt/lyrs=m&hl=zh-TW&x={x}&y={y}&z={z}&scale={s}', maxZoom: 20, credit: '© Google', hidpi: 'scale' },
    gsat: { label: 'Google 衛星', url: 'https://mt{0-3}.google.com/vt/lyrs=y&hl=zh-TW&x={x}&y={y}&z={z}&scale={s}', maxZoom: 20, credit: '© Google', dark: true, hidpi: 'scale' }
  };
  // CARTO 的圖磚要 API 金鑰（.env 的 CARTO_API_KEY，由 api/client_config.php 帶過來）；沒有金鑰會出現浮水印，所以不列出來
  var CARTO_KEY = (window.APP_CONFIG && window.APP_CONFIG.carto_key) || '';
  if (CARTO_KEY) {
    var ck = '?key=' + encodeURIComponent(CARTO_KEY);
    BASEMAPS.carto = { label: '淺色地圖（高解析度）', url: 'https://basemaps.cartocdn.com/rastertiles/light_all/{z}/{x}/{y}{r}.png' + ck, maxZoom: 20,
      credit: '© OpenStreetMap 貢獻者 © CARTO', hidpi: 'r' };
    BASEMAPS.voyager = { label: '彩色地圖（高解析度）', url: 'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png' + ck, maxZoom: 20,
      credit: '© OpenStreetMap 貢獻者 © CARTO', hidpi: 'r' };
  }
  // 螢幕的像素密度（手機通常是 2、3）：有高解析度圖磚的底圖就抓兩倍大的
  var HIDPI = (window.devicePixelRatio || 1) >= 1.5;
  var DEFAULT_BASEMAP = CARTO_KEY && HIDPI ? 'carto' : 'gray';  // 有 CARTO 金鑰：手機預設用高解析度淺色地圖
  /** 存下來的底圖已經不存在（例如之前選了 CARTO）：改回預設 */
  function savedBasemap() {
    var id = App.store.load('basemap', DEFAULT_BASEMAP);
    if (!BASEMAPS[id]) { id = DEFAULT_BASEMAP; App.store.save('basemap', id); }
    return id;
  }

  var map, baseLayer, stationLayer, markerLayer, popup, popupEl;
  var stationsOn = App.store.load('show-stations', true);
  var stationXhr = null;

  function lonLat(coord) { return ol.proj.toLonLat(coord); }
  function proj(lon, lat) { return ol.proj.fromLonLat([lon, lat]); }

  function baseSource(id) {
    var b = BASEMAPS[id] || BASEMAPS.gray;
    var url = b.url, ratio = 1;
    if (b.hidpi === 'scale') { url = url.replace('{s}', HIDPI ? '2' : '1'); ratio = HIDPI ? 2 : 1; }
    if (b.hidpi === 'r') {
      url = url.replace('{r}', HIDPI ? '@2x' : '');
      ratio = HIDPI ? 2 : 1;
    }
    return new ol.source.XYZ({ url: url, maxZoom: b.maxZoom, attributions: b.credit + '｜' + TDX_CREDIT, crossOrigin: null, tilePixelRatio: ratio,
      // 沒有高解析度圖磚的底圖：縮放到兩層之間時，用比較細的那一層
      zDirection: HIDPI && ratio === 1 ? 1 : 0 });
  }

  // ---------- 車站圖層 ----------
  var KIND_ZOOM = { thsr: 7, tra: 10, metro: 11.5, lightrail: 11.5, hub: 13, bus: 16, bike: 16 };

  function zoomOf(resolution) {
    return map.getView().getZoomForResolution(resolution);
  }

  var styleCache = {};
  /** 車站：依運具的圖示（軌道方形、公車和機場圓形、港口菱形），名稱碰到車或別的名稱會自己讓開 */
  function stationStyle(feature, resolution) {
    var p = feature.get('place');
    var z = zoomOf(resolution);
    if (z < (KIND_ZOOM[p.kind] || 14)) return null;
    var big = p.kind === 'tra' || p.kind === 'thsr' || p.kind === 'hub' || p.kind === 'air';
    var label = !p.nolabel && z >= (p.kind === 'bus' || p.kind === 'bike' ? 17.5 : big ? 13 : 14.5);
    var px = (p.kind === 'bus' || p.kind === 'bike' ? 15 : big ? 19 : 16) + (z >= 15 ? 3 : 0);
    var key = p.kind + '|' + (label ? p.name : '') + '|' + px;
    if (!styleCache[key]) {
      var g = App.modes.placeGlyph(p.kind);
      var image = App.vehicles.placeKind(p.kind)
        ? new ol.style.Icon({ src: App.vehicles.placeUrl(p.kind, g.color, g.ink), scale: px / 22 / App.vehicles.RATIO, declutterMode: 'none' })
        : new ol.style.Circle({ radius: px / 3, fill: new ol.style.Fill({ color: '#FFFFFF' }), stroke: new ol.style.Stroke({ color: g.color, width: 2.5 }),
          declutterMode: 'none' });
      styleCache[key] = new ol.style.Style({
        image: image,
        text: label ? new ol.style.Text({
          text: p.name, offsetY: -px / 2 - 11, font: '500 12px "Noto Sans TC", sans-serif',
          fill: new ol.style.Fill({ color: '#1C2A32' }), stroke: new ol.style.Stroke({ color: 'rgba(255,255,255,.9)', width: 3 })
        }) : undefined,
        zIndex: big ? 3 : 1
      });
    }
    return styleCache[key];
  }

  // 同一個地方的「臺北」「台北」「台北車站」只寫一次名字（高鐵 > 臺鐵 > 捷運）
  var LABEL_RANK = { hub: 0, thsr: 1, tra: 2, air: 2, ferry: 2, metro: 3, lightrail: 4, bus: 5, bike: 6 };
  function sameName(n) { return String(n || '').replace(/台/g, '臺').replace(/(火車站|車站|站)$/, '').trim(); }
  function markDuplicateLabels(places) {
    var sorted = places.slice().sort(function (a, b) { return (LABEL_RANK[a.kind] || 9) - (LABEL_RANK[b.kind] || 9); });
    var kept = [];
    sorted.forEach(function (p) {
      var n = sameName(p.name);
      p.nolabel = kept.some(function (k) { return k.n === n && Math.abs(k.lat - p.lat) < 0.006 && Math.abs(k.lon - p.lon) < 0.006; });
      if (!p.nolabel) kept.push({ n: n, lat: p.lat, lon: p.lon });
    });
  }

  function refreshStations() {
    if (!map) return;
    var z = map.getView().getZoom();
    if (!stationsOn || z < 10) {
      stationLayer.getSource().clear();
      return;
    }
    var kinds = ['tra', 'thsr', 'air'];
    if (z >= 8) kinds.push('ferry');
    if (z >= 11.5) kinds.push('metro', 'lightrail');
    if (z >= 13) kinds.push('hub');
    if (z >= 16) kinds.push('bus');
    if (z >= 16 && !(App.live && App.live.isOn && App.live.isOn('bike'))) kinds.push('bike');  // 公共自行車圖層開著時，YouBike 站只畫一次（圖層那個有車數）
    var ext = ol.proj.transformExtent(map.getView().calculateExtent(map.getSize()), 'EPSG:3857', 'EPSG:4326');
    if (stationXhr) stationXhr.abort();
    stationXhr = $.ajax({
      url: 'api/in_view.php', dataType: 'json',
      data: { west: ext[0].toFixed(5), south: ext[1].toFixed(5), east: ext[2].toFixed(5), north: ext[3].toFixed(5), kinds: kinds.join(',') },
      success: function (res) {
        var src = stationLayer.getSource();
        src.clear();
        markDuplicateLabels(res.places || []);
        src.addFeatures((res.places || []).map(function (p) {
          return new ol.Feature({ geometry: new ol.geom.Point(proj(p.lon, p.lat)), place: p, type: 'station' });
        }));
      }
    });
  }

  // ---------- 標記（出發地、目的地、選到的點） ----------
  function pinStyle(color, glyph) {
    var size = 34;
    var canvas = document.createElement('canvas');
    var ratio = window.devicePixelRatio || 1;
    canvas.width = size * ratio;
    canvas.height = (size + 10) * ratio;
    var c = canvas.getContext('2d');
    c.scale(ratio, ratio);
    c.fillStyle = color;
    c.strokeStyle = '#FFFFFF';
    c.lineWidth = 2.5;
    c.beginPath();
    c.arc(size / 2, size / 2, size / 2 - 2, Math.PI * 0.8, Math.PI * 2.2);
    c.lineTo(size / 2, size + 8);
    c.closePath();
    c.fill();
    c.stroke();
    c.fillStyle = '#FFFFFF';
    c.font = '700 15px "Noto Sans TC", sans-serif';
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    c.fillText(glyph, size / 2, size / 2 + 1);
    return new ol.style.Style({
      image: new ol.style.Icon({ src: canvas.toDataURL(), scale: 1 / ratio, anchor: [0.5, 1] }), zIndex: 50
    });
  }
  var PIN_STYLES = {};
  function markerStyle(feature) {
    var k = feature.get('marker');
    if (!PIN_STYLES[k]) {
      PIN_STYLES[k] = k === 'from' ? pinStyle('#1C2A32', '起') : k === 'to' ? pinStyle('#C2362B', '終')
        : k === 'me' ? new ol.style.Style({ image: new ol.style.Circle({ radius: 8, fill: new ol.style.Fill({ color: '#2F6FE0' }), stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 3 }) }), zIndex: 60 })
          : pinStyle('#2F6FE0', '●');
    }
    return PIN_STYLES[k];
  }

  // ---------- 彈出視窗 ----------
  var wideMq = window.matchMedia('(min-width: 900px)');
  var popFit = { until: 0, moved: false, sheetPrev: null, finger: false, pending: false };

  function openPopup(coord, content) {
    var wasOpen = popup.getPosition() !== undefined;
    $(popupEl).empty().append(
      App.h('button', { type: 'button', class: 'ol-popup-close', 'aria-label': '關閉', onclick: function () { closePopup(); } }, '×'),
      App.h('div', { class: 'ol-popup-scroll' }, content)
    );
    popup.setPosition(coord);
    if (!wasOpen) App.nav.push('popup', function () { closePopup(true); });
    popFit.moved = false;
    popFit.until = Date.now() + 4000;  // 4 秒內內容變高（路線資訊晚一點才載入）就再置中一次
    if (wideMq.matches) {
      popupEl.style.maxWidth = '';
      requestAnimationFrame(function () { if (popup.panIntoView) popup.panIntoView({ animation: { duration: reduceMotion() ? 0 : 200 }, margin: 24 }); });
    } else {
      lowerSheet();
      requestAnimationFrame(function () { centerPopup(true); });
    }
    App.emit('popup-open', content);
  }

  /** 手機：打開彈出視窗時面板先降到最低，地圖露出來；關掉時再回到原本的高度 */
  function lowerSheet() {
    var app = document.getElementById('app');
    if (!App.sheet || App.sheet.isWide() || app.classList.contains('is-sheet-empty')) return;
    var cur = App.sheet.current();
    if (cur === 'peek') return;
    if (!app.classList.contains('is-popup-peek')) popFit.sheetPrev = cur;
    app.classList.add('is-popup-peek');
    App.sheet.snap('peek');
  }
  function restoreSheet() {
    var app = document.getElementById('app');
    if (!app.classList.contains('is-popup-peek')) return;
    app.classList.remove('is-popup-peek');
    if (popFit.sheetPrev && App.sheet && App.sheet.current() === 'peek' && !App.sheet.isWide()) App.sheet.snap(popFit.sheetPrev);
    popFit.sheetPrev = null;
  }

  /**
   * 手機：把點到的車（和它的資訊框）移到「看得到的地圖」正中間：
   * 上面扣掉搜尋列、下面扣掉面板、右邊扣掉地圖按鈕；資訊框太高就在框裡捲，不會被擋住。
   */
  function centerPopup(animate) {
    var coord = popup.getPosition();
    if (!map || coord === undefined || wideMq.matches) return;
    if (popFit.finger) { popFit.pending = true; return; }  // 等手指放開再移
    var size = map.getSize();
    if (!size || !size[1]) return;
    var pad = map.getView().padding || [0, 0, 0, 0];
    var mapBox = map.getTargetElement().getBoundingClientRect();
    var left = 10, right = size[0] - 10;
    var tools = document.querySelector('.map-tools');
    if (tools && tools.offsetParent) {
      var tl = tools.getBoundingClientRect().left - mapBox.left - 8;
      if (tl - left >= 240) right = Math.min(right, tl);  // 右邊那排按鈕：夠寬的話整個避開
    }
    var top = pad[0] + 8, bottom = size[1] - pad[2] - 8;
    var below = 18;  // 資訊框下緣到點的距離（小三角形）＋車的圖示露出來
    var scroller = popupEl.querySelector('.ol-popup-scroll');
    popupEl.style.maxWidth = Math.round(right - left) + 'px';
    if (scroller) {
      var chrome = popupEl.offsetHeight - scroller.offsetHeight;  // 框的上下留白
      scroller.style.maxHeight = Math.max(96, Math.round(bottom - top - below - 14 - chrome)) + 'px';
    }
    var w = popupEl.offsetWidth, h = popupEl.offsetHeight;
    var block = h + 14 + below;
    var targetY = top + Math.max(0, (bottom - top - block) / 2) + h + 14;
    var targetX = Math.min(Math.max((left + right) / 2, left + w / 2), right - w / 2);
    var px = map.getPixelFromCoordinate(coord);
    if (!px) return;
    var dx = px[0] - targetX, dy = px[1] - targetY;
    if (Math.abs(dx) < 3 && Math.abs(dy) < 3) return;
    var view = map.getView();
    var c = map.getPixelFromCoordinate(view.getCenter());
    var next = map.getCoordinateFromPixel([c[0] + dx, c[1] + dy]);
    if (animate && !reduceMotion()) view.animate({ center: next, duration: 260 });
    else view.setCenter(next);
  }

  function closePopup(fromNav) {
    if (popup.getPosition() === undefined) return;
    if (fromNav !== true) App.nav.done('popup');
    popup.setPosition(undefined);
    popupEl.style.maxWidth = '';
    restoreSheet();
    App.emit('popup-close');
  }

  /** 地圖上方的「載入中」提示：好幾個功能可以同時要顯示，key 分開記 */
  var loadingNotes = {};
  function setLoading(key, text) {
    if (text) loadingNotes[key] = text;
    else delete loadingNotes[key];
    var all = Object.keys(loadingNotes).map(function (k) { return loadingNotes[k]; });
    $('#map-loading').text(all.join('　')).prop('hidden', !all.length);
  }

  /** 地圖上任意一點 → 地點（先用座標當名字，附近 150 公尺有車站、地標就改成「○○附近」） */
  function pinPlace(ll) {
    var lat = +ll[1].toFixed(6), lon = +ll[0].toFixed(6);
    return { id: 'pin:' + lat + ',' + lon, name: lat.toFixed(5) + ', ' + lon.toFixed(5), kind: 'pin', lat: lat, lon: lon };
  }
  function nameNear(place, done) {
    App.api('nearby.php', { lat: place.lat.toFixed(6), lon: place.lon.toFixed(6), radius: 150 }, { timeout: 8000 }).then(function (r) {
      var near = (r.places || [])[0];
      if (near && near.name) { place.name = near.name + '附近'; done(place); }
    }, function () { /* 查不到地名就用座標 */ });
  }

  /** 長按（手機）或按右鍵（電腦）：從這裡出發、到這裡、附近站點、複製座標 */
  function pickMenu(coord) {
    var place = pinPlace(lonLat(coord));
    var title = App.h('h3', null, '地圖上的點');
    var sub = App.h('p', { class: 'pop-coord' }, '緯度 ' + place.lat.toFixed(5) + '、經度 ' + place.lon.toFixed(5));
    openPopup(coord, App.h('div', { class: 'pop' }, [
      title, sub,
      App.h('div', { class: 'pop-actions' }, [
        App.h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () { closePopup(); App.emit('pick', 'from', place); } }, '從這裡出發'),
        App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { closePopup(); App.emit('pick', 'to', place); } }, '到這裡'),
        App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { closePopup(); App.emit('nearby', place); } }, '附近站點'),
        App.h('button', { type: 'button', class: 'pop-btn', title: '複製「緯度, 經度」（WGS84，小數 6 位）', onclick: function () { App.copyText(place.lat.toFixed(6) + ', ' + place.lon.toFixed(6), '座標已複製（緯度, 經度）'); } }, '複製座標')
      ])
    ]));
    nameNear(place, function (p) { title.textContent = p.name; });
  }

  // ---------- 地圖控制項：放大縮小、指北、全螢幕、定位、圖層 ----------
  var meFeature = null;
  function locate(btn) {
    if (!('geolocation' in navigator)) return App.toast('這個瀏覽器不能定位');
    btn.classList.add('is-busy');
    navigator.geolocation.getCurrentPosition(function (pos) {
      btn.classList.remove('is-busy');
      var c = proj(pos.coords.longitude, pos.coords.latitude);
      if (!meFeature) meFeature = new ol.Feature({ marker: 'me' });
      meFeature.setGeometry(new ol.geom.Point(c));
      var src = markerLayer.getSource();
      if (src.getFeatures().indexOf(meFeature) < 0) src.addFeature(meFeature);
      map.getView().animate({ center: c, zoom: Math.max(map.getView().getZoom(), 16), duration: 400 });
    }, function (err) {
      btn.classList.remove('is-busy');
      App.toast(err.code === err.PERMISSION_DENIED ? '沒有定位權限：請在瀏覽器設定允許定位' : '定位失敗，請稍後再試（需要 https 或 localhost 網址）');
    }, { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
  }

  var tripBtn = null, tripFit = null;
  function toolButton(label, path, onClick) {
    var b = App.h('button', { type: 'button', title: label, 'aria-label': label, onclick: function () { onClick(b); } },
      App.h('span', { html: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' + path + '"/></svg>' }));
    return b;
  }

  function buildControls() {
    var list = [];
    var C = ol.control;
    if (C.Zoom) list.push(new C.Zoom({ zoomInTipLabel: '放大', zoomOutTipLabel: '縮小' }));
    tripBtn = toolButton('看全程', 'M6 19a2 2 0 1 0 0-.01M18 7a2 2 0 1 0 0-.01M7.5 17.5C10 14 8 11 12 10s5-1 4.5-1.5', function () { if (tripFit) tripFit(); });
    tripBtn.classList.add('tool-trip');
    tripBtn.hidden = true;
    var moreBtn = toolButton('更多地圖工具', 'M6 12h.01M12 12h.01M18 12h.01', function (b) {
      var open = !tools.classList.contains('is-more');
      tools.classList.toggle('is-more', open);
      b.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    moreBtn.classList.add('tool-more');
    var homeBtn = toolButton('回到預設視野', 'M4 11l8-7 8 7M6 9v11h12V9', function () { App.emit('home-view'); });
    var presentBtn = toolButton('展示模式（全螢幕、收起面板）', 'M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5', function () { togglePresent(); });
    homeBtn.classList.add('tool-minor');
    presentBtn.classList.add('tool-minor');
    var locBtn = toolButton('我的位置', 'M12 3v3M12 18v3M3 12h3M18 12h3M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8', locate);
    var layerBtn = toolButton('圖層與圖例', 'M12 3l9 5-9 5-9-5zM3 13l9 5 9-5', function (b) { App.emit('layer-panel', b); });
    locBtn.classList.add('tool-loc');
    layerBtn.classList.add('tool-layers');
    homeBtn.classList.add('tool-home');
    presentBtn.classList.add('tool-present');
    var tools = App.h('div', { class: 'map-tools ol-unselectable ol-control', role: 'toolbar', 'aria-label': '地圖工具' }, [
      locBtn, tripBtn, layerBtn, homeBtn, presentBtn, moreBtn
    ]);
    // 「更多」展開後點了其中一個、或點地圖：收回去
    tools.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('button');
      if (b && b !== moreBtn && b.classList.contains('is-overflow')) { tools.classList.remove('is-more'); moreBtn.setAttribute('aria-expanded', 'false'); }
    });
    list.push(C.Control ? new C.Control({ element: tools }) : { element: tools });
    if (C.Rotate) list.push(new C.Rotate({ tipLabel: '地圖轉回正北' }));
    if (C.Attribution) list.push(new C.Attribution({ collapsible: true, collapsed: window.innerWidth < 900, tipLabel: '圖資來源' }));
    if (C.ScaleLine) list.push(new C.ScaleLine({ units: 'metric', minWidth: 72, maxWidth: 140 }));
    return list;
  }

  /**
   * 展示模式：收起面板、分頁、搜尋列，只留地圖、比例尺、圖資來源和「離開展示」；瀏覽器支援就順便全螢幕。
   * 離開時回到原本的地圖中心、縮放，面板和查詢都還在（同一張地圖，不會多開一張）。
   */
  var presentView = null;
  function togglePresent(force) {
    var app = document.getElementById('app');
    var on = force != null ? force : !app.classList.contains('is-present');
    if (on === app.classList.contains('is-present')) return;
    if (on) {
      presentView = App.map.saveView();
      app.classList.add('is-present');
      var exit = App.h('button', { type: 'button', class: 'present-exit', id: 'present-exit', onclick: function () { togglePresent(false); } }, '離開展示（Esc）');
      app.appendChild(exit);
      exit.focus();
      if (app.requestFullscreen && !document.fullscreenElement) app.requestFullscreen().catch(function () { /* 不能全螢幕也沒關係 */ });
      App.emit('close-overlays');
    } else {
      app.classList.remove('is-present');
      $('#present-exit').remove();
      if (document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(function () {});
      App.map.restoreView(presentView);
    }
    setTimeout(function () { map.updateSize(); if (App.sheet) App.sheet.padMap(); }, 60);
  }
  document.addEventListener('fullscreenchange', function () { if (!document.fullscreenElement) togglePresent(false); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !e.defaultPrevented && document.getElementById('app').classList.contains('is-present')) { e.preventDefault(); togglePresent(false); }
  });

  /** 拖曳起點、終點圖釘：放開時才通知（重新規劃也是放開後才做） */
  function enablePinDrag() {
    if (!ol.interaction || !ol.interaction.Translate) return;
    var tr = new ol.interaction.Translate({ layers: [markerLayer], filter: function (f) { var k = f.get('marker'); return k === 'from' || k === 'to'; }, hitTolerance: 6 });
    tr.on('translateend', function (e) {
      e.features.forEach(function (f) {
        var place = pinPlace(lonLat(f.getGeometry().getCoordinates()));
        App.emit('pin-moved', f.get('marker'), place);
        nameNear(place, function (p) { App.emit('pin-named', f.get('marker'), p); });
      });
    });
    map.addInteraction(tr);
  }

  var userMovedAt = 0, suppressClickUntil = 0, lastFit = null;
  var planAnim = { layer: null, timer: null };
  function reduceMotion() { return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches; }

  // ---------- 對外的函式 ----------
  App.map = {
    BASEMAPS: BASEMAPS,

    init: function (target) {
      var basemap = savedBasemap();
      baseLayer = new ol.layer.Tile({ source: baseSource(basemap), className: 'base-layer' });
      stationLayer = new ol.layer.Vector({ source: new ol.source.Vector(), style: stationStyle, zIndex: 10, declutter: 'map' });
      markerLayer = new ol.layer.Vector({ source: new ol.source.Vector(), style: markerStyle, zIndex: 100 });
      popupEl = App.h('div', { class: 'ol-popup' });
      popup = new ol.Overlay({ element: popupEl, positioning: 'bottom-center', offset: [0, -14] });  // 移動地圖自己來：手機置中、電腦 panIntoView
      if (window.ResizeObserver) new ResizeObserver(function () {  // 內容晚一點才載入、變高：還沒動過地圖就再置中
        if (popup.getPosition() !== undefined && !popFit.moved && Date.now() < popFit.until) centerPopup(true);
      }).observe(popupEl);
      var start = App.store.load('map-center', { lon: 121.5170, lat: 25.0478, zoom: 13 });
      map = new ol.Map({
        target: target,
        layers: [baseLayer, stationLayer, markerLayer],
        overlays: [popup],
        controls: buildControls(),
        view: new ol.View({ center: proj(start.lon, start.lat), zoom: start.zoom, maxZoom: 20, minZoom: 6 })
      });
      App.map.ol = map;
      enablePinDrag();
      // 開關公共自行車圖層：YouBike 站不重複畫（資料更新也會通知 layers-changed，只有開關真的變了才重抓）
      var bikeOn = null;
      App.on('layers-changed', function () {
        var now = !!(App.live && App.live.isOn && App.live.isOn('bike'));
        if (bikeOn !== null && now !== bikeOn) refreshStations();
        bikeOn = now;
      });
      // 分辨「使用者自己動地圖」和「程式移動」：手指或滑鼠拖曳、滾輪縮放才算
      ['pointerdrag', 'wheel'].forEach(function (n) {
        if (n === 'wheel') map.getViewport().addEventListener('wheel', function () { userMovedAt = Date.now(); popFit.moved = true; }, { passive: true });
        else map.on(n, function () { userMovedAt = Date.now(); popFit.moved = true; });
      });
      // 拖地圖、縮放時：玻璃先換成比較省力的樣子（少一點模糊），停下來再換回來，避免手機掉幀
      var app = document.getElementById('app');
      map.on('movestart', function () { app.classList.add('is-map-moving'); });
      map.on('moveend', function () { app.classList.remove('is-map-moving'); });
      map.on('moveend', function () {
        var c = lonLat(map.getView().getCenter());
        App.store.save('map-center', { lon: +c[0].toFixed(5), lat: +c[1].toFixed(5), zoom: +map.getView().getZoom().toFixed(2) });
        refreshStations();
        App.emit('moveend');
      });
      // 點地圖上的東西：車站 → 看板；車輛等其他圖層用 feature 的 type 分辨
      map.on('singleclick', function (evt) {
        if (Date.now() < suppressClickUntil) return;
        var hit = map.forEachFeatureAtPixel(evt.pixel, function (f) { return f; }, { hitTolerance: 6 });
        if (!hit) {
          closePopup();
          return;
        }
        var type = hit.get('type');
        if (type === 'station') App.emit('board', hit.get('place'));
        else App.emit('feature-click', hit, evt.coordinate);
      });
      // 滑鼠移到車上：游標變手指；車號標籤因為避讓被收起來時，用小提示把車號寫出來（03）
      var tip = null;
      map.on('pointermove', function (evt) {
        if (evt.dragging) return;
        var f = map.forEachFeatureAtPixel(evt.pixel, function (x) { return x; }, { hitTolerance: 6 });
        map.getTargetElement().style.cursor = f ? 'pointer' : '';
        var v = f && f.get && f.get('_v');
        var show = v && v.label && App.live && App.live.labelled && App.live.labelled()[v.key] !== true;
        if (!show) { if (tip) tip.hidden = true; return; }
        if (!tip) { tip = App.h('div', { class: 'map-tip', role: 'tooltip' }); map.getTargetElement().appendChild(tip); }
        tip.textContent = v.label + '・點一下看詳細';
        tip.style.left = Math.round(evt.pixel[0] + 14) + 'px';
        tip.style.top = Math.round(evt.pixel[1] - 34) + 'px';
        tip.hidden = false;
      });
      map.getViewport().addEventListener('mouseleave', function () { if (tip) tip.hidden = true; });
      // 右鍵、長按：選點
      var el = map.getViewport();
      el.addEventListener('contextmenu', function (e) {
        e.preventDefault();
        pickMenu(map.getEventCoordinate(e));
      });
      // 長按：手指不動 0.6 秒才算；移動超過 10 像素（拖地圖）或兩指（縮放）就取消
      var pressTimer = null, press0 = null;
      el.addEventListener('touchstart', function (e) {
        clearTimeout(pressTimer);
        if (e.touches.length !== 1) { press0 = null; return; }
        var t = e.touches[0];
        press0 = { x: t.clientX, y: t.clientY };
        pressTimer = setTimeout(function () {
          if (!press0) return;
          suppressClickUntil = Date.now() + 800;  // 放開手指時瀏覽器可能再送一次「點」：不要馬上把選單關掉
          if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) navigator.vibrate(12);  // Android：輕微震動，知道長按成功
          pickMenu(map.getEventCoordinate(t));
        }, 600);
      }, { passive: true });
      el.addEventListener('touchmove', function (e) {
        if (!press0) return;
        var t = e.touches[0];
        if (e.touches.length !== 1 || Math.abs(t.clientX - press0.x) > 10 || Math.abs(t.clientY - press0.y) > 10) { clearTimeout(pressTimer); press0 = null; }
      }, { passive: true });
      ['touchend', 'touchcancel'].forEach(function (n) {
        el.addEventListener(n, function () { clearTimeout(pressTimer); press0 = null; }, { passive: true });
      });
      // 手指還按著（長按跳出選單）時先不要移動地圖：不然放開手指時，瀏覽器送出的「點一下」會點到移過來的按鈕（例如 ×）
      el.addEventListener('touchstart', function () { popFit.finger = true; }, { passive: true, capture: true });
      ['touchend', 'touchcancel'].forEach(function (n) {
        el.addEventListener(n, function (e) {
          if (e.touches && e.touches.length) return;
          popFit.finger = false;
          if (popFit.pending) { popFit.pending = false; setTimeout(function () { centerPopup(true); }, 180); }
        }, { passive: true, capture: true });
      });
      // Esc：先關最上層的彈出視窗
      // Esc：彈出視窗也在返回順序（App.nav）裡，一次只關最上面那一層（nav.js）
      refreshStations();
      return map;
    },

    setBasemap: function (id) {
      if (!BASEMAPS[id]) return;
      App.store.save('basemap', id);
      baseLayer.setSource(baseSource(id));
      $(map.getTargetElement()).toggleClass('is-dark-base', !!BASEMAPS[id].dark);
      $('#app').toggleClass('is-dark-base', !!BASEMAPS[id].dark);  // 深色底圖：玻璃變實一點，字才看得清楚
    },
    basemap: savedBasemap,

    stationsOn: function () { return stationsOn; },
    toggleStations: function (on) {
      stationsOn = on;
      App.store.save('show-stations', on);
      refreshStations();
    },

    addLayer: function (layer) { map.addLayer(layer); return layer; },
    removeLayer: function (layer) { map.removeLayer(layer); },
    proj: proj,
    lonLat: lonLat,
    zoom: function () { return map.getView().getZoom(); },
    zoomOf: zoomOf,
    openPopup: openPopup,
    closePopup: closePopup,

    /** 標記出發地、目的地：App.map.setMarkers({ from: place, to: place, focus: place }) */
    setMarkers: function (marks) {
      var src = markerLayer.getSource();
      src.clear();
      if (meFeature && meFeature.getGeometry()) src.addFeature(meFeature);  // 我的位置留著
      Object.keys(marks || {}).forEach(function (k) {
        var p = marks[k];
        if (p && p.lat != null) src.addFeature(new ol.Feature({ geometry: new ol.geom.Point(proj(p.lon, p.lat)), marker: k }));
      });
    },

    /** 底圖第一張圖磚載完（或載入失敗）時呼叫一次：開場畫面用 */
    onFirstTiles: function (cb) {
      var src = baseLayer && baseLayer.getSource(), called = false;
      if (!src || !src.on) return;
      var once = function () { if (!called) { called = true; cb(); } };
      src.on('tileloadend', once);
      src.on('tileloaderror', once);
    },

    /**
     * 規劃中：起點到終點畫一條虛線，一個小點沿著線來回移動（表示正在找路）；planning(null) 收掉。
     * 系統設定減少動態效果時，小點停在中間不動。
     */
    planning: function (from, to) {
      if (!map) return;
      if (planAnim.timer) { clearInterval(planAnim.timer); planAnim.timer = null; }
      if (!planAnim.layer) {
        planAnim.layer = new ol.layer.Vector({ source: new ol.source.Vector(), zIndex: 90, className: 'plan-layer' });
        map.addLayer(planAnim.layer);
      }
      var src = planAnim.layer.getSource();
      src.clear();
      if (!from || !to || from.lat == null || to.lat == null) return;
      var a = proj(from.lon, from.lat), b = proj(to.lon, to.lat);
      var line = new ol.Feature({ geometry: new ol.geom.LineString([a, b]) });
      line.setStyle(new ol.style.Style({ stroke: new ol.style.Stroke({ color: 'rgba(47,111,224,.75)', width: 3, lineDash: [2, 8], lineCap: 'round' }) }));
      var dot = new ol.Feature({ geometry: new ol.geom.Point([(a[0] + b[0]) / 2, (a[1] + b[1]) / 2]) });
      dot.setStyle(new ol.style.Style({ image: new ol.style.Circle({ radius: 7, fill: new ol.style.Fill({ color: '#2F6FE0' }), stroke: new ol.style.Stroke({ color: '#FFFFFF', width: 3 }) }) }));
      src.addFeatures([line, dot]);
      if (reduceMotion()) return;
      var t0 = Date.now();
      planAnim.timer = setInterval(function () {
        var t = ((Date.now() - t0) / 1600) % 2, k = t < 1 ? t : 2 - t;  // 0→1→0
        k = k * k * (3 - 2 * k);
        dot.setGeometry(new ol.geom.Point([a[0] + (b[0] - a[0]) * k, a[1] + (b[1] - a[1]) * k]));
        planAnim.layer.changed ? planAnim.layer.changed() : src.changed();
      }, 40);
    },

    flyTo: function (lon, lat, zoom) {
      map.getView().animate({ center: proj(lon, lat), zoom: zoom || Math.max(map.getView().getZoom(), 15), duration: reduceMotion() ? 0 : 400 });
    },
    /** 記下 / 回到某個畫面（返回時恢復地圖視野） */
    saveView: function () { var v = map.getView(); return { center: v.getCenter(), zoom: v.getZoom(), rotation: v.getRotation ? v.getRotation() : 0 }; },
    restoreView: function (sv) { if (sv) map.getView().animate({ center: sv.center, zoom: sv.zoom, duration: reduceMotion() ? 0 : 300 }); },
    /** 使用者自己拖過、縮放過地圖：背景更新時不要再把鏡頭拉回去 */
    movedSince: function (t) { return userMovedAt > (t || 0); },
    present: function (on) { togglePresent(on); },

    /** 讓這些點都在畫面裡：[[經度, 緯度], ...] */
    fitPoints: function (points, padding) {
      if (!points.length) return;
      var ext = ol.extent.boundingExtent(points.map(function (p) { return proj(p[0], p[1]); }));
      // 面板擋住的地方已經由 view.padding 扣掉（setPadding），這裡只再留一點邊；手機畫面小，邊留少一點
      var edge = window.innerWidth < 900 ? 28 : 56;
      lastFit = { ext: ext, padding: padding || [edge, edge, edge, edge], at: Date.now() };
      map.getView().fit(ext, { padding: lastFit.padding, maxZoom: 16, duration: reduceMotion() ? 0 : 400 });
    },
    /** 「看全程」按鈕：fn = 有行程時要做的事；null = 沒有行程，按鈕藏起來 */
    setTripFit: function (fn) {
      tripFit = fn || null;
      if (tripBtn) tripBtn.hidden = !fn;
      if (App.sheet && App.sheet.padMap) App.sheet.padMap();  // 按鈕變多變少：手機要重算放不放得下
    },

    center: function () {
      var c = lonLat(map.getView().getCenter());
      return { lon: c[0], lat: c[1] };
    },

    loading: setLoading,
    /** 目前畫面的範圍 [西, 南, 東, 北]（經緯度） */
    viewBox: function () {
      if (!map) return null;
      return ol.proj.transformExtent(map.getView().calculateExtent(map.getSize()), 'EPSG:3857', 'EPSG:4326').map(function (v) { return +v.toFixed(4); });
    },
    /** 地圖被面板蓋住的地方 [上, 右, 下, 左]（像素）：置中、縮放到範圍時會避開 */
    setPadding: function (p) {
      if (!map) return;
      var view = map.getView(), old = view.padding;
      if (old && p && old.length === p.length && old.every(function (v, i) { return Math.abs(v - p[i]) < 1; })) return;  // 沒變：不要動（會打斷正在進行的縮放）
      view.padding = p;
      // 剛剛才縮放到某個範圍（例如打開行程）、使用者還沒動過地圖：面板大小變了就照新的大小再對一次
      if (lastFit && Date.now() - lastFit.at < 2500 && userMovedAt < lastFit.at) {
        view.fit(lastFit.ext, { padding: lastFit.padding, maxZoom: 16, duration: 0 });
      }
    },
    updateSize: function () { if (map) map.updateSize(); }
  };
})(window.App);
