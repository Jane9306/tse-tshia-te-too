// 整個 App 的骨架：分頁（查詢、地圖、行程）、地圖分頁的面板、各元件之間怎麼互相通知。
// 各功能的畫面在其他檔案：place-input.js（地點輸入框）、map.js（地圖）、
// live.js（即時車輛）、board.js（車站看板）、journey.js（路線規劃）、trips.js（儲存的行程）。
(function (App) {
  'use strict';

  var CITIES = [
    ['Taipei', '雙北', 25.0418, 121.5435], ['NewTaipei', '新北市', 25.012, 121.465],
    ['Keelung', '基隆市', 25.1283, 121.7419], ['Taoyuan', '桃園市', 24.9937, 121.301],
    ['Hsinchu', '新竹市', 24.8039, 120.9647], ['HsinchuCounty', '新竹縣', 24.8387, 121.0177],
    ['MiaoliCounty', '苗栗縣', 24.5602, 120.8214], ['Taichung', '臺中市', 24.1477, 120.6736],
    ['ChanghuaCounty', '彰化縣', 24.0518, 120.5161], ['NantouCounty', '南投縣', 23.9609, 120.9719],
    ['YunlinCounty', '雲林縣', 23.7092, 120.4313], ['Chiayi', '嘉義市', 23.4801, 120.4491],
    ['ChiayiCounty', '嘉義縣', 23.4518, 120.2555], ['Tainan', '臺南市', 22.9997, 120.227],
    ['Kaohsiung', '高雄市', 22.6273, 120.3014], ['PingtungCounty', '屏東縣', 22.5519, 120.5487],
    ['YilanCounty', '宜蘭縣', 24.7021, 121.7378], ['HualienCounty', '花蓮縣', 23.9872, 121.6015],
    ['TaitungCounty', '臺東縣', 22.7583, 121.1444], ['PenghuCounty', '澎湖縣', 23.5711, 119.5793],
    ['KinmenCounty', '金門縣', 24.4493, 118.3767], ['LienchiangCounty', '連江縣', 26.1602, 119.9517]
  ];
  // 新北市很大：多放幾個參考點（三峽鶯歌、金山萬里、瑞芳），用中心點判斷縣市時才不會被算成桃園、基隆
  CITIES.push(['NewTaipei', '新北市', 24.945, 121.36], ['NewTaipei', '新北市', 25.22, 121.63], ['NewTaipei', '新北市', 25.105, 121.81]);
  App.CITIES = CITIES;
  // 雙北：臺北市、新北市的公車、YouBike 合在一起看（選單只有「雙北」，地圖移到新北也不會切換）
  var AREA = { NewTaipei: 'Taipei' };
  App.areaCity = function (c) { return AREA[c] || c; };
  App.CITY_OPTIONS = CITIES.filter(function (c) { return !AREA[c[0]]; });

  /** 離座標最近的縣市（用縣市中心點粗估） */
  App.nearestCity = function (lat, lon) {
    var best = CITIES[0][0], bestD = Infinity;
    CITIES.forEach(function (c) {
      var d = Math.pow(c[2] - lat, 2) + Math.pow((c[3] - lon) * Math.cos(lat * Math.PI / 180), 2);
      if (d < bestD) { best = c[0]; bestD = d; }
    });
    return App.areaCity(best);
  };

  var state = {
    tab: 'search',
    city: App.areaCity(App.store.load('city', 'Taipei')),
    nearby: [],
    nearbyStatus: '',
    dbNote: '',
    usage: '',
    mapOpen: false
  };
  App.state = state;

  var wide = window.matchMedia('(min-width: 900px)');

  // ---------- 分頁 ----------
  function setTab(tab) {
    state.tab = tab;
    state.mapOpen = false;
    $('.tab').each(function () {
      if (this.dataset.tab === tab) this.setAttribute('aria-current', 'page');
      else this.removeAttribute('aria-current');
    });
    $('#app').attr('data-tab', tab);
    App.emit('tab', tab);
    App.showView(tab);
    layout();
  }
  App.setTab = setTab;

  /** 面板裡一次只顯示一個畫面：查詢、地圖、行程，或是蓋在上面的看板、路線動態 */
  App.showView = function (name) {
    $('#panel-body > section').each(function () { this.hidden = this.dataset.view !== name; });
    $('#panel-body').toggleClass('is-cards', name === 'search');
    $('#panel-body').scrollTop(0);
    App.emit('view', name);
  };

  /** 手機的底部面板要停在多高：地圖分頁、要看地圖時放低，其他分頁放在中間 */
  function layout() {
    if (App.sheet) App.sheet.snap(state.tab === 'map' || state.mapOpen ? 'peek' : 'half');
    setTimeout(App.map.updateSize, 50);
  }
  App.layout = layout;
  App.openMap = function () { state.mapOpen = true; layout(); };

  // ---------- 地圖分頁 ----------
  function renderMapTab() {
    var $sec = $('#view-map').empty();
    $sec.append(App.h('h2', { class: 'panel-title' }, '即時動態'));
    if (App.live) $sec.append(App.live.chips());
    else {
      $sec.append(App.h('div', { class: 'live-modes', role: 'group', 'aria-label': '顯示的圖層' }, stationChip()));
    }

    var citySel = App.h('select', { id: 'city-select' }, App.CITY_OPTIONS.map(function (c) {
      return App.h('option', { value: c[0], selected: c[0] === state.city }, c[1]);
    }));
    citySel.addEventListener('change', function () { setCity(citySel.value, true); });
    var baseSel = App.h('select', { id: 'basemap-select' }, Object.keys(App.map.BASEMAPS).map(function (k) {
      return App.h('option', { value: k, selected: k === App.map.basemap() }, App.map.BASEMAPS[k].label);
    }));
    baseSel.addEventListener('change', function () { App.map.setBasemap(baseSel.value); });
    $sec.append(App.h('div', { class: 'live-row' }, [
      App.h('label', { class: 'field' }, [App.h('span', null, '縣市'), citySel]),
      App.h('label', { class: 'field' }, [App.h('span', null, '底圖'), baseSel])
    ]));
    $sec.append(App.h('ul', { class: 'status', id: 'live-status', 'aria-live': 'polite' }));
    $sec.append(App.h('p', { class: 'fineprint' }, '顏色較淡的車沒有即時資料，是依時刻表推估的位置。'));

    var nearbyBtn = App.h('button', { type: 'button', class: 'btn-secondary',
      html: '<svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="3"/><path d="M8 1v3M8 12v3M1 8h3M12 8h3"/></svg>找地圖中心附近' });
    nearbyBtn.addEventListener('click', function () { findNearby(App.map.center()); });
    $sec.append(App.h('div', { class: 'nearby' }, [
      App.h('div', { class: 'nearby-head' }, [App.h('h3', null, '附近站點'), nearbyBtn]),
      App.h('p', { class: 'muted', id: 'nearby-status', role: 'status' }),
      App.h('ul', { class: 'nearby-list', id: 'nearby-list' })
    ]));
    $sec.append(App.h('div', { class: 'map-actions' }, [
      App.h('button', { type: 'button', class: 'pop-btn airspace-btn', onclick: function () { App.emit('sheet', { kind: 'airspace' }); } },
        [App.vehicles.glyph('plane', 'currentColor', 'var(--panel)', 14), App.h('span', null, '空域儀表板')]),
      App.share ? App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { App.share.map(); } }, '分享地圖位置') : null]));
    $sec.append(App.h('section', { class: 'hotspots', id: 'hotspots' }));
    renderStatus();
    renderNearby();
    loadHotspots();
  }

  /** 公共自行車：平常這個時段最容易沒車的站（背景記錄的統計） */
  function loadHotspots() {
    var box = document.getElementById('hotspots');
    if (!box) return;
    App.api('bike_history.php', { hotspots: 1, city: state.city }).then(function (r) {
      $(box).empty();
      if (!r.stations.length) return;
      var hh = Math.floor(r.slot / 2), mm = r.slot % 2 ? '30' : '00';
      box.appendChild(App.h('h3', null, '這個時段容易沒車的站'));
      box.appendChild(App.h('p', { class: 'muted' }, (r.weekday >= 5 ? '假日' : '平日') + ' ' + hh + ':' + mm + ' 前後'));
      box.appendChild(App.h('ul', { class: 'nearby-list' }, r.stations.slice(0, 8).map(function (st) {
        return App.h('li', { class: 'hotspot', onclick: function () { App.map.flyTo(st.lon, st.lat, 16); App.emit('board', { id: 'bike:' + st.id, name: st.name, kind: 'bike', lat: st.lat, lon: st.lon }); } }, [
          App.h('span', { class: 'suggest-text' }, st.name),
          App.h('span', { class: 'hotspot-rate' + (st.empty >= 0.5 ? ' is-bad' : '') }, Math.round(st.empty * 100) + '% 沒車')
        ]);
      })));
    }, function () { $(box).empty(); });
  }
  App.on('city', function () { if (state.tab === 'map') loadHotspots(); });

  function stationChip() {
    var btn = App.h('button', { type: 'button', class: 'live-chip', 'aria-pressed': App.map.stationsOn() ? 'true' : 'false',
      style: { '--c': App.modes.HUB_COLOR, '--ci': '#FFFFFF' } }, [
      App.h('span', { class: 'kind-chip', 'aria-hidden': 'true' }, App.vehicles.glyph('station', 'currentColor', 'var(--chip-hole, #FFF)', 14, true)), App.h('span', null, '車站')
    ]);
    btn.addEventListener('click', function () {
      var on = btn.getAttribute('aria-pressed') !== 'true';
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
      App.map.toggleStations(on);
    });
    return btn;
  }
  App.stationChip = stationChip;

  /** 地圖分頁下面的狀態列：各圖層的車數、資料庫建置進度、TDX 用量 */
  function renderStatus() {
    var $ul = $('#live-status').empty();
    if (App.live) App.live.statusItems().forEach(function (li) { $ul.append(li); });
    if (state.dbNote) $ul.append(App.h('li', { class: 'is-loading', style: { '--c': App.modes.HUB_COLOR } }, state.dbNote));
    if (state.usage) $ul.append(App.h('li', { class: 'is-usage' }, state.usage));
  }
  App.renderStatus = renderStatus;

  function setCity(city, move) {
    city = App.areaCity(city);
    state.city = city;
    App.store.save('city', city);
    $('#city-select').val(city);
    if (move) {
      var c = CITIES.filter(function (x) { return x[0] === city; })[0];
      if (c) App.map.flyTo(c[3], c[2], 12);
    }
    App.emit('city', city);
  }
  App.setCity = setCity;

  /** 地圖移到別的縣市：自動切換縣市（公車、公共自行車、捷運跟著換） */
  App.on('moveend', function () {
    if (App.map.zoom() < 10.5) return;
    var c = App.map.center();
    if (!c) return;
    var near = App.nearestCity(c.lat, c.lon);
    if (near !== state.city) setCity(near);
  });

  // ---------- 附近站點 ----------
  var BOARD_KINDS = { tra: 1, thsr: 1, metro: 1, lightrail: 1, bus: 1, bike: 1, hub: 1, air: 1, ferry: 1 };

  function findNearby(at) {
    state.nearbyStatus = '正在找附近的站點…';
    state.nearby = [];
    renderNearby();
    App.api('nearby.php', { lat: at.lat.toFixed(6), lon: at.lon.toFixed(6), radius: 600 }).then(function (res) {
      state.nearby = res.places;
      state.nearbyStatus = res.places.length ? '' : '附近 600 公尺內沒有站點（或車站資料庫還在建立）';
      renderNearby();
    }).catch(function (err) {
      state.nearbyStatus = err.message;
      renderNearby();
    });
  }
  App.findNearby = findNearby;

  function renderNearby() {
    $('#nearby-status').text(state.nearbyStatus).prop('hidden', !state.nearbyStatus);
    var $ul = $('#nearby-list').empty();
    state.nearby.slice(0, 12).forEach(function (place) {
      var actions = [];
      if (BOARD_KINDS[place.kind]) {
        actions.push(App.h('button', { type: 'button', class: 'link-btn', onclick: function () { App.emit('board', place); } }, '看板'));
      }
      actions.push(App.h('button', { type: 'button', class: 'link-btn', onclick: function () { App.emit('pick', 'from', place); } }, '出發'));
      actions.push(App.h('button', { type: 'button', class: 'link-btn', onclick: function () { App.emit('pick', 'to', place); } }, '抵達'));
      $ul.append(App.h('li', null, [
        App.chip(place.kind),
        App.h('span', { class: 'suggest-text' }, [
          App.h('span', { class: 'suggest-name' }, place.name),
          App.h('span', { class: 'suggest-sub' }, App.modes.placeDetail(place))
        ]),
        App.h('span', { class: 'nearby-actions' }, actions)
      ]));
    });
  }

  // ---------- 伺服器狀態：資料庫建置進度、TDX 用量 ----------
  var statusTimer = null;
  function pollStatus() {
    App.api('status.php').then(function (s) {
      var seed = (s.database && s.database.seed) || {};
      var notes = [];
      if (!s.tdx) notes.push('即時交通資料還沒設定好，路線規劃和即時動態暫時不能用（管理者請看後台）');
      if (!s.database.connected) notes.push('連不上資料庫');
      if (seed.state === '建置中') {
        state.dbNote = '車站資料庫建置中（' + seed.done + '/' + seed.total + '，' + (seed.step || '') + '）。第一次大約 10～15 分鐘，建好之後就能搜尋車站、看車站圖層。';
      } else {
        state.dbNote = '';
      }
      state.usage = '';  // 呼叫次數、金鑰組數只放在後台，一般畫面不顯示
      App.server = s;
      setNotice(notes.join('；'));
      renderStatus();
      clearTimeout(statusTimer);
      statusTimer = setTimeout(pollStatus, seed.state === '建置中' ? 15000 : 60000);
    }).catch(function () {
      clearTimeout(statusTimer);
      statusTimer = setTimeout(pollStatus, 30000);
    });
  }

  function setNotice(text) {
    $('#notice').text(text || '').prop('hidden', !text);
  }
  App.notice = setNotice;

  /** 電腦版：查詢／地圖／行程放在面板最上面（不會蓋住清單）；手機版：浮在最下面的膠囊 */
  function placeTabbar() {
    var bar = document.querySelector('.tabbar');
    var panel = document.getElementById('panel');
    if (wide.matches) {
      if (bar.parentNode !== panel) panel.insertBefore(bar, document.getElementById('notice'));
    } else if (bar.parentNode !== document.getElementById('app')) {
      document.getElementById('app').appendChild(bar);
    }
  }

  /** 電腦版：面板可以收起來（地圖變大）；收起時左上角留一個「展開面板」的按鈕 */
  function setCollapsed(on, focus) {
    var app = document.getElementById('app');
    app.classList.toggle('is-collapsed', !!on);
    App.store.save('panel-collapsed', !!on);
    var btn = document.getElementById('panel-collapse');
    if (btn) btn.setAttribute('aria-expanded', on ? 'false' : 'true');
    setTimeout(function () { App.map.updateSize(); if (App.sheet) App.sheet.padMap(); }, 320);
    if (focus) (on ? document.getElementById('panel-open') : btn).focus();
  }
  function collapseControls() {
    var brand = document.querySelector('.brand');
    brand.appendChild(App.h('button', { type: 'button', class: 'icon-btn panel-collapse', id: 'panel-collapse', 'aria-controls': 'panel', 'aria-expanded': 'true',
      title: '收起面板（地圖變大）', 'aria-label': '收起面板', onclick: function () { setCollapsed(true, true); } }, App.icon('M15 5l-7 7 7 7')));
    document.getElementById('app').appendChild(App.h('button', { type: 'button', class: 'panel-open glass', id: 'panel-open', 'aria-controls': 'panel',
      onclick: function () { setCollapsed(false, true); } }, [App.h('span', { class: 'brand-mark', 'aria-hidden': 'true' }, [App.h('i'), App.h('i'), App.h('i'), App.h('i'), App.h('i')]), App.h('span', null, '展開面板')]));
    if (App.store.load('panel-collapsed', false) && wide.matches) setCollapsed(true);
  }
  App.setCollapsed = setCollapsed;

  // 比較舊、比較慢的手機（CPU 核心少、記憶體小）：玻璃少一點模糊，比較順也比較省電
  if ((navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 4) || (navigator.deviceMemory && navigator.deviceMemory <= 3)) {
    document.documentElement.classList.add('is-lite');
  }

  // ---------- 啟動 ----------
  $(function () {
    App.map.init('map');
    App.sheet.init();
    App.live.init();
    var base = App.map.basemap();
    App.map.setBasemap(base);

    $('.tab').on('click', function () {
      App.emit('close-overlays');
      App.nav.reset();  // 換分頁：返回鍵不再回到上一個分頁裡的路線圖、詳細
      setTab(this.dataset.tab);
    });
    $('#map-close').on('click', function () { state.mapOpen = false; layout(); });
    placeTabbar();
    collapseControls();
    wide.addEventListener('change', function () { placeTabbar(); layout(); });

    renderMapTab();
    App.on('tab', function (tab) { if (tab === 'map') renderMapTab(); });

    // 地圖右邊「回到預設視野」：目前縣市的中心
    App.on('home-view', function () {
      var c = CITIES.filter(function (x) { return x[0] === state.city; })[0] || CITIES[0];
      App.map.flyTo(c[3], c[2], 13);
    });

    // 地圖長按「附近站點」
    App.on('nearby', function (place) {
      setTab('map');
      findNearby({ lat: place.lat, lon: place.lon });
    });

    // 離線：說清楚畫面上是上次的資料；連回來就自動更新
    window.addEventListener('offline', function () { setNotice('目前沒有網路：畫面上是上次拿到的資料，連上網路後會自動更新'); });
    window.addEventListener('online', function () { setNotice(''); App.toast('網路恢復了'); pollStatus(); });
    if (navigator.onLine === false) setNotice('目前沒有網路：畫面上是上次拿到的資料');

    App.emit('ready');
    setTab(App.store.load('tab', 'search'));
    // 開場畫面：畫面好了 → 等第一張底圖圖磚（最多 2.5 秒，底圖慢也不擋住使用）
    if (window.Boot) {
      Boot.at('ready');
      if (App.map.onFirstTiles) App.map.onFirstTiles(function () { Boot.at('tiles'); });
      setTimeout(function () { Boot.at('tiles'); }, 2500);
    }
    App.on('tab', function (tab) { App.store.save('tab', tab); });
    pollStatus();

    if ('serviceWorker' in navigator && location.protocol === 'https:') {
      navigator.serviceWorker.register('sw.js').catch(function () { /* 不能安裝也沒關係 */ });
    }
  });
})(window.App);
