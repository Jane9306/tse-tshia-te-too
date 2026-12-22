// 查路線：在「查詢」分頁切換「規劃行程／查路線」；輸入 14、307、綠線、板南線、152、高鐵 0123、CI100
// 點結果打開公車路線動態、捷運路線圖、列車時刻表或航班資料（board.js）
(function (App) {
  'use strict';
  var h = App.h;
  var mode = 'plan';
  var timer = null, seq = 0;

  function badge(text, color, round) {
    return h('span', { class: (round ? 'line-badge' : 'route-badge') + ' is-small', style: { '--c': color } }, text);
  }

  function row(left, title, sub, onclick, right) {
    return h('li', { class: 'board-row', onclick: onclick }, [left, h('span', { class: 'board-main' }, [h('b', null, title), sub ? h('span', { class: 'muted' }, sub) : null]), right || null]);
  }

  function section(title, items) {
    return items.length ? h('section', { class: 'lookup-group' }, [h('h3', null, title), h('ul', { class: 'board-list' }, items)]) : null;
  }

  function render(res, q) {
    var bus = App.modes.info('bus').color;
    var $r = $('#lookup-results').empty();
    if (!q) {  // 還沒輸入：這個縣市的捷運路線
      if (res.metro.length) {
        $r.append(h('div', { class: 'lookup-chips' }, res.metro.map(function (m) {
          return h('button', { type: 'button', class: 'lookup-chip', style: { '--c': m.color }, onclick: function () {
            App.emit('sheet', { kind: 'metro', operator: m.operator, line: m.line, station: m.station || '' });
          } }, [h('i'), m.name]);
        })));
      }
      return;
    }
    var groups = [
      section('公車路線' + (busCityValue() ? '（' + ($('#lookup-city option:selected').text() || '') + '）' : ''), res.bus.map(function (b) {
        return row(badge(b.route, bus), b.from && b.to ? b.from + ' – ' + b.to : b.route, [b.city_name, b.operator].filter(Boolean).join('・'),
          function () { App.emit('sheet', { kind: 'bus', city: b.city, route: b.route, routeId: b.route_id }); });
      })),
      section('捷運、輕軌', res.metro.map(function (m) {
        return row(badge(m.line, m.color, true), m.name + (m.station ? '・' + m.station : ''), m.operator_name + (m.station ? '（經 ' + m.station + '）' : ''),
          function () { App.emit('sheet', { kind: 'metro', operator: m.operator, line: m.line, station: m.station || '' }); });
      })),
      section('火車車次', res.train.map(function (t) {
        var c = App.modes.info(t.system).color;
        return row(badge(t.no, c), t.type + '　' + t.from + ' → ' + t.to, (t.system === 'thsr' ? '高鐵' : '臺鐵') + '・' + t.dep + '–' + t.arr,
          function () { App.emit('sheet', { kind: 'train', system: t.system, no: t.no }); });
      })),
      section('航班班表', (res.schedule || []).map(function (f) {
        return row(badge(App.vehicles.glyph('plane', '#FFF', '#2B6CD6', 13), '#2B6CD6', true), f.flight + '　' + f.dep_name + ' ' + f.dep_time + ' → ' + f.arr_name + (f.arr_time ? ' ' + f.arr_time : ''),
          [f.airline, f.days_text, f.today ? '今天有飛' : '今天沒有', f.aircraft].filter(Boolean).join('・'),
          function () { App.emit('sheet', { kind: 'flightplan', flight: f.flight }); });
      })),
      section('航班（現在的位置）', res.flight.map(function (f) {
        return row(badge(App.vehicles.glyph('plane', '#FFF', '#2B6CD6', 13), '#2B6CD6', true), f.callsign, f.airline + '・' + (f.alt_ft == null ? '' : f.alt_ft.toLocaleString() + ' ft') + ' ' + f.phase,
          function () { App.emit('sheet', { kind: 'flight', icao24: f.icao24, callsign: f.callsign }); });
      }))
    ].filter(Boolean);
    // 看起來像航班代號卻沒有結果：說清楚是「現在沒有即時位置」（可能還沒起飛、已降落），不是沒有這個航班
    var looksFlight = /^\s*[A-Z][A-Z0-9]\s*\d{1,4}\s*$/i.test(q) && !/^\d+$/.test(q.trim());
    if (res.notes && res.notes.length) $r.append(h('p', { class: 'fineprint lookup-note', role: 'status' }, res.notes.join('；')));
    if (!groups.length && res.notes && res.notes.length) return;
    $r.append(groups.length ? groups : h('div', { class: 'board-empty' }, looksFlight
      ? [h('p', null, '現在沒有「' + q.trim().toUpperCase() + '」的即時位置'), h('p', { class: 'muted' }, '可能還沒起飛、已經降落，或不在臺灣附近空域。查航班時刻請看機場看板或航空公司網站。')]
      : [h('p', null, '找不到「' + q + '」'), h('p', { class: 'muted' }, '可以試試：路線號碼（307）、捷運線名或顏色（板南線、綠線）、火車車次（152）、航班（CI100）。')]));
  }

  // 公車的縣市：預設跟著地圖的縣市，自己選過就用選的
  var busCity = null;
  function busCityValue() { return busCity == null ? App.state.city : busCity; }

  function search() {
    var q = $('#lookup-input').val().trim();
    var mine = ++seq;
    App.api('line_search.php', { q: q, city: App.state.city, bus_city: busCityValue() }).then(function (res) { if (mine === seq) render(res, q); },
      function (err) { if (mine === seq) $('#lookup-results').empty().append(h('p', { class: 'error' }, err.message)); });
  }

  function setMode(m) {
    mode = m;
    $('.lookup-seg .seg-btn').each(function () { this.setAttribute('aria-selected', this.dataset.mode === m ? 'true' : 'false'); });
    $('#search-form, #journey-results').prop('hidden', m !== 'plan');
    if (m !== 'plan') $('#search-error').prop('hidden', true);
    $('#lookup').prop('hidden', m !== 'lookup');
    $('.lookup-box').prop('hidden', m !== 'lookup');
    App.emit('lookup-mode', m);
    if (m === 'lookup') { search(); setTimeout(function () { $('#lookup-input').trigger('focus'); }, 50); }
  }

  App.on('ready', function () {
    var seg = h('div', { class: 'seg lookup-seg', role: 'tablist' }, [['plan', '規劃行程'], ['lookup', '查路線']].map(function (x) {
      return h('button', { type: 'button', role: 'tab', class: 'seg-btn', 'data-mode': x[0], 'aria-selected': x[0] === mode ? 'true' : 'false',
        onclick: function () { setMode(x[0]); } }, x[1]);
    }));
    var input = h('input', { type: 'search', id: 'lookup-input', class: 'lookup-input', placeholder: '公車、捷運、火車車次、航班', autocomplete: 'off',
      'aria-label': '查路線' });
    input.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(search, 250); });
    var citySel = h('select', { id: 'lookup-city', class: 'lookup-city', 'aria-label': '公車的縣市' },
      [h('option', { value: '' }, '全部縣市')].concat((App.CITY_OPTIONS || App.CITIES).map(function (c) { return h('option', { value: c[0] }, c[1]); }),
        [h('option', { value: 'InterCity' }, '公路客運')]));
    citySel.value = busCityValue() || '';
    citySel.addEventListener('change', function () { busCity = citySel.value; search(); });
    var box = h('section', { id: 'lookup', hidden: true }, [h('div', { class: 'lookup-box card' }, [
      h('span', { class: 'lookup-icon', 'aria-hidden': 'true', html: '<svg viewBox="0 0 24 24"><circle cx="10.5" cy="10.5" r="6"/><path d="M15 15l5.5 5.5"/></svg>' }), input,
      h('label', { class: 'lookup-city-wrap' }, [h('span', { class: 'visually-hidden' }, '公車的縣市'), citySel])]),
      h('div', { id: 'lookup-results' })]);
    $('#view-search').prepend(seg, box);
  });
  App.on('city', function () {
    if (busCity == null) $('#lookup-city').val(App.state.city || '');  // 還沒自己選過：跟著地圖的縣市
    if (mode === 'lookup') search();
  });
  App.on('pick', function () { setMode('plan'); });
  App.lookup = { setMode: setMode, mode: function () { return mode; } };
})(window.App);
