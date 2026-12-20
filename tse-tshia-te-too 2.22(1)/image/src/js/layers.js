// 地圖右邊「圖層與圖例」按鈕：浮在地圖上的小面板，不用切到地圖分頁就能開關圖層、換底圖，
// 下面的圖例只列出「現在開著的」圖層，跟地圖上的圖示一樣（圓點是公車、方塊是軌道、菱形是船）。
(function (App) {
  'use strict';

  var pop = null, anchor = null;
  function h(tag, attrs, kids) { return App.h(tag, attrs, kids); }

  var LEGEND = {
    bus: { shape: 'circle', text: '公車（圓點）' },
    metro: { shape: 'square', text: '捷運、輕軌（方塊）' },
    tra: { shape: 'square', text: '臺鐵（方塊）' },
    thsr: { shape: 'square', text: '高鐵（方塊）' },
    bike: { shape: 'square', text: '公共自行車站（數字＝可借車數）' },
    flight: { shape: null, text: '飛機（俯視圖，大小＝機型等級）' },
    ship: { shape: 'diamond', text: '船舶（停泊中顏色較淡）' }
  };
  var IDS = ['bus', 'metro', 'tra', 'thsr', 'bike', 'flight', 'ship'];

  function legend() {
    var on = IDS.filter(function (id) { return App.live && App.live.isOn(id); });
    var items = on.map(function (id) {
      var info = App.modes.info(id);
      var mark = LEGEND[id].shape
        ? h('img', { class: 'legend-dot', alt: '', src: App.vehicles.dotUrl(info.color, LEGEND[id].shape) })
        : h('span', { class: 'legend-glyph' }, App.vehicles.glyph('plane', info.color, 'transparent', 14));
      return h('li', null, [mark, h('span', null, LEGEND[id].text)]);
    });
    if (App.map.stationsOn()) items.push(h('li', null, [h('span', { class: 'legend-glyph' }, App.vehicles.glyph('station', '#13202B', '#FFFFFF', 14, true)),
      h('span', null, App.map.zoom() >= 14 ? '車站' : '車站（再放大一點才會出現）')]));
    // 地圖上有行程：說明起終點、實線、虛線
    var trip = App.journey && App.journey.shownOnMap && App.journey.shownOnMap();
    var tripItems = trip ? [
      h('li', null, [h('span', { class: 'legend-pin' }, '起'), h('span', null, '起點')]),
      h('li', null, [h('span', { class: 'legend-pin is-to' }, '終'), h('span', null, '終點')]),
      h('li', null, [h('span', { class: 'legend-line' }), h('span', null, '搭車（實線，顏色＝路線色）')]),
      h('li', null, [h('span', { class: 'legend-line is-walk' }), h('span', null, '步行、轉乘走路（虛線）')])
    ] : [];
    return h('section', { class: 'legend' }, [
      h('h3', null, '圖例'),
      items.length || tripItems.length ? h('ul', null, tripItems.concat(items)) : h('p', { class: 'muted' }, '目前沒有開任何圖層'),
      on.length ? h('p', { class: 'fineprint' }, '顏色較淡＝沒有即時資料，依時刻表推估的位置。點車輛看詳細。') : null
    ]);
  }

  function render() {
    if (!pop) return;
    var baseSel = h('select', { 'aria-label': '底圖' }, Object.keys(App.map.BASEMAPS).map(function (k) {
      return h('option', { value: k, selected: k === App.map.basemap() }, App.map.BASEMAPS[k].label);
    }));
    baseSel.addEventListener('change', function () { App.map.setBasemap(baseSel.value); var s = document.getElementById('basemap-select'); if (s) s.value = baseSel.value; });
    var chips = App.live ? App.live.chips() : h('div');
    var status = h('ul', { class: 'status layer-status', 'aria-live': 'polite' }, App.live ? App.live.statusItems() : []);
    $(pop).empty().append(
      h('div', { class: 'layer-pop-head' }, [h('h2', { id: 'layer-pop-title' }, '圖層'),
        h('button', { type: 'button', class: 'icon-btn', 'aria-label': '關閉圖層面板', onclick: function () { close(); } }, App.icon('M6 6l12 12M18 6L6 18'))]),
      chips,
      status,
      h('label', { class: 'field' }, [h('span', null, '底圖'), baseSel]),
      legend()
    );
  }
  /** 圖層開關、資料更新後：面板裡的狀態和圖例跟著換（開關本身由 live.js 一起重畫） */
  function refresh() {
    if (!pop) return;
    $(pop).find('.layer-status').empty().append(App.live ? App.live.statusItems() : []);
    $(pop).find('.legend').replaceWith(legend());
  }

  function close(fromNav) {
    if (!pop) return;
    if (fromNav !== true) App.nav.done('layers');
    pop.remove();
    pop = null;
    if (anchor) { anchor.setAttribute('aria-expanded', 'false'); anchor.focus(); }
  }

  function open(btn) {
    if (pop) return close();
    anchor = btn;
    pop = h('div', { class: 'layer-pop glass', role: 'dialog', 'aria-labelledby': 'layer-pop-title' });
    document.getElementById('app').appendChild(pop);
    btn.setAttribute('aria-expanded', 'true');
    App.nav.push('layers', function () { close(true); });
    render();
    var first = pop.querySelector('button, select');
    if (first) first.focus();
  }

  App.on('layer-panel', open);
  App.on('layers-changed', refresh);
  App.on('moveend', refresh);
  App.on('close-overlays', function () { close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && pop) close(); });
  document.addEventListener('pointerdown', function (e) {
    if (pop && !pop.contains(e.target) && !(anchor && anchor.contains(e.target))) close();
  });
  App.layers = { legend: legend, close: close };
})(window.App);
