// 車站看板（這一版先顯示站名和路線；即時到站資訊在下一階段加入）
(function (App) {
  'use strict';
  App.board = {
    open: function (place) {
      if (place.lat == null) return;
      var coord = App.map.proj(place.lon, place.lat);
      App.map.openPopup(coord, App.h('div', { class: 'pop' }, [
        App.h('p', { class: 'pop-kind' }, App.modes.placeDetail($.extend({}, place, { lines: [] }))),
        App.h('h3', null, place.name),
        place.lines && place.lines.length ? App.h('p', { class: 'muted' }, place.lines.join('、')) : null,
        App.h('div', { class: 'pop-actions' }, [
          App.h('button', { type: 'button', class: 'pop-btn is-primary', onclick: function () { App.map.closePopup(); App.emit('pick', 'from', place); } }, '從這裡出發'),
          App.h('button', { type: 'button', class: 'pop-btn', onclick: function () { App.map.closePopup(); App.emit('pick', 'to', place); } }, '到這裡')
        ])
      ]));
    }
  };
  App.on('board', function (place) { App.board.open(place); });
})(window.App);
