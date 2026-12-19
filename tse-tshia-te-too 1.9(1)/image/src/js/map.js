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
    gmap: { label: 'Google 地圖', url: 'https://mt{0-3}.google.com/vt/lyrs=m&hl=zh-TW&x={x}&y={y}&z={z}', maxZoom: 20, credit: '© Google' },
    gsat: { label: 'Google 衛星', url: 'https://mt{0-3}.google.com/vt/lyrs=y&hl=zh-TW&x={x}&y={y}&z={z}', maxZoom: 20, credit: '© Google', dark: true }
  };

  var map, baseLayer, stationLayer, markerLayer, popup, popupEl;
  var stationsOn = App.store.load('show-stations', true);
  var stationXhr = null;

  function lonLat(coord) { return ol.proj.toLonLat(coord); }
  function proj(lon, lat) { return ol.proj.fromLonLat([lon, lat]); }

  function baseSource(id) {
    var b = BASEMAPS[id] || BASEMAPS.gray;
    return new ol.source.XYZ({ url: b.url, maxZoom: b.maxZoom, attributions: b.credit + '｜' + TDX_CREDIT, crossOrigin: null });
  }

  // ---------- 車站圖層 ----------
  var KIND_ZOOM = { thsr: 7, tra: 10, metro: 11.5, lightrail: 11.5, hub: 13, bus: 16, bike: 16 };

  function zoomOf(resolution) {
    return map.getView().getZoomForResolution(resolution);
  }

  var styleCache = {};
  function stationStyle(feature, resolution) {
    var p = feature.get('place');
    var z = zoomOf(resolution);
    if (z < (KIND_ZOOM[p.kind] || 14)) return null;
    var big = p.kind === 'tra' || p.kind === 'thsr' || p.kind === 'hub';
    var label = z >= (p.kind === 'bus' || p.kind === 'bike' ? 17.5 : big ? 13 : 14.5);
    var key = p.kind + '|' + (label ? p.name : '') + '|' + (z >= 15 ? 1 : 0);
    if (!styleCache[key]) {
      var g = App.modes.placeGlyph(p.kind);
      var radius = (big ? 6 : p.kind === 'bus' || p.kind === 'bike' ? 4.5 : 5) + (z >= 15 ? 1.5 : 0);
      styleCache[key] = new ol.style.Style({
        image: new ol.style.Circle({
          radius: radius,
          fill: new ol.style.Fill({ color: '#FFFFFF' }),
          stroke: new ol.style.Stroke({ color: g.color, width: p.kind === 'hub' ? 3.5 : 2.5 })
        }),
        text: label ? new ol.style.Text({
          text: p.name, offsetY: -radius - 10, font: '500 12px "Noto Sans TC", sans-serif',
          fill: new ol.style.Fill({ color: '#1C2A32' }), stroke: new ol.style.Stroke({ color: 'rgba(255,255,255,.9)', width: 3 })
        }) : undefined,
        zIndex: big ? 3 : 1
      });
    }
    return styleCache[key];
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
    if (z >= 16) kinds.push('bus', 'bike');
    var ext = ol.proj.transformExtent(map.getView().calculateExtent(map.getSize()), 'EPSG:3857', 'EPSG:4326');
    if (stationXhr) stationXhr.abort();
    stationXhr = $.ajax({
      url: 'api/in_view.php', dataType: 'json',
      data: { west: ext[0].toFixed(5), south: ext[1].toFixed(5), east: ext[2].toFixed(5), north: ext[3].toFixed(5), kinds: kinds.join(',') },
      success: function (res) {
        var src = stationLayer.getSource();
        src.clear();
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
      PIN_STYLES[k] = k === 'from' ? pinStyle('#1C2A32', '起') : k === 'to' ? pinStyle('#C2362B', '終') : pinStyle('#2F6FE0', '●');
    }
    return PIN_STYLES[k];
  }

  // ---------- 彈出視窗 ----------
  function openPopup(coord, content) {
    $(popupEl).empty().append(
      App.h('button', { type: 'button', class: 'ol-popup-close', 'aria-label': '關閉', onclick: closePopup }, '×'),
      content
    );
    popup.setPosition(coord);
    App.emit('popup-open', content);
  }

  function closePopup() {
    if (popup.getPosition() === undefined) return;
    popup.setPosition(undefined);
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

  /** 長按（手機）或按右鍵（電腦）：從這裡出發、到這裡 */
  function pickMenu(coord) {
    var ll = lonLat(coord);
    var place = { id: 'pin:' + ll[1].toFixed(6) + ',' + ll[0].toFixed(6), name: '地圖上的點', kind: 'pin',
      lat: +ll[1].toFixed(6), lon: +ll[0].toFixed(6) };
    openPopup(coord, App.h('div', { class: 'pop' }, [
      App.h('h3', null, '地圖上的點'),
      App.h('div', { class: 'pop-actions' }, [
        App.h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () { closePopup(); App.emit('pick', 'from', place); } }, '從這裡出發'),
        App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { closePopup(); App.emit('pick', 'to', place); } }, '到這裡'),
        App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { closePopup(); App.emit('nearby', place); } }, '附近站點')
      ])
    ]));
  }

  // ---------- 對外的函式 ----------
  App.map = {
    BASEMAPS: BASEMAPS,

    init: function (target) {
      var basemap = App.store.load('basemap', 'gray');
      if (!BASEMAPS[basemap]) basemap = 'gray';
      baseLayer = new ol.layer.Tile({ source: baseSource(basemap), className: 'base-layer' });
      stationLayer = new ol.layer.Vector({ source: new ol.source.Vector(), style: stationStyle, zIndex: 10 });
      markerLayer = new ol.layer.Vector({ source: new ol.source.Vector(), style: markerStyle, zIndex: 100 });
      popupEl = App.h('div', { class: 'ol-popup' });
      popup = new ol.Overlay({ element: popupEl, positioning: 'bottom-center', offset: [0, -14], autoPan: { animation: { duration: 200 } } });
      var start = App.store.load('map-center', { lon: 121.5170, lat: 25.0478, zoom: 13 });
      map = new ol.Map({
        target: target,
        layers: [baseLayer, stationLayer, markerLayer],
        overlays: [popup],
        view: new ol.View({ center: proj(start.lon, start.lat), zoom: start.zoom, maxZoom: 20, minZoom: 6 })
      });
      App.map.ol = map;
      map.on('moveend', function () {
        var c = lonLat(map.getView().getCenter());
        App.store.save('map-center', { lon: +c[0].toFixed(5), lat: +c[1].toFixed(5), zoom: +map.getView().getZoom().toFixed(2) });
        refreshStations();
        App.emit('moveend');
      });
      // 點地圖上的東西：車站 → 看板；車輛等其他圖層用 feature 的 type 分辨
      map.on('singleclick', function (evt) {
        var hit = map.forEachFeatureAtPixel(evt.pixel, function (f) { return f; }, { hitTolerance: 6 });
        if (!hit) {
          closePopup();
          return;
        }
        var type = hit.get('type');
        if (type === 'station') App.emit('board', hit.get('place'));
        else App.emit('feature-click', hit, evt.coordinate);
      });
      map.on('pointermove', function (evt) {
        if (evt.dragging) return;
        var hit = map.hasFeatureAtPixel(evt.pixel, { hitTolerance: 6 });
        map.getTargetElement().style.cursor = hit ? 'pointer' : '';
      });
      // 右鍵、長按：選點
      var el = map.getViewport();
      el.addEventListener('contextmenu', function (e) {
        e.preventDefault();
        pickMenu(map.getEventCoordinate(e));
      });
      var pressTimer = null;
      el.addEventListener('touchstart', function (e) {
        if (e.touches.length !== 1) return;
        var t = e.touches[0];
        pressTimer = setTimeout(function () { pickMenu(map.getEventCoordinate(t)); }, 600);
      }, { passive: true });
      ['touchend', 'touchmove', 'touchcancel'].forEach(function (n) {
        el.addEventListener(n, function () { clearTimeout(pressTimer); }, { passive: true });
      });
      refreshStations();
      return map;
    },

    setBasemap: function (id) {
      if (!BASEMAPS[id]) return;
      App.store.save('basemap', id);
      baseLayer.setSource(baseSource(id));
      $(map.getTargetElement()).toggleClass('is-dark-base', !!BASEMAPS[id].dark);
    },
    basemap: function () { return App.store.load('basemap', 'gray'); },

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
      Object.keys(marks || {}).forEach(function (k) {
        var p = marks[k];
        if (p && p.lat != null) src.addFeature(new ol.Feature({ geometry: new ol.geom.Point(proj(p.lon, p.lat)), marker: k }));
      });
    },

    flyTo: function (lon, lat, zoom) {
      map.getView().animate({ center: proj(lon, lat), zoom: zoom || Math.max(map.getView().getZoom(), 15), duration: 400 });
    },

    /** 讓這些點都在畫面裡：[[經度, 緯度], ...] */
    fitPoints: function (points, padding) {
      if (!points.length) return;
      var ext = ol.extent.boundingExtent(points.map(function (p) { return proj(p[0], p[1]); }));
      map.getView().fit(ext, { padding: padding || [60, 60, 60, 60], maxZoom: 16, duration: 400 });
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
    setPadding: function (p) { if (map) map.getView().padding = p; },
    updateSize: function () { if (map) map.updateSize(); }
  };
})(window.App);
